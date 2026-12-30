package ops

import (
	"bytes"
	"context"
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"syscall"
	"time"

	"wspanel/agent/internal/protocol"
)

// Uses of a disk the kernel does not tell by a mount, a holder or a claim: a
// virtual machine that has it open, a container with a mount of its own, a
// line in crypttab or a unit that is off now.

// openDevices: the block devices programs have open, major:minor => program.
// The agent itself and udev, which looks at every changed disk, do not count.
var openDevices = func() map[string]string {
	out := map[string]string{}
	for _, dir := range processes() {
		fds, _ := os.ReadDir(filepath.Join(dir, "fd"))
		name := ""
		for _, f := range fds {
			var st syscall.Stat_t
			if syscall.Stat(filepath.Join(dir, "fd", f.Name()), &st) != nil || st.Mode&syscall.S_IFMT != syscall.S_IFBLK {
				continue
			}
			if name == "" {
				name = sysText(dir, "comm")
			}
			if !strings.Contains(name, "udev") {
				out[devNumber(uint64(st.Rdev))] = name
			}
		}
	}
	return out
}

func devNumber(d uint64) string {
	major, minor := (d>>8)&0xfff|(d>>32)&^0xfff, d&0xff|(d>>12)&^0xff
	return strconv.FormatUint(major, 10) + ":" + strconv.FormatUint(minor, 10)
}

// processes: their folders in /proc, without the agent's own.
func processes() []string {
	out := []string{}
	all, _ := os.ReadDir(procDir)
	for _, p := range all {
		if n, err := strconv.Atoi(p.Name()); err == nil && n != os.Getpid() {
			out = append(out, filepath.Join(procDir, p.Name()))
		}
	}
	return out
}

// notOpen: no program has the disk or a partition of it open.
func notOpen(name string) error {
	open := openDevices()
	units := []string{filepath.Join(sysDir, "class/block", name)}
	parts, _ := filepath.Glob(filepath.Join(sysDir, "class/block", name, "*", "partition"))
	for _, p := range parts {
		units = append(units, filepath.Dir(p))
	}
	for _, u := range units {
		if who := open[sysText(u, "dev")]; who != "" {
			return protocol.Conflict("disk " + name + " is being used by " + who)
		}
	}
	return nil
}

// stillMounted: the programs that see the filesystem mounted, asked once the
// server itself has unmounted it: what is left is a container's.
func stillMounted(dev string) []string {
	out, seen := []string{}, map[string]bool{}
	for _, dir := range processes() {
		ns, err := os.Readlink(filepath.Join(dir, "ns/mnt"))
		if err != nil || seen[ns] {
			continue
		}
		seen[ns] = true
		b, _ := os.ReadFile(filepath.Join(dir, "mountinfo"))
		if name := sysText(dir, "comm"); slices.ContainsFunc(mountTable(string(b)), func(m mountedAt) bool { return m.dev == dev }) && !slices.Contains(out, name) {
			out = append(out, name)
		}
	}
	return out
}

var (
	crypttab   = "/etc/crypttab"
	resumeConf = "/etc/initramfs-tools/conf.d/resume"
	unitDirs   = []string{"/etc/systemd/system", "/run/systemd/system", "/usr/local/lib/systemd/system"}
)

// setUpDisks: fstab, and as lines like its own what else names a disk that may
// be off now: crypttab, units, the swap a sleeping server wakes up from.
func setUpDisks(env *Env) ([]byte, error) {
	tab, err := readFstab(env)
	if err != nil {
		return nil, err
	}
	var b bytes.Buffer
	b.Write(tab)
	b.WriteString("\n")
	add := func(what string) { b.WriteString(what + "\t/-\tnone\n") }
	if c, err := os.ReadFile(crypttab); err == nil {
		for _, l := range strings.Split(string(c), "\n") {
			if f := strings.Fields(l); len(f) >= 2 && !strings.HasPrefix(f[0], "#") {
				add(f[1])
			}
		}
	}
	if c, err := os.ReadFile(resumeConf); err == nil {
		for _, l := range strings.Split(string(c), "\n") {
			if v, ok := strings.CutPrefix(strings.TrimSpace(l), "RESUME="); ok && v != "" {
				add(v)
			}
		}
	}
	for _, dir := range append(slices.Clone(unitDirs), env.Cfg.SystemdDir) {
		for _, kind := range []string{"*.mount", "*.swap"} {
			files, _ := filepath.Glob(filepath.Join(dir, kind))
			for _, f := range files {
				c, _ := os.ReadFile(f)
				for _, l := range strings.Split(string(c), "\n") {
					k, v, _ := strings.Cut(strings.TrimSpace(l), "=")
					if v = strings.TrimSpace(v); v != "" && (k == "What") {
						add(strings.ReplaceAll(v, " ", `\040`))
					}
				}
			}
		}
	}
	return b.Bytes(), nil
}

var (
	octalRe = regexp.MustCompile(`\\[0-7]{3}`)
	hexRe   = regexp.MustCompile(`\\x[0-9a-fA-F]{2}`)
)

// plainFstab: \040 is a space there; plainUdev: \x20 is one in its records.
func plainFstab(s string) string {
	return octalRe.ReplaceAllStringFunc(s, func(m string) string { n, _ := strconv.ParseUint(m[1:], 8, 8); return string([]byte{byte(n)}) })
}

func plainUdev(s string) string {
	return hexRe.ReplaceAllStringFunc(s, func(m string) string { n, _ := strconv.ParseUint(m[2:], 16, 8); return string([]byte{byte(n)}) })
}

// kernelSees: the kernel's partitions are where the table says. The tools do
// not say when it kept the old ones, and a filesystem made then would be gone
// after a restart.
var kernelSees = func(disk string, t partTable, only string) bool {
	found := false
	for _, p := range t.Parts {
		name := filepath.Base(p.Node)
		if only != "" && name != only {
			continue
		}
		found = true
		start, err := strconv.ParseInt(sysRead("class/block", name, "start"), 10, 64)
		if err != nil || start*512 != p.Start*t.Sector || bytesOf(name) != p.Size*t.Sector {
			return false
		}
	}
	return found
}

// makeKernelSee waits for that, and asks the kernel once more.
func makeKernelSee(ctx context.Context, env *Env, disk string, t partTable) error {
	for try := range 5 {
		if kernelSees(disk, t, "") {
			return nil
		}
		if try > 0 {
			time.Sleep(500 * time.Millisecond)
		}
		_, _ = env.Exec.Run(ctx, "partx", "--update", "--", filepath.Join(devDir, disk))
		_, _ = env.Exec.Run(ctx, "udevadm", "settle", "--timeout=30")
	}
	return protocol.Conflict("the system still sees the old partitions of " + disk + ": restart the server and format the disk again")
}
