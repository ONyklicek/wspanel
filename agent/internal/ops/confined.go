package ops

import (
	"context"
	"io"
	"os"
	"path/filepath"
	"regexp"
	"strings"

	"wspanel/agent/internal/config"
	"wspanel/agent/internal/executor"
	"wspanel/agent/internal/fsx"
)

// Root's rsync over the sites' folders. Each site's user may change its tree
// while the copy runs, a folder for a symlink to /etc among them; rsync
// guards the last part of a path at most. So it runs in a mount namespace of
// its own, where the folders are mounted "nosymfollow": the kernel follows no
// symlink there (they are still read and written as symlinks), whatever is
// swapped and whenever. The agent starts itself for it (-rsync-confined),
// makes the namespace and becomes rsync.

// rsyncConfined runs root's rsync with the folder root closed that way.
func rsyncConfined(ctx context.Context, env *Env, stdin io.Reader, stdout io.Writer, root string, args ...string) (executor.Result, error) {
	if env.Cfg.DryRun {
		return env.Exec.RunIO(ctx, stdin, stdout, "rsync", args...)
	}
	return env.Exec.RunIO(ctx, stdin, stdout, "panel-agent", append([]string{"-rsync-confined", filepath.Clean(root), "--"}, args...)...)
}

// moduleRoot: the module folder a checked path (rsyncServerArgs) is in.
func moduleRoot(cfg config.Config, target string) string {
	for _, root := range rsyncModules(cfg) {
		if root != "" && (filepath.Clean(target) == filepath.Clean(root) || strings.HasPrefix(target, filepath.Clean(root)+"/")) {
			return root
		}
	}
	return ""
}

// rsyncLettersRe: the short options our own copies use, and other harmless
// ones. Never s (--secluded-args: rsync would take its real arguments, any
// at all, from the connection, unseen by these checks), L, k, K (following
// links) or R (paths of the other side's choice).
var rsyncLettersRe = regexp.MustCompile(`^-[abcdegHiIlnopqrStuvWxXzADEOJUN]*$`)

func rsyncShortOK(a string) bool {
	// After e come the client's capabilities (-e.iLsfxCIvu): no options.
	letters, _, _ := strings.Cut(a, ".")
	return rsyncShortRe.MatchString(a) && rsyncLettersRe.MatchString(letters)
}

var shadowHashRe = regexp.MustCompile(`^\$[0-9a-z]{1,4}\$[A-Za-z0-9./$=,+-]{8,200}$`)

// accountHashes: the password hashes of the given accounts from /etc/shadow
// ("!" for one without a password login).
func accountHashes(shadow string, users map[string]bool) map[string]string {
	out := map[string]string{}
	for _, l := range strings.Split(shadow, "\n") {
		f := strings.Split(l, ":")
		if len(f) < 2 || !users[f[0]] {
			continue
		}
		out[f[0]] = "!"
		if shadowHashRe.MatchString(f[1]) {
			out[f[0]] = f[1]
		}
	}
	return out
}

// settleAccess makes the login of an account that already exists here what
// the state being restored says: its shell, its SSH or SFTP group and its
// password. Otherwise an access taken away on the primary would stay open on
// a node that knew it, and come back with a takeover. grant: false on a
// standby, where access is only taken away (a login there is opened by the
// promotion). Open sessions of a changed account end.
func settleAccess(ctx context.Context, env *Env, u sysUser, grant bool) error {
	if u.Hash == "" || (u.Shell != "/bin/bash" && u.Shell != "/usr/sbin/nologin") {
		return nil // a state from before 1.33, or not an account of ours
	}
	want := map[string]string{"shell": env.Cfg.SSHGroup, "sftp": env.Cfg.SFTPGroup}[u.Access]
	shell, hash := accountLogin(u.Name)
	has := ""
	for _, g := range supplementaryGroups(u.Name) {
		if g == env.Cfg.SSHGroup || g == env.Cfg.SFTPGroup {
			has += g
		}
	}
	changed := false
	if shell != u.Shell || has != want {
		if _, err := env.Exec.Run(ctx, "usermod", "--groups", strings.Join(sshGroupsFor(u.Name, want, env.Cfg.SSHGroup, env.Cfg.SFTPGroup), ","), "--shell", u.Shell, u.Name); err != nil {
			return err
		}
		changed = true
	}
	switch {
	case u.Hash == hash, hash == "!" && !grant:
	case u.Hash == "!":
		if _, err := env.Exec.Run(ctx, "usermod", "--lock", u.Name); err != nil {
			return err
		}
		changed = true
	case shadowHashRe.MatchString(u.Hash):
		if err := setHash(ctx, env, u); err != nil {
			return err
		}
		changed = true
	}
	keyFile := filepath.Join(env.Cfg.AuthorizedKeysDir, u.Name)
	if old, err := os.ReadFile(keyFile); err == nil && string(old) != u.Keys {
		if u.Keys == "" {
			err = os.Remove(keyFile)
		} else {
			err = env.FS.WriteFile(keyFile, []byte(u.Keys), 0o644, fsx.Root)
		}
		if err != nil {
			return err
		}
		changed = true
	}
	if !changed {
		return nil
	}
	return killSessionProcesses(ctx, env, u.Name)
}

// accountLogin: the account's shell and password hash here (tests replace it).
var accountLogin = func(name string) (shell, hash string) {
	if b, err := os.ReadFile("/etc/passwd"); err == nil {
		for _, l := range strings.Split(string(b), "\n") {
			if f := strings.Split(l, ":"); len(f) >= 7 && f[0] == name {
				shell = f[6]
			}
		}
	}
	b, _ := os.ReadFile("/etc/shadow")
	return shell, accountHashes(string(b), map[string]bool{name: true})[name]
}

// addLogins completes the accounts of a state with how they log in.
func addLogins(env *Env, us []sysUser) {
	names := map[string]bool{}
	for _, u := range us {
		names[u.Name] = true
	}
	b, err := os.ReadFile("/etc/shadow")
	if err != nil {
		return // said by nothing rather than wrongly
	}
	hashes := accountHashes(string(b), names)
	for i := range us {
		us[i].Hash = hashes[us[i].Name]
		for _, g := range supplementaryGroups(us[i].Name) {
			switch g {
			case env.Cfg.SSHGroup:
				us[i].Access = "shell"
			case env.Cfg.SFTPGroup:
				us[i].Access = "sftp"
			}
		}
		if k, err := os.ReadFile(filepath.Join(env.Cfg.AuthorizedKeysDir, us[i].Name)); err == nil {
			us[i].Keys = string(k)
		}
	}
}

func setHash(ctx context.Context, env *Env, u sysUser) error {
	_, err := env.Exec.RunIO(ctx, strings.NewReader(u.Name+":"+u.Hash+"\n"), nil, "chpasswd", "--encrypted")
	return err
}
