package ops

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"strings"

	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/protocol"
)

// netManager: what sets up the interface on this server. Debian 13 has three
// in use: ifupdown (the installer's), NetworkManager (a desktop install) and
// systemd-networkd (cloud images, also below netplan).
type netManager interface {
	name() string
	// detect: whether the interface is this one's; fills in the method and,
	// when it cannot be changed from here, the reason.
	detect(ctx context.Context, env *Env, now *netNow) bool
	// files a change touches; they are kept to go back.
	files(ctx context.Context, env *Env, now netNow) ([]string, error)
	apply(ctx context.Context, env *Env, now netNow, p netPlan) error
	restore(ctx context.Context, env *Env, t netTrial) error
}

var netManagers = []netManager{ifupdown{}, networkManager{}, networkd{}}

func netManagerNamed(name string) netManager {
	for _, m := range netManagers {
		if m.name() == name {
			return m
		}
	}
	return nil
}

func unitActive(ctx context.Context, env *Env, unit string) bool {
	_, err := env.Exec.Run(ctx, "systemctl", "is-active", "--quiet", unit)
	return err == nil
}

// ---------------------------------------------------------------- ifupdown

type ifupdown struct{}

var (
	interfacesFile = "/etc/network/interfaces"
	interfacesDir  = "/etc/network/interfaces.d"
	resolvConf     = "/etc/resolv.conf"
)

func (ifupdown) name() string { return "ifupdown" }

var stanzaStart = regexp.MustCompile(`^\s*(iface|auto|allow-\S+|mapping|source|source-directory|no-auto-down|no-scripts|template|rename)(\s|$)`)

// ipv4Stanza: the lines [from, to) of "iface NAME inet METHOD".
func ipv4Stanza(lines []string, iface string) (from, to int, method string) {
	for i, l := range lines {
		w := strings.Fields(l)
		if len(w) < 4 || w[0] != "iface" || w[1] != iface || w[2] != "inet" {
			continue
		}
		to = i + 1
		for to < len(lines) && !stanzaStart.MatchString(lines[to]) {
			to++
		}
		return i, to, w[3]
	}
	return 0, 0, ""
}

func (ifupdown) detect(_ context.Context, _ *Env, now *netNow) bool {
	files := []string{interfacesFile}
	more, _ := filepath.Glob(filepath.Join(interfacesDir, "*"))
	found := 0
	for _, f := range append(files, more...) {
		b, err := os.ReadFile(f)
		if err != nil {
			continue
		}
		lines := strings.Split(string(b), "\n")
		from, to, method := ipv4Stanza(lines, now.Interface)
		if method == "" {
			continue
		}
		found++
		now.file, now.Method = f, method
		if slices.ContainsFunc(lines[from:to], func(l string) bool { return strings.HasSuffix(strings.TrimSpace(l), `\`) }) {
			now.Reason = "the setting of " + now.Interface + " in " + f + " is not one the panel can change"
		}
	}
	if found > 1 {
		now.Reason = now.Interface + " is set up in more than one file of " + interfacesFile + " and " + interfacesDir
	}
	if found > 0 && now.Method != "dhcp" && now.Method != "static" {
		now.Reason = now.Interface + " is set up as " + now.Method + " in " + now.file
	}
	return found > 0
}

func (ifupdown) files(_ context.Context, _ *Env, now netNow) ([]string, error) {
	out := []string{now.file}
	if resolvConfPlain() {
		out = append(out, resolvConf)
	}
	return out, nil
}

// resolvConfPlain: a file of its own, not one of resolvconf or
// systemd-resolved.
func resolvConfPlain() bool {
	fi, err := os.Lstat(resolvConf)
	return err != nil || fi.Mode().IsRegular()
}

// options of a stanza that belong to one of the two methods.
var stanzaOwn = []string{"address", "netmask", "gateway", "broadcast", "network", "dns-nameservers", "dns-nameserver",
	"hostname", "client", "vendor", "leasetime", "leasehours"}

// rewriteStanza: the interface's IPv4 stanza by the plan; the rest of the
// file, and the stanza's other options (metric, up, …), stay.
func rewriteStanza(content string, p netPlan) (string, error) {
	lines := strings.Split(content, "\n")
	from, to, method := ipv4Stanza(lines, p.Interface)
	if method == "" {
		return "", fmt.Errorf("no iface %s inet", p.Interface)
	}
	out := slices.Clone(lines[:from])
	out = append(out, "iface "+p.Interface+" inet "+p.Method)
	if p.Method == "static" {
		out = append(out, "\taddress "+cidr(p), "\tgateway "+p.Gateway, "\tdns-nameservers "+strings.Join(p.DNS, " "))
	}
	for _, l := range lines[from+1 : to] {
		if w := strings.Fields(l); len(w) > 0 && slices.Contains(stanzaOwn, w[0]) {
			continue
		}
		out = append(out, l)
	}
	return strings.Join(append(out, lines[to:]...), "\n"), nil
}

func (m ifupdown) apply(ctx context.Context, env *Env, now netNow, p netPlan) error {
	// Its mode stays: the file may hold a Wi-Fi password.
	cur, err := keepNetFile(now.file)
	if err != nil {
		return err
	}
	next, err := rewriteStanza(string(cur.Data), p)
	if err != nil {
		return err
	}
	// ifup also fails for a script of somebody else's: whether the interface
	// works is looked at afterwards.
	_, err = m.change(ctx, env, p.Interface, func() error {
		return env.FS.WriteFile(now.file, []byte(next), os.FileMode(cur.Mode), fsx.Root)
	}, func() error {
		// The DHCP client took its DNS servers along; without resolvconf
		// nobody writes the fixed ones.
		if p.Method != "static" || !resolvConfPlain() {
			return nil
		}
		return env.FS.WriteFile(resolvConf, resolvWith(p.DNS), 0o644, fsx.Root)
	})
	return err
}

// resolvWith: resolv.conf with these servers, its other lines kept.
func resolvWith(dns []string) []byte {
	var out []string
	b, _ := os.ReadFile(resolvConf)
	for _, l := range strings.Split(strings.TrimSpace(string(b)), "\n") {
		if w := strings.Fields(l); len(w) > 0 && w[0] != "nameserver" && !strings.HasPrefix(w[0], "#") {
			out = append(out, l)
		}
	}
	for _, d := range dns {
		out = append(out, "nameserver "+d)
	}
	return []byte(strings.Join(out, "\n") + "\n")
}

// change: this interface down by the old configuration (that is what stops
// the DHCP client), up by the new one. Not by networking.service: it carries
// every interface, and one that is broken keeps it from going down and up. Up
// in a unit of its own: a DHCP client started from the agent would end with
// it. At the next boot the system brings the interface up as usual.
func (ifupdown) change(ctx context.Context, env *Env, iface string, write, after func() error) (startErr, err error) {
	_, _ = env.Exec.Run(ctx, "ifdown", "--force", iface)
	_, _ = env.Exec.Run(ctx, "systemctl", "stop", netUpUnit)
	_, _ = env.Exec.Run(ctx, "systemctl", "reset-failed", netUpUnit)
	werr := write()
	// Up in any case, with whatever is in the file.
	_, startErr = env.Exec.Run(ctx, "systemd-run", "--quiet", "--unit="+netUpUnit, "--service-type=oneshot", "--property=RemainAfterExit=yes",
		"--property=TimeoutStartSec=60", "--", "/usr/sbin/ifup", iface)
	if werr != nil {
		return startErr, werr
	}
	return startErr, after()
}

const netUpUnit = "wspanel-network-up.service"

func (m ifupdown) restore(ctx context.Context, env *Env, t netTrial) error {
	startErr, err := m.change(ctx, env, t.Plan.Interface, func() error { return putNetFiles(env, t.Files) }, func() error {
		// Written again after the start: going down may have emptied it. A
		// DHCP client writes its own over it.
		for _, f := range t.Files {
			if f.Path == resolvConf && t.Plan.Method == "dhcp" {
				return putNetFiles(env, []netFile{f})
			}
		}
		return nil
	})
	return errors.Join(err, startErr)
}

// ---------------------------------------------------------------- NetworkManager

type networkManager struct{}

func (networkManager) name() string { return "networkmanager" }

func (networkManager) detect(ctx context.Context, env *Env, now *netNow) bool {
	if !unitActive(ctx, env, "NetworkManager.service") {
		return false
	}
	res, err := env.Exec.Run(ctx, "nmcli", "-g", "GENERAL.CON-UUID", "device", "show", now.Interface)
	uuid := strings.TrimSpace(res.Stdout)
	if err != nil || !nmUUID.MatchString(uuid) {
		return false // not NetworkManager's
	}
	now.profile = uuid
	res, err = env.Exec.Run(ctx, "nmcli", "-g", "ipv4.method", "connection", "show", uuid)
	if err != nil {
		return false
	}
	switch m := strings.TrimSpace(res.Stdout); m {
	case "auto":
		now.Method = "dhcp"
	case "manual":
		now.Method = "static"
	default:
		now.Method, now.Reason = m, now.Interface+" is set up as "+m+" in NetworkManager"
	}
	now.file = nmProfileFile(ctx, env, uuid)
	if strings.Contains(filepath.Base(now.file), "netplan-") {
		now.Reason = "the network of " + now.Interface + " is set up by netplan with NetworkManager: change it in /etc/netplan"
	}
	return true
}

var nmUUID = regexp.MustCompile(`^[0-9a-fA-F-]{36}$`)

const nmProfiles = "/etc/NetworkManager/system-connections"

func nmProfileFile(ctx context.Context, env *Env, uuid string) string {
	res, err := env.Exec.Run(ctx, "nmcli", "-e", "no", "-t", "-f", "UUID,FILENAME", "connection", "show")
	if err != nil {
		return ""
	}
	for _, l := range strings.Split(res.Stdout, "\n") {
		if f, ok := strings.CutPrefix(l, uuid+":"); ok {
			return strings.TrimSpace(f)
		}
	}
	return ""
}

func (networkManager) files(_ context.Context, _ *Env, now netNow) ([]string, error) {
	if !filepath.IsAbs(now.file) {
		return nil, protocol.Conflict("the NetworkManager profile of " + now.Interface + " was not found")
	}
	// One it made up by itself is in /run and moves to /etc with the change.
	return []string{filepath.Join(nmProfiles, filepath.Base(now.file))}, nil
}

func (networkManager) apply(ctx context.Context, env *Env, now netNow, p netPlan) error {
	args := []string{"connection", "modify", now.profile, "ipv4.method", "auto", "ipv4.addresses", "", "ipv4.gateway", "", "ipv4.dns", "", "ipv4.ignore-auto-dns", "no"}
	if p.Method == "static" {
		args = []string{"connection", "modify", now.profile, "ipv4.method", "manual", "ipv4.addresses", cidr(p), "ipv4.gateway", p.Gateway,
			"ipv4.dns", strings.Join(p.DNS, " "), "ipv4.ignore-auto-dns", "yes"}
	}
	if _, err := env.Exec.Run(ctx, "nmcli", args...); err != nil {
		return err
	}
	_, err := env.Exec.Run(ctx, "nmcli", "connection", "up", now.profile)
	return err
}

func (networkManager) restore(ctx context.Context, env *Env, t netTrial) error {
	if err := putNetFiles(env, t.Files); err != nil {
		return err
	}
	if _, err := env.Exec.Run(ctx, "nmcli", "connection", "reload"); err != nil {
		return err
	}
	if _, err := env.Exec.Run(ctx, "nmcli", "connection", "up", t.Profile); err != nil {
		// The profile it had made up by itself: it makes a new one.
		_, err = env.Exec.Run(ctx, "nmcli", "device", "connect", t.Plan.Interface)
		return err
	}
	return nil
}

// ---------------------------------------------------------------- systemd-networkd

type networkd struct{}

const networkdDropIn = "90-wspanel-address.conf"

var networkdDir = "/etc/systemd/network"

func (networkd) name() string { return "systemd-networkd" }

func (networkd) detect(ctx context.Context, env *Env, now *netNow) bool {
	if !unitActive(ctx, env, "systemd-networkd.service") {
		return false
	}
	res, err := env.Exec.Run(ctx, "networkctl", "--json=short", "status", now.Interface)
	if err != nil {
		return false
	}
	var st struct {
		State     string `json:"AdministrativeState"`
		File      string `json:"NetworkFile"`
		Addresses []struct {
			Family int    `json:"Family"`
			Source string `json:"ConfigSource"`
		} `json:"Addresses"`
	}
	if json.Unmarshal([]byte(res.Stdout), &st) != nil || st.File == "" || st.State == "unmanaged" {
		return false
	}
	now.file, now.Method = st.File, "static"
	for _, a := range st.Addresses {
		if a.Family == 2 && a.Source == "DHCPv4" {
			now.Method = "dhcp"
		}
	}
	if now.Method == "static" && !fsx.Exists(networkdFile(st.File)) {
		now.Reason = "the address of " + now.Interface + " is already fixed in " + st.File
	}
	return true
}

// networkdFile: the panel's addition to the interface's file, which itself
// stays (it may be the provider's, or made by netplan at every boot).
func networkdFile(network string) string {
	return filepath.Join(networkdDir, filepath.Base(network)+".d", networkdDropIn)
}

func (networkd) files(_ context.Context, _ *Env, now netNow) ([]string, error) {
	return []string{networkdFile(now.file)}, nil
}

var dhcpBoth = regexp.MustCompile(`(?im)^\s*DHCP\s*=\s*(yes|true|1|on|both|ipv6)\s*$`)

func networkdConfig(p netPlan, dhcp6 bool) []byte {
	mode := "no"
	if dhcp6 {
		mode = "ipv6"
	}
	s := "# Managed by WSPanel (Server, System, Network): the server's fixed address.\n[Network]\nDHCP=" + mode + "\nAddress=" + cidr(p) + "\nGateway=" + p.Gateway + "\nDNS=\n"
	for _, d := range p.DNS {
		s += "DNS=" + d + "\n"
	}
	return []byte(s)
}

func (m networkd) apply(ctx context.Context, env *Env, now netNow, p netPlan) error {
	file := networkdFile(now.file)
	if p.Method == "dhcp" {
		if err := os.Remove(file); err != nil && !os.IsNotExist(err) {
			return err
		}
	} else {
		base, err := os.ReadFile(now.file)
		if err != nil {
			return err
		}
		if err := os.MkdirAll(filepath.Dir(file), 0o755); err != nil {
			return err
		}
		if err := os.Chmod(filepath.Dir(file), 0o755); err != nil { // the agent's umask
			return err
		}
		if err := env.FS.WriteFile(file, networkdConfig(p, dhcpBoth.Match(base)), 0o644, fsx.Root); err != nil {
			return err
		}
	}
	return m.reload(ctx, env, p.Interface)
}

func (networkd) reload(ctx context.Context, env *Env, iface string) error {
	if _, err := env.Exec.Run(ctx, "networkctl", "reload"); err != nil {
		return err
	}
	_, err := env.Exec.Run(ctx, "networkctl", "reconfigure", iface)
	return err
}

func (m networkd) restore(ctx context.Context, env *Env, t netTrial) error {
	if err := putNetFiles(env, t.Files); err != nil {
		return err
	}
	return m.reload(ctx, env, t.Plan.Interface)
}
