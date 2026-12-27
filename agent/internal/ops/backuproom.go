package ops

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"syscall"
	"time"

	"wspanel/agent/internal/protocol"
)

// Backups share a disk with the databases more often than not, and a full
// disk stops them: a backup that would take the last of it is refused, and
// one that grows past what was expected is stopped.

const (
	gib           = int64(1) << 30
	roomCheckEach = time.Second
	backupLockTry = 200 * time.Millisecond
)

// diskRoom: the size of the filesystem holding path, and what is free on it.
func diskRoom(path string) (total, free int64, err error) {
	var st syscall.Statfs_t
	if err := syscall.Statfs(path, &st); err != nil {
		return 0, 0, err
	}
	return int64(st.Blocks) * int64(st.Bsize), int64(st.Bavail) * int64(st.Bsize), nil
}

// diskReserve: what backups leave free: a tenth of the disk, 1 to 10 GiB,
// and never over a quarter of a small one.
func diskReserve(total int64) int64 {
	return min(max(total/10, gib), 10*gib, total/4)
}

func errNoRoom(dir string, need, free, reserve int64) error {
	return protocol.Conflict(fmt.Sprintf("not enough disk space for a backup in %s: about %d MB needed, %d MB free, %d MB are kept free for the server", dir, need>>20, free>>20, reserve>>20))
}

func checkRoom(dir string, need int64) error {
	total, free, err := diskRoom(dir)
	if err != nil {
		return err
	}
	if reserve := diskReserve(total); free-need < reserve {
		return errNoRoom(dir, need, free, reserve)
	}
	return nil
}

// inBackupRoom runs fn, which writes a backup into dir (it exists). need: how
// much it will probably take, 0 = not known. fn's context ends when the disk
// gets nearly full meanwhile.
func inBackupRoom[T any](ctx context.Context, env *Env, dir string, need int64, fn func(context.Context) (T, error)) (T, error) {
	if env.Cfg.DryRun {
		return fn(ctx)
	}
	var none T
	if err := checkRoom(dir, need); err != nil {
		return none, err
	}
	ctx, cancel := watchRoom(ctx, dir, roomCheckEach, diskRoom)
	defer cancel(nil)
	out, err := fn(ctx)
	var full *protocol.OpError
	if err != nil && errors.As(context.Cause(ctx), &full) {
		return none, full
	}
	return out, err
}

// watchRoom: a context that ends once less than half of the reserve is free.
func watchRoom(ctx context.Context, dir string, each time.Duration, room func(string) (int64, int64, error)) (context.Context, context.CancelCauseFunc) {
	ctx, cancel := context.WithCancelCause(ctx)
	go func() {
		t := time.NewTicker(each)
		defer t.Stop()
		for {
			select {
			case <-ctx.Done():
				return
			case <-t.C:
			}
			total, free, err := room(dir)
			if err == nil && free < diskReserve(total)/2 {
				cancel(protocol.Conflict(fmt.Sprintf("the backup was stopped: the disk with %s is nearly full (%d MB free)", dir, free>>20)))
				return
			}
		}
	}()
	return ctx, cancel
}

// lastSize: the newest backup of the same thing, plus a fifth.
func lastSize(list []backupInfo) int64 {
	if len(list) == 0 {
		return 0
	}
	return list[0].Size + list[0].Size/5
}

// backupLock: whoever works with the backups holds it shared; a move of them
// to another disk holds it alone while it switches (storage.go). The backups
// on a schedule are processes of their own, hence a file.
func backupLock(ctx context.Context, env *Env, how int) (func(), error) {
	if env.Cfg.DryRun {
		return func() {}, nil
	}
	f, err := os.OpenFile(filepath.Join(env.Cfg.StateDir, "backups.lock"), os.O_CREATE|os.O_RDWR, 0o600)
	if err != nil {
		return nil, err
	}
	for {
		err := syscall.Flock(int(f.Fd()), how|syscall.LOCK_NB)
		if err == nil {
			return func() { f.Close() }, nil
		}
		if !errors.Is(err, syscall.EWOULDBLOCK) && !errors.Is(err, syscall.EINTR) {
			f.Close()
			return nil, err
		}
		select {
		case <-ctx.Done():
			f.Close()
			return nil, protocol.Conflict("the backups are in use by another operation: try again later")
		case <-time.After(backupLockTry):
		}
	}
}

// useBackups: the backups stay where they are until the returned func is
// called, and the disk of that kind is connected.
func useBackups(ctx context.Context, env *Env, kind string) (func(), error) {
	done, err := backupLock(ctx, env, syscall.LOCK_SH)
	if err != nil {
		return nil, err
	}
	for _, p := range storagePlaces(env) {
		if p.Kind != kind {
			continue
		}
		if err := placeReady(ctx, env, p); err != nil {
			done()
			return nil, err
		}
	}
	return done, nil
}

// backupOps work with the files of the backups.
var backupOps = map[string]bool{"db.backup": true, "db.restore": true, "db.backup_delete": true, "site.backup": true, "site.restore": true,
	"site.backup_delete": true, "server.backup": true, "game.backup": true, "game.restore": true, "game.delete": true,
	"offsite.upload": true, "offsite.fetch": true, "mirror.rejoin": true}

// backupKind: whose backups an operation works with. The off-site ones name a
// game server, a site or a database in their params.
func backupKind(op string, raw json.RawMessage) string {
	var p struct {
		Game int `json:"game"`
	}
	if strings.HasPrefix(op, "offsite.") {
		_ = json.Unmarshal(raw, &p) // the handler refuses what is wrong with them
	}
	if p.Game > 0 || strings.HasPrefix(op, "game.") {
		return "game_backups"
	}
	return "backups"
}

func usingBackups(op string, h Handler) Handler {
	return func(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
		done, err := useBackups(ctx, env, backupKind(op, raw))
		if err != nil {
			return nil, err
		}
		defer done()
		return h(ctx, env, raw)
	}
}
