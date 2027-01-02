package ops

import (
	"context"
	"encoding/json"
	"errors"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"time"

	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/protocol"
)

// A disk taken out of use: unmounted, and its lines removed from /etc/fstab,
// so that it can be pulled out or formatted. Nothing on it is deleted. A disk
// that holds anything the server works with stays: that is moved away first.

var (
	hostMountInfo = func() string { b, _ := os.ReadFile("/proc/1/mountinfo"); return string(b) }
	procDir       = "/proc"
)

type mountedAt struct{ dev, source, mount string }

func mountTable(info string) []mountedAt {
	out := []mountedAt{}
	for _, l := range strings.Split(info, "\n") {
		f := strings.Fields(l)
		i := slices.Index(f, "-")
		if i < 5 || len(f) < i+3 {
			continue
		}
		out = append(out, mountedAt{dev: f[2], source: f[i+2], mount: strings.ReplaceAll(f[4], `\040`, " ")})
	}
	return out
}

func within(path, dir string) bool {
	return path == dir || strings.HasPrefix(path, strings.TrimSuffix(dir, "/")+"/")
}

// whyStays: what keeps the disk mounted at mount in use ("" = it can be
// disconnected), and what exactly.
func whyStays(env *Env, tab []byte, info, mount, typ string) (why, by string) {
	if whyNotDisk(mount, "ext4", true) != "" {
		return "system", ""
	}
	if typ == "zfs" {
		return "zfs", ""
	}
	for _, p := range movablePlaces(env) {
		from := boundFrom(tab, p.Path)
		if from != "" && within(filepath.Clean(from), mount) || within(p.Path, mount) {
			return "place", p.Kind
		}
	}
	for _, p := range []struct{ kind, path string }{{"sites", env.Cfg.SitesRoot}, {"games", env.Cfg.GamesRoot}} {
		if from := boundFrom(tab, p.path); p.path != "" && (within(p.path, mount) || from != "" && within(filepath.Clean(from), mount)) {
			return "place", p.kind
		}
	}
	// Homes, the panel, the agent's own files.
	for _, p := range localNever(env) {
		if p != "" && overlaps(filepath.Clean(p), mount) {
			return "system", ""
		}
	}
	for _, s := range knownSiteStates(env.Cfg) {
		for _, m := range s.Mounts {
			if m.Type == "local" && within(m.Path, mount) {
				return "site", s.Domain
			}
		}
	}
	// Switched off, the settings keep the folder, but nothing writes there.
	for _, c := range enabledOffsites(env) {
		if c.Type == "local" && c.Path != "" && within(c.Path, mount) {
			return "offsite", c.Path
		}
	}
	for _, s := range activeSwaps(env) {
		if within(s.Path, mount) {
			return "swap", s.Path
		}
	}
	for _, l := range strings.Split(string(tab), "\n") {
		f := strings.Fields(l)
		if len(f) < 3 || strings.HasPrefix(f[0], "#") {
			continue
		}
		if within(f[0], mount) {
			return "bound", f[1]
		}
		if f[1] != mount && within(f[1], mount) {
			return "nested", f[1]
		}
		if f[1] == mount && strings.Contains(l, "x-systemd.automount") {
			return "unit", ""
		}
	}
	if fsx.Exists(filepath.Join(env.Cfg.SystemdDir, mountUnitName(mount))) {
		return "unit", "" // it would be back after a restart
	}
	table := mountTable(info)
	dev := ""
	for _, m := range table {
		if m.mount == mount {
			dev = m.dev
		}
	}
	for _, m := range table {
		if m.mount != mount && within(m.mount, mount) {
			return "nested", m.mount
		}
		if m.mount != mount && dev != "" && m.dev == dev {
			return "bound", m.mount
		}
	}
	return "", ""
}

// storageDetach (async). The device and the size are what the administrator saw.
func storageDetach(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Mount  string `json:"mount"`
		Device string `json:"device"`
		Total  int64  `json:"total"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if whyNotDisk(p.Mount, "ext4", true) != "" {
		return nil, protocol.Invalid("mount: a disk outside the system's folders, such as /data")
	}
	if env.Cfg.DryRun {
		return map[string]any{"mount": p.Mount}, nil
	}
	if !moveMu.TryLock() {
		return nil, protocol.Conflict("another move is running")
	}
	defer moveMu.Unlock()
	disks := storageDisks(env)
	i := slices.IndexFunc(disks, func(d storageDisk) bool { return d.Mount == p.Mount })
	if i < 0 {
		return nil, protocol.Conflict("no disk is connected at " + p.Mount)
	}
	if disks[i].Device != p.Device || disks[i].Total != p.Total {
		return nil, protocol.Conflict("disk " + p.Mount + " is not the one that was chosen: load the page again")
	}
	ctx, cancel := context.WithTimeout(context.WithoutCancel(ctx), formatTimeout)
	defer cancel()
	return detachDisk(ctx, env, p.Mount, disks[i].Type)
}

func detachDisk(ctx context.Context, env *Env, mount, typ string) (_ any, err error) {
	tab, err := readFstab(env)
	if err != nil {
		return nil, err
	}
	if why, by := whyStays(env, tab, hostMountInfo(), mount, typ); why != "" {
		return nil, protocol.Conflict("disk " + mount + " is needed (" + strings.TrimSpace(why+" "+by) + ")")
	}
	if who := workingIn(mount); len(who) > 0 {
		return nil, protocol.Conflict("disk " + mount + " is being used by " + strings.Join(who, ", "))
	}
	unit, dev := mountUnitName(mount), ""
	for _, m := range mountTable(hostMountInfo()) {
		if m.mount == mount {
			dev = m.dev
		}
	}
	// Asked before the line goes: without it systemd forgets who needs the mount.
	res, err := env.Exec.Run(ctx, "systemctl", "show", "--property=RequiredBy", "--property=BoundBy", "--value", "--", unit)
	if err != nil {
		return nil, err
	}
	for _, u := range strings.Fields(res.Stdout) {
		if strings.HasSuffix(u, ".target") {
			continue
		}
		// Starting or stopping counts too.
		if is, off := env.Exec.Run(ctx, "systemctl", "is-active", u); off == nil || !slices.Contains([]string{"", "inactive", "failed", "unknown"}, strings.TrimSpace(is.Stdout)) {
			return nil, protocol.Conflict("disk " + mount + " is being used by " + u)
		}
	}
	back := func() {}
	defer func() {
		if err == nil {
			return
		}
		back()
		if !mountedThere(mount) {
			_, _ = env.Exec.RunIO(context.WithoutCancel(ctx), nil, nil, "systemctl", "start", unit)
		}
	}()
	if inFstab(tab, mount) {
		if err := env.FS.WriteFile(env.Cfg.Fstab+".wspanel-"+time.Now().UTC().Format("20060102T150405Z"), tab, 0o644, fsx.Root); err != nil {
			return nil, err
		}
		// First, and systemd told: without the line it no longer ties the
		// mount to local-fs.target, which would be stopped with it.
		if back, err = changeFstab(ctx, env, func(tab []byte) []byte { return withoutMount(tab, mount) }); err != nil {
			return nil, err
		}
	}
	// Not Run: what is still in memory is written first, which takes a while on a slow disk.
	_, stopped := env.Exec.RunIO(ctx, nil, nil, "systemctl", "stop", unit)
	if stopped != nil || mountedThere(mount) {
		if who := workingIn(mount); len(who) > 0 {
			return nil, protocol.Conflict("disk " + mount + " is being used by " + strings.Join(who, ", "))
		}
		return nil, errors.New("disk " + mount + " could not be disconnected: something still uses it")
	}
	// A container has a mount of its own, which stays: the disk is given back
	// to it, and nothing says that it can be pulled out.
	if who := stillMounted(dev); dev != "" && len(who) > 0 {
		return nil, protocol.Conflict("disk " + mount + " is being used by " + strings.Join(who, ", "))
	}
	return map[string]any{"mount": mount}, nil
}

// withoutMount: fstab without the lines that mount something at mount.
func withoutMount(tab []byte, mount string) []byte {
	lines := slices.DeleteFunc(strings.Split(strings.TrimRight(string(tab), "\n"), "\n"), func(l string) bool { return inFstab([]byte(l), mount) })
	return []byte(strings.Join(lines, "\n") + "\n")
}

// workingIn: the programs that have something open under mount, by name.
// Links only: what they cannot tell is told by the unmounting itself.
func workingIn(mount string) []string {
	out := []string{}
	for _, dir := range processes() {
		links := []string{filepath.Join(dir, "cwd"), filepath.Join(dir, "root"), filepath.Join(dir, "exe")}
		fds, _ := os.ReadDir(filepath.Join(dir, "fd"))
		for _, f := range fds {
			links = append(links, filepath.Join(dir, "fd", f.Name()))
		}
		for _, l := range links {
			if to, err := os.Readlink(l); err != nil || !within(to, mount) {
				continue
			}
			if name := sysText(dir, "comm"); name != "" && !slices.Contains(out, name) {
				out = append(out, name)
			}
			break
		}
		if len(out) == 5 {
			break
		}
	}
	return out
}
