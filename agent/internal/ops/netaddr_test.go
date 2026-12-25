package ops

import (
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"wspanel/agent/internal/config"
	"wspanel/agent/internal/fsx"
)

var fixed = netPlan{Interface: "eno1", Method: "static", Address: "192.0.2.10", Prefix: 24, Gateway: "192.0.2.1", DNS: []string{"192.0.2.1", "9.9.9.9"}}

func TestTheInterfacesFileChangesOnlyItsStanza(t *testing.T) {
	before := "auto lo\niface lo inet loopback\n\n# LAN\nallow-hotplug eno1\niface eno1 inet dhcp\n\thostname web1\n\tup ip route add 198.51.100.0/24 via 192.0.2.9\n\niface eno1 inet6 auto\n\niface eno2 inet dhcp\n"
	got, err := rewriteStanza(before, fixed)
	if err != nil {
		t.Fatal(err)
	}
	want := strings.Replace(before, "iface eno1 inet dhcp\n\thostname web1\n",
		"iface eno1 inet static\n\taddress 192.0.2.10/24\n\tgateway 192.0.2.1\n\tdns-nameservers 192.0.2.1 9.9.9.9\n", 1)
	if got != want {
		t.Errorf("got:\n%s\nwant:\n%s", got, want)
	}
	back, err := rewriteStanza(got, netPlan{Interface: "eno1", Method: "dhcp"})
	if err != nil {
		t.Fatal(err)
	}
	if want := strings.Replace(before, "\thostname web1\n", "", 1); back != want {
		t.Errorf("back to DHCP:\n%s\nwant:\n%s", back, want)
	}
	if _, err := rewriteStanza(before, netPlan{Interface: "eno3"}); err == nil {
		t.Error("an interface that is not there was accepted")
	}
}

func TestAFixedAddressIsChecked(t *testing.T) {
	env, _ := testEnv(t)
	now := netNow{netPlan: netPlan{Interface: "eno1", Address: "192.0.2.51"}}
	for name, change := range map[string]func(*netPlan){
		"no address":         func(p *netPlan) { p.Address = "x" },
		"network":            func(p *netPlan) { p.Address = "192.0.2.0" },
		"broadcast":          func(p *netPlan) { p.Address = "192.0.2.255" },
		"gateway elsewhere":  func(p *netPlan) { p.Gateway = "198.51.100.1" },
		"gateway is address": func(p *netPlan) { p.Gateway = p.Address },
		"no DNS":             func(p *netPlan) { p.DNS = nil },
		"DNS name":           func(p *netPlan) { p.DNS = []string{"dns.example.com"} },
		"mask":               func(p *netPlan) { p.Prefix = 31 },
	} {
		p := fixed
		change(&p)
		if checkNetPlan(env, now, &p) == nil {
			t.Errorf("%s: accepted", name)
		}
	}
	p := fixed
	if err := checkNetPlan(env, now, &p); err != nil {
		t.Errorf("a good one: %v", err)
	}

	// In a mirror: the address the other node knows, or the present one.
	st := &mirrorState{Role: rolePrimary, NodeID: "n1", Address: "192.0.2.10", Peer: &mirrorPeer{NodeID: "n2", Address: "192.0.2.20"},
		VIP: &mirrorVIP{Address: "192.0.2.30"}}
	if err := saveMirror(env, st); err != nil {
		t.Fatal(err)
	}
	for address, ok := range map[string]bool{"192.0.2.10": true, "192.0.2.51": true, "192.0.2.20": false, "192.0.2.30": false, "192.0.2.40": false} {
		p := fixed
		p.Address = address
		if err := checkNetPlan(env, now, &p); (err == nil) != ok {
			t.Errorf("mirror, %s: %v", address, err)
		}
	}
}

// Going back means the very files that were there, and none that was not.
func TestTheNetworkFilesAreKeptAndPutBack(t *testing.T) {
	dir := t.TempDir()
	env := &Env{Cfg: config.Config{StateDir: dir}, FS: &fsx.FS{}}
	old, added := filepath.Join(dir, "interfaces"), filepath.Join(dir, "90-wspanel-address.conf")
	if err := os.WriteFile(old, []byte("before"), 0o600); err != nil {
		t.Fatal(err)
	}
	trial := &netTrial{Manager: "ifupdown", Plan: fixed, Phase: "waiting", Until: time.Now()}
	for _, p := range []string{old, added} {
		f, err := keepNetFile(p)
		if err != nil {
			t.Fatal(err)
		}
		trial.Files = append(trial.Files, f)
	}
	if os.Getuid() == 0 {
		if err := saveNetTrial(env, trial); err != nil {
			t.Fatal(err)
		}
		trial = loadNetTrial(env) // through its file: a reboot in between
	}
	if err := os.WriteFile(added, []byte("new"), 0o600); err != nil {
		t.Fatal(err)
	}
	if err := putNetFiles(env, trial.Files[1:]); err != nil {
		t.Fatal(err)
	}
	if _, err := os.Stat(added); !os.IsNotExist(err) {
		t.Error("the added file stayed")
	}
	if string(trial.Files[0].Data) != "before" || trial.Files[0].Mode != 0o600 {
		t.Errorf("kept: %+v", trial.Files[0])
	}
}

func TestNetworkdKeepsIPv6(t *testing.T) {
	if !dhcpBoth.MatchString("[Network]\nDHCP=yes\n") || dhcpBoth.MatchString("[Network]\nDHCP=ipv4\n") {
		t.Error("DHCP= misread")
	}
	c := string(networkdConfig(fixed, true))
	for _, want := range []string{"DHCP=ipv6\n", "Address=192.0.2.10/24\n", "Gateway=192.0.2.1\n", "DNS=\nDNS=192.0.2.1\nDNS=9.9.9.9\n"} {
		if !strings.Contains(c, want) {
			t.Errorf("missing %q in\n%s", want, c)
		}
	}
}

func TestANewSettingHasToReachItsGateway(t *testing.T) {
	plan := netPlan{Interface: "eno1", Method: "static", Address: "192.0.2.10", Prefix: 24, Gateway: "192.0.2.1"}
	good := netNow{netPlan: plan}
	yes, no := func() bool { return true }, func() bool { return false }
	if err := netProblem(plan, good, yes); err != nil {
		t.Error(err)
	}
	if err := netProblem(plan, good, no); err == nil || err.Error() != "the gateway 192.0.2.1 does not answer" {
		t.Errorf("a silent gateway: %v", err)
	}
	other := good
	other.Gateway = "192.0.2.254"
	if netProblem(plan, other, yes) == nil {
		t.Error("the route leads through another gateway")
	}
	if err := netProblem(netPlan{Interface: "eno1", Method: "dhcp"}, other, no); err != nil {
		t.Errorf("DHCP chooses its own gateway: %v", err)
	}
}
