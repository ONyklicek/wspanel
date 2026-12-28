package ops

import (
	"context"
	"fmt"
	"strings"
	"testing"
)

// The tunnels' guard refuses another user's new connection, never the last
// packets of a closed one: those carry no uid, and refusing them left the
// tunnel's side of the connection in LAST-ACK.
func TestTheTunnelGuardRefusesOnlyNewConnections(t *testing.T) {
	env, _ := testEnv(t)
	t.Cleanup(func() {
		tunnels.Lock()
		defer tunnels.Unlock()
		delete(tunnels.m, tunnelPortMariaDB)
	})
	if err := ensureTunnel(context.Background(), env, tunnelPortMariaDB, "mariadb", []int{0, 102}); err != nil {
		t.Fatal(err)
	}
	rules := read(t, mirrorFile(env, "tunnels.nft"))
	accept := `oifname "lo" tcp dport . meta skuid @allowed accept`
	refuse := fmt.Sprintf(`oifname "lo" tcp dport %d-%d tcp flags & (fin | syn | rst | ack) == syn reject with tcp reset`, tunnelPortMariaDB, tunnelPortKVMax)
	for _, want := range []string{
		fmt.Sprintf("%d . 0", tunnelPortMariaDB),
		fmt.Sprintf("%d . 102", tunnelPortMariaDB),
		accept,
		refuse,
	} {
		if !strings.Contains(rules, want) {
			t.Errorf("guard lacks %q:\n%s", want, rules)
		}
	}
	if strings.Index(rules, accept) > strings.Index(rules, refuse) {
		t.Errorf("the listed users are refused before they are accepted:\n%s", rules)
	}
}
