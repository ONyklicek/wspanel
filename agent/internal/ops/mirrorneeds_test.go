package ops

import (
	"context"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"

	"wspanel/agent/internal/executor"
)

// A fresh standby has none of the programs the primary got with a setting:
// the network disk of a site did not mount after the takeover, because
// cifs-utils was never installed there.
func TestTheStandbyNeedsWhatThePrimarysSettingsUse(t *testing.T) {
	n := needsOf([]siteState{
		{Domain: "a.example.com", Mounts: []siteMount{{Name: "nas", Type: "smb"}, {Name: "here", Type: "local"}}},
		{Domain: "b.example.com", NodeVersion: "24", Mounts: []siteMount{{Name: "x", Type: "sftp"}, {Name: "y", Type: "webdav"}}},
		{Domain: "c.example.com", NodeVersion: "24", Meilisearch: &meiliConfig{}},
		{Domain: "out.example.com", Node: "node-1", NodeVersion: "22", Typesense: &typesenseConfig{}},
	}, offsiteConfig{Enabled: true, Type: "smb"}, mailState{Domains: map[string]*mailDomain{
		"example.com": {Mailboxes: map[string]mailbox{"a": {}, "b": {Fetch: &extFetch{}}}}, "empty.example.com": nil}})
	if !slices.Equal(n.node, []string{"24"}) || !n.meilisearch || n.typesense {
		t.Errorf("what the mirrored sites run on: %+v", n)
	}
	var names []string
	for _, tool := range n.tools() {
		names = append(names, tool.name)
	}
	if !slices.Equal(names, []string{"rclone", "cifs-utils", "smbclient", "getmail6"}) {
		t.Errorf("tools: %v", names)
	}
	off := needsOf(nil, offsiteConfig{Type: "smb"}, mailState{})
	if len(off.tools()) != 0 {
		t.Errorf("nothing is used, nothing is installed: %+v", off)
	}
}

// The other server's user number may be taken here: the site's user gets
// another one, and the files that name it by number must follow. Otherwise
// the guard refuses the site its own Valkey and the site answers 500.
func TestARestoredStateGetsTheNumbersOfThisServer(t *testing.T) {
	env, dry := testEnv(t)
	st := siteState{Domain: "shop.example.com", Mode: "classic", PHPVersion: "8.4", ValkeyPort: 600, Valkey: &valkeyConfig{Port: 600},
		Mounts: []siteMount{{Name: "nas", Type: "smb", Host: "192.0.2.5", Share: "data"}, {Name: "gone", Type: "smb", Host: "192.0.2.5", Share: "old"}}}
	if err := saveSiteState(env, st); err != nil {
		t.Fatal(err)
	}
	if err := os.MkdirAll(env.Cfg.SystemdDir, 0o755); err != nil {
		t.Fatal(err)
	}
	l, err := layout(env.Cfg, st)
	if err != nil {
		t.Fatal(err)
	}
	guard := filepath.Join(env.Cfg.StateDir, "site-guard.nft")
	unit := filepath.Join(env.Cfg.SystemdDir, mountUnit(l.User, "nas"))
	for f, content := range map[string]string{
		guard: "elements = { 600 . 0, 600 . 988 }",
		unit:  mountUnitContent(env, l, st.Mounts[0], 988, 981),
	} {
		if err := os.WriteFile(f, []byte(content), 0o644); err != nil {
			t.Fatal(err)
		}
	}
	before := len(dry.Calls())
	rep := &RestoreReport{}
	settleNumbers(context.Background(), env, rep)
	if len(rep.Problems) != 0 {
		t.Fatal(rep.Problems)
	}
	if g := read(t, guard); strings.Contains(g, "988") || !strings.Contains(g, "600 . 0") {
		t.Errorf("the guard lets the other server's number in:\n%s", g)
	}
	if u := read(t, unit); strings.Contains(u, "uid=988") || strings.Contains(u, "gid=981") || !strings.Contains(u, "//192.0.2.5/data") {
		t.Errorf("the disk belongs to the other server's number:\n%s", u)
	}
	if _, err := os.Stat(filepath.Join(env.Cfg.SystemdDir, mountUnit(l.User, "gone"))); err == nil {
		t.Error("a disk not set up here got a unit")
	}
	if !slices.ContainsFunc(dry.Calls()[before:], func(c executor.Call) bool { return c.Name == "nft" }) {
		t.Error("the guard was written, but not loaded")
	}
}
