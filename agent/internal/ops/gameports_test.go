package ops

import (
	"path/filepath"
	"reflect"
	"strings"
	"testing"

	"wspanel/agent/internal/executor"
)

func portsFixture(t *testing.T) (*Env, *executor.DryRun) {
	t.Helper()
	env, dr := gameTestEnv(t)
	for _, g := range []gameState{
		{ID: 7, Name: "A", Game: "minecraft", Flavor: "paper", Proto: "tcp", Version: "1.21.10", Java: 21, Port: 25565, RconPort: 27000, MemoryMB: 1024},
		{ID: 8, Name: "B", Game: "minecraft", Flavor: "paper", Proto: "tcp", Version: "1.21.10", Java: 21, Port: 25566, RconPort: 27001, MemoryMB: 1024,
			ExtraPorts: []gamePort{{Port: 8100, Proto: "tcp"}}},
	} {
		if err := saveGame(env, g); err != nil {
			t.Fatal(err)
		}
	}
	return env, dr
}

func setPorts(ports ...map[string]any) map[string]any {
	if ports == nil {
		ports = []map[string]any{}
	}
	return map[string]any{"id": 7, "ports": ports}
}

func TestExtraPortsReachTheUnitAndTheFirewall(t *testing.T) {
	env, dr := portsFixture(t)
	pack, voice := map[string]any{"port": 8163, "proto": "tcp"}, map[string]any{"port": 24454, "proto": "udp"}
	if _, err := call(t, env, gameSetPorts, setPorts(pack, voice, pack)); err != nil {
		t.Fatal(err)
	}
	unitFile := filepath.Join(env.Cfg.SystemdDir, "wspanel-game-7.service")
	unit := read2(t, unitFile)
	if strings.Count(unit, "SocketBindAllow=tcp:8163\n") != 1 || !strings.Contains(unit, "SocketBindAllow=udp:24454\n") {
		t.Errorf("unit:\n%s", unit)
	}
	for _, want := range []string{"ufw allow 8163/tcp comment wspanel game 7", "ufw allow 24454/udp comment wspanel game 7"} {
		if !ranLike(dr, want) {
			t.Errorf("missing %q", want)
		}
	}

	// One taken off is closed; the one that stays is not touched.
	if _, err := call(t, env, gameSetPorts, setPorts(voice)); err != nil {
		t.Fatal(err)
	}
	if strings.Contains(read2(t, unitFile), "8163") || !ranLike(dr, "ufw delete allow 8163/tcp") || ranLike(dr, "ufw delete allow 24454/udp") {
		t.Error("only the port taken off is closed")
	}

	if _, err := call(t, env, gameDelete, map[string]any{"id": 7}); err != nil {
		t.Fatal(err)
	}
	if !ranLike(dr, "ufw delete allow 24454/udp") {
		t.Error("deleting the server closes its further ports")
	}
}

func TestExtraPortsRefused(t *testing.T) {
	env, dr := portsFixture(t)
	for _, c := range []struct {
		port  int
		proto string
		want  string
	}{
		{22, "tcp", "invalid_params"}, {3306, "tcp", "invalid_params"}, {27005, "tcp", "invalid_params"}, {8163, "sctp", "invalid_params"},
		{25565, "tcp", "invalid_params"}, {27000, "tcp", "invalid_params"}, // its own
		{25566, "tcp", "conflict"}, {8100, "tcp", "conflict"}, // the other server's
	} {
		if _, err := call(t, env, gameSetPorts, setPorts(map[string]any{"port": c.port, "proto": c.proto})); code(err) != c.want {
			t.Errorf("%d/%s: %v, want %s", c.port, c.proto, err, c.want)
		}
	}
	if ranLike(dr, "ufw allow") {
		t.Error("nothing is opened for a refused port")
	}
	// Minecraft's query: the game's own number, over UDP.
	if _, err := call(t, env, gameSetPorts, setPorts(map[string]any{"port": 25565, "proto": "udp"})); err != nil {
		t.Error(err)
	}
	// A further port is taken for new servers too.
	if err := gamePortFree(env, 8100, "rcon", 9); code(err) != "conflict" {
		t.Errorf("another server's further port: %v", err)
	}
}

func TestRefusedPortsAreReadFromTheLog(t *testing.T) {
	for name, c := range map[string]struct {
		log  string
		want []gamePort
	}{
		"address above the exception": {
			"[19:21:55 ERROR]: [Backpacks] Could not start the resource pack server on 0.0.0.0:8163. Change resource-pack.port or use hosting: external.\n" +
				"java.net.SocketException: Operation not permitted\n\tat java.base/sun.nio.ch.Net.bind0(Native Method)\n\tat Foo.bar(Foo.java:1234)\n",
			[]gamePort{{Port: 8163, Proto: "tcp"}}},
		"udp from the stack trace": {
			"[12:00:00 ERROR]: Failed to bind to port 24454\njava.net.BindException: Operation not permitted\n\tat java.base/sun.nio.ch.DatagramChannelImpl.bind(DatagramChannelImpl.java:1339)\n",
			[]gamePort{{Port: 24454, Proto: "udp"}}},
		"no port named":    {"[12:00:00 WARN]: chmod failed\njava.io.IOException: Operation not permitted\n\tat Foo.bar(Foo.java:4321)\n", []gamePort{}},
		"port in use":      {"[12:00:00 ERROR]: could not listen on 0.0.0.0:8100\njava.net.BindException: Address already in use\n", []gamePort{}},
		"listed only once": {strings.Repeat("web server on [::]:8123: Operation not permitted\n", 3), []gamePort{{Port: 8123, Proto: "tcp"}}},
	} {
		if got := refusedPorts(c.log); !reflect.DeepEqual(got, c.want) {
			t.Errorf("%s: %v, want %v", name, got, c.want)
		}
	}
}

func TestSocketsOwnedBy(t *testing.T) {
	const head = "  sl  local_address rem_address   st tx_queue rx_queue tr tm->when retrnsmt   uid  timeout inode\n"
	row := func(port, state, uid string) string {
		return "   0: 00000000:" + port + " 00000000:0000 " + state + " 00000000:00000000 00:00000000 00000000   " + uid + "        0 1234 1\n"
	}
	tcp, udp := gamePort{Port: 8163, Proto: "tcp"}, gamePort{Port: 8163, Proto: "udp"} // 0x1FE3
	own := head + row("1FE3", "0A", "998") + row("0016", "0A", "0")
	for name, c := range map[string]struct {
		table string
		port  gamePort
		want  bool
	}{
		"its own":              {own, tcp, true},
		"another's beside it":  {own + row("1FE3", "0A", "0"), tcp, false},
		"nobody's":             {head, tcp, false},
		"a client connection":  {head + row("1FE3", "01", "998"), tcp, false},
		"udp has no listening": {head + row("1FE3", "07", "998"), udp, true},
	} {
		if got := socketsOwnedBy(c.table, c.port, "998"); got != c.want {
			t.Errorf("%s: %v", name, got)
		}
	}
}
