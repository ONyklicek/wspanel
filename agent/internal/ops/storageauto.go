package ops

import (
	"context"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"time"

	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/protocol"
)

// A new server's data goes where there is room for it before anything is
// installed. Debian's installer gives a separate /var about 13 GB of a 500 GB
// disk (never over 40) and / not much more; the rest is /home or /srv, by the
// layout chosen. The databases, the mail and the backups would fill such a
// /var while hundreds of gigabytes stay free next to it.

// dataFolder: what of the panel's is on another disk is under this folder.
const dataFolder = "wspanel-data"

const (
	smallDisk    = 100 * gib // a disk this large is left alone
	worthwhile   = 10 * gib  // the least that is gained
	backupsKind  = "backups"
	gameBackKind = "game_backups"
)

// autoPlace: a folder that grows, and the units that must not run without it.
type autoPlace struct {
	storagePlace
	Database bool
	Units    []string // directories of drop-ins, "x.service"
}

func autoPlaces(env *Env) []autoPlace {
	all := []autoPlace{
		{storagePlace{"mariadb", "/var/lib/mysql"}, true, []string{"mariadb.service"}},
		{storagePlace{"postgresql", "/var/lib/postgresql"}, true, []string{"postgresql@.service"}},
		{storagePlace{"mongodb", mongoDataDir}, true, []string{"mongod.service"}},
		// "wspanel-db-.service.d" holds for every wspanel-db-<id>.service.
		{storagePlace{"db_instances", env.Cfg.DBInstancesRoot}, true, []string{"wspanel-db-.service"}},
		{storagePlace{"mail", env.Cfg.VmailRoot}, false, []string{"dovecot.service"}},
		{storagePlace{backupsKind, env.Cfg.BackupDir}, false, nil},
		{storagePlace{gameBackKind, env.Cfg.GameBackupDir}, false, nil},
		{storagePlace{"sites", env.Cfg.SitesRoot}, false, nil},
		{storagePlace{"games", env.Cfg.GamesRoot}, false, nil},
	}
	return slices.DeleteFunc(all, func(p autoPlace) bool { return p.Path == "" })
}

// roomyDisk: a disk as the choice sees it.
type roomyDisk struct {
	Mount       string
	Total, Free int64
	Spinning    bool
}

// chooseDisk: where a folder now on the disk from should be, "" = it stays.
func chooseDisk(from roomyDisk, disks []roomyDisk, database bool) string {
	if from.Total >= smallDisk {
		return ""
	}
	best := roomyDisk{}
	for _, d := range disks {
		if d.Mount == from.Mount || d.Free < 2*from.Free || d.Free-from.Free < worthwhile || d.Free <= best.Free {
			continue
		}
		if database && d.Spinning && !from.Spinning { // room, but slow
			continue
		}
		best = d
	}
	return best.Mount
}

// whyNotAuto: a disk nobody named may only be one meant for a server's data.
// What is mounted under /mnt or /media is somebody's.
func whyNotAuto(mount, typ string, permanent bool) string {
	if mount == "/var" {
		mount = "/srv" // room for the sites, when / is the small one
	}
	if strings.HasPrefix(mount, "/mnt") || strings.HasPrefix(mount, "/media") {
		return "somebody's"
	}
	return whyNotDisk(mount, typ, permanent)
}

// SetUpStorage (install.sh, before the first package): binds the folders that
// will grow from the disk with room. choice: auto, none, or a mount point.
// A folder that holds something already is left where it is.
func SetUpStorage(ctx context.Context, env *Env, choice string, out io.Writer) error {
	if choice == "none" {
		return nil
	}
	if fsx.Exists(env.ConfigPath) {
		if choice != "auto" {
			fmt.Fprintln(out, "WSPanel is installed already: its data is moved in the panel (Server → Disky a úložiště)")
		}
		return nil
	}
	tab, err := readFstab(env)
	if err != nil {
		return err
	}
	disks, all := []roomyDisk{}, map[string]roomyDisk{}
	for _, m := range mountedDisks() {
		total, free, err := diskRoom(hostPath(m.Mount))
		if err != nil {
			continue
		}
		d := roomyDisk{m.Mount, total, free, spinning(hostPath(m.Mount))}
		all[m.Mount] = d
		why := whyNotAuto(m.Mount, m.Type, permanentDisk(env, tab, m.Mount, m.Type))
		if choice != "auto" {
			why = "not chosen"
			if m.Mount == choice {
				why = whyNotDisk(m.Mount, m.Type, permanentDisk(env, tab, m.Mount, m.Type))
			}
		}
		if why == "" {
			disks = append(disks, d)
		} else if m.Mount == choice {
			return fmt.Errorf("%s cannot hold the server's data (%s)", choice, why)
		}
	}
	if choice != "auto" && len(disks) == 0 {
		return fmt.Errorf("%s is not a disk mounted on this server", choice)
	}
	saved := false
	for _, p := range autoPlaces(env) {
		if boundFrom(tab, p.Path) != "" || !emptyFolder(p.Path) || isMountPoint(p.Path) {
			continue
		}
		from := all[diskOf(p.Path)]
		to := ""
		if choice == "auto" {
			to = chooseDisk(from, disks, p.Database)
		} else if from.Mount != choice {
			to = choice
		}
		if to == "" {
			continue
		}
		if !saved {
			if err := env.FS.WriteFile(env.Cfg.Fstab+".wspanel-"+time.Now().UTC().Format("20060102T150405Z"), tab, 0o644, fsx.Root); err != nil {
				return err
			}
			saved = true
		}
		folder := filepath.Join(to, dataFolder, filepath.Base(p.Path))
		if err := bindEmpty(ctx, env, p, to, folder); err != nil {
			// The install goes on: the folder is simply where it always was.
			fmt.Fprintf(out, "%s stays on %s: %v\n", p.Path, from.Mount, err)
			continue
		}
		if tab, err = readFstab(env); err != nil {
			return err
		}
		fmt.Fprintf(out, "%s is kept in %s\n", p.Path, folder)
	}
	return nil
}

// bindEmpty: a folder with nothing in it yet, from another disk.
func bindEmpty(ctx context.Context, env *Env, p autoPlace, disk, folder string) (err error) {
	if err := freeTarget(env, disk, folder); err != nil {
		return err
	}
	if !emptyFolder(hostPath(folder)) {
		return protocol.Conflict("folder " + folder + " is not empty")
	}
	if err := os.MkdirAll(hostPath(folder), 0o755); err != nil {
		return err
	}
	_ = os.Chmod(hostPath(filepath.Dir(folder)), 0o711)
	_ = os.Chmod(hostPath(folder), 0o755)
	if err := os.MkdirAll(p.Path, 0o755); err != nil {
		return err
	}
	tab, err := readFstab(env)
	if err != nil {
		return err
	}
	unit := mountUnitName(p.Path)
	defer func() {
		if err != nil {
			ctx := context.WithoutCancel(ctx)
			_, _ = env.Exec.Run(ctx, "systemctl", "stop", unit)
			_ = writeFstab(ctx, env, tab)
			_ = os.Remove(hostPath(folder))
		}
	}()
	if err := writeFstab(ctx, env, withBind(tab, p.Path, folder)); err != nil {
		return err
	}
	if _, err := env.Exec.Run(ctx, "systemctl", "start", unit); err != nil {
		return err
	}
	if !sameFolder(hostPath(folder), p.Path) {
		return errors.New("the folder could not be connected")
	}
	return needDisk(ctx, env, p)
}

// dropIns: the units that get one. The dedicated PostgreSQL servers are
// instances of the distribution's unit, whose own drop-in is about the
// shared server's folder.
func (p autoPlace) dropIns(env *Env) []string {
	out := slices.Clone(p.Units)
	if p.Kind == "db_instances" {
		for _, i := range allDBInstances(env) {
			if i.Engine == "postgresql" {
				out = append(out, i.unit())
			}
		}
	}
	return out
}

// needDisk: the units do not start without the folder's disk. They would
// begin anew in the empty folder under it: MongoDB with no data, Dovecot with
// empty mailboxes that take the new mail.
func needDisk(ctx context.Context, env *Env, p autoPlace) error {
	units := p.dropIns(env)
	for _, u := range units {
		dir := filepath.Join(env.Cfg.SystemdDir, u+".d")
		if err := env.FS.MkdirAll(dir, 0o755, fsx.Root); err != nil {
			return err
		}
		if err := env.FS.WriteFile(filepath.Join(dir, "wspanel-storage.conf"), []byte("# Managed by WSPanel agent: the data is on another disk (/etc/fstab).\n[Unit]\nRequiresMountsFor="+p.Path+"\n"), 0o644, fsx.Root); err != nil {
			return err
		}
	}
	if len(units) == 0 {
		return nil
	}
	_, err := env.Exec.Run(ctx, "systemctl", "daemon-reload")
	return err
}

func emptyFolder(dir string) bool {
	entries, err := os.ReadDir(dir)
	return errors.Is(err, os.ErrNotExist) || err == nil && len(entries) == 0
}

// dataSources: the folders on other disks that fstab binds over the server's
// places, whatever they are called (an administrator may have made them).
func dataSources(env *Env) ([]string, error) {
	tab, err := readFstab(env)
	if err != nil {
		return nil, err
	}
	out := []string{}
	for _, p := range autoPlaces(env) {
		if from := boundFrom(tab, p.Path); from != "" {
			out = append(out, filepath.Clean(from))
		}
	}
	return out, nil
}

// notServerData refuses a folder that is, holds or is inside a folder with
// the server's data on another disk.
func notServerData(env *Env, path string) error {
	sources, err := dataSources(env)
	if err != nil {
		return err
	}
	for _, s := range sources {
		if overlaps(filepath.Clean(path), s) {
			return protocol.Conflict("folder " + path + " holds the data of this server: choose another")
		}
	}
	for p := filepath.Clean(path); p != "/" && p != "."; p = filepath.Dir(p) {
		if filepath.Base(p) == dataFolder {
			return protocol.Conflict("folder " + path + " holds the data of this server: choose another")
		}
	}
	if fsx.Exists(filepath.Join(path, dataFolder)) {
		return protocol.Conflict("folder " + path + " holds the data of this server: choose another")
	}
	return nil
}

// hostPath: the agent's own view of the server has no /home (ProtectHome);
// the one of the first process has.
func hostPath(p string) string {
	if p == "/home" || strings.HasPrefix(p, "/home/") {
		return "/proc/1/root" + p
	}
	return p
}
