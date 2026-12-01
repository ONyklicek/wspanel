package ops

import (
	"bufio"
	"context"
	"crypto/subtle"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net"
	"os"
	"path"
	"path/filepath"
	"regexp"
	"slices"
	"strings"
	"time"

	"wspanel/agent/internal/executor"
	"wspanel/agent/internal/peercred"
)

// Pulling files into a site's tree as the site's own user. Writing there as
// root would let the site's user point a folder of its tree (a symlink put in
// at the right moment) anywhere on the server; as the user, the kernel keeps
// the copy inside what the user may write.
//
// The connection to the other server is root's (the SSH key, the transfer
// certificate), and stays so: the user's rsync runs "panel-agent
// -rsync-relay" as its remote shell, which hands the remote command to the
// agent over a one-time socket. The agent checks who connects (the site's
// user, by the socket's peer credentials), the one-time token, and that the
// command is rsync sending exactly the path it was asked for, then opens the
// connection and relays the bytes.

const relayRoot = "/run/wspanel-relay"

// relayDial opens the stream to the other server's rsync sender for the
// checked remote command (rsync --server --sender … . <path>).
type relayDial func(ctx context.Context, remote []string) (io.ReadWriteCloser, error)

var (
	rsyncSafeArgRe = regexp.MustCompile(`^[A-Za-z0-9._/@:,=+%-]+$`)
	relayRootDir   = func(*Env) string { return relayRoot }
)

// runUserRsync runs rsync as the site's user; its source is "relay:<path>"
// and its remote shell the relay to dial.
func runUserRsync(ctx context.Context, env *Env, user string, args []string, remotePath, dest string, dial relayDial) (executor.Result, string, error) {
	var out strings.Builder
	if env.Cfg.DryRun {
		res, err := env.Exec.RunIO(ctx, nil, &out, "setpriv", append(userCreds(user), append(append([]string{"/usr/bin/rsync"}, args...), "-e", env.Cfg.AgentBinary+" -rsync-relay", "relay:"+remotePath, dest)...)...)
		return res, out.String(), err
	}
	uid, ok := uidOf(user)
	if !ok {
		return executor.Result{}, "", fmt.Errorf("no user %s", user)
	}
	dir := relayRootDir(env)
	if err := os.MkdirAll(dir, 0o711); err != nil {
		return executor.Result{}, "", err
	}
	_ = os.Chmod(dir, 0o711)
	sock := filepath.Join(dir, randomHex(12)+".sock")
	ln, err := net.Listen("unix", sock)
	if err != nil {
		return executor.Result{}, "", err
	}
	defer func() { ln.Close(); os.Remove(sock) }()
	if err := os.Chown(sock, uid, -1); err != nil {
		return executor.Result{}, "", err
	}
	if err := os.Chmod(sock, 0o600); err != nil {
		return executor.Result{}, "", err
	}
	token := randomHex(24)
	rctx, cancel := context.WithCancel(ctx)
	defer cancel()
	go serveRelay(rctx, ln, uid, token, remotePath, dial)
	res, err := env.Exec.RunIO(ctx, nil, &limitWriter{w: &out, left: 1 << 20}, "setpriv",
		append(userCreds(user), append(append([]string{"/usr/bin/rsync"}, args...), "-e", env.Cfg.AgentBinary+" -rsync-relay "+sock+" "+token, "relay:"+remotePath, dest)...)...)
	return res, out.String(), err
}

// serveRelay takes connections until the copy ends; each one must be the
// user's, carry the token and ask for the path.
func serveRelay(ctx context.Context, ln net.Listener, uid int, token, remotePath string, dial relayDial) {
	go func() { <-ctx.Done(); ln.Close() }()
	for {
		c, err := ln.Accept()
		if err != nil {
			return
		}
		go relayOne(ctx, c.(*net.UnixConn), uid, token, remotePath, dial)
	}
}

func relayOne(ctx context.Context, c *net.UnixConn, uid int, token, remotePath string, dial relayDial) {
	defer c.Close()
	if got, err := peercred.UID(c); err != nil || int(got) != uid {
		return
	}
	_ = c.SetReadDeadline(time.Now().Add(10 * time.Second))
	br := bufio.NewReader(io.LimitReader(c, 64<<10))
	line, err := br.ReadBytes('\n')
	if err != nil {
		return
	}
	var req struct {
		Token string   `json:"token"`
		Args  []string `json:"args"`
	}
	if json.Unmarshal(line, &req) != nil || subtle.ConstantTimeCompare([]byte(req.Token), []byte(token)) != 1 {
		return
	}
	remote, err := relayRemoteArgs(req.Args, remotePath)
	if err != nil {
		_, _ = c.Write([]byte("relay refused: " + err.Error() + "\n"))
		return
	}
	_ = c.SetReadDeadline(time.Time{})
	up, err := dial(ctx, remote)
	if err != nil {
		return
	}
	defer up.Close()
	done := make(chan struct{})
	go func() {
		_, _ = io.Copy(up, io.MultiReader(br, c))
		if cw, ok := up.(interface{ CloseWrite() error }); ok {
			_ = cw.CloseWrite()
		}
		close(done)
	}()
	_, _ = io.Copy(c, up)
	_ = c.CloseWrite()
	<-done
}

// relayRemoteArgs checks what the user's rsync asks the other side to run:
// [host, rsync, --server, --sender, options…, ., path], sending only the
// path this copy is for, with options that only read.
func relayRemoteArgs(args []string, want string) ([]string, error) {
	if len(args) < 6 || args[1] != "rsync" || args[2] != "--server" || args[3] != "--sender" {
		return nil, errors.New("only a sending rsync")
	}
	out := []string{"rsync", "--server", "--sender"}
	i := 4
	for ; i < len(args) && args[i] != "."; i++ {
		a := args[i]
		switch {
		case rsyncShortRe.MatchString(a):
			letters, _, _ := strings.Cut(a[1:], ".")
			if strings.ContainsAny(letters, "Lk") {
				return nil, errors.New("following links is not allowed")
			}
		case slices.Contains(rsyncLong, a), rsyncLongValueRe.MatchString(a):
		default:
			return nil, fmt.Errorf("option %q is not allowed", a)
		}
		out = append(out, a)
	}
	if i+2 != len(args) {
		return nil, errors.New("one source path")
	}
	p := args[i+1]
	if !rsyncSafeArgRe.MatchString(p) || path.Clean(strings.TrimSuffix(p, "/")) != path.Clean(strings.TrimSuffix(want, "/")) {
		return nil, fmt.Errorf("the path %q is not the one this copy is for", p)
	}
	return append(out, ".", p), nil
}

// RunRsyncRelay is the remote shell the site user's rsync runs (-e
// "panel-agent -rsync-relay <socket> <token>"): it hands the command to the
// agent and relays rsync's stdin/stdout. args: [socket, token, host, rsync, --server, …].
func RunRsyncRelay(args []string) error {
	if len(args) < 4 {
		return errors.New("usage: panel-agent -rsync-relay <socket> <token> <host> rsync --server …")
	}
	c, err := net.Dial("unix", args[0])
	if err != nil {
		return err
	}
	defer c.Close()
	line, _ := json.Marshal(map[string]any{"token": args[1], "args": args[2:]})
	if _, err := c.Write(append(line, '\n')); err != nil {
		return err
	}
	go func() {
		_, _ = io.Copy(c, os.Stdin)
		_ = c.(*net.UnixConn).CloseWrite()
	}()
	_, err = io.Copy(os.Stdout, c)
	return err
}
