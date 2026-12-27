package ops

import (
	"context"
	"encoding/json"
	"net"
	"net/http"
	"net/http/httptest"
	"net/netip"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"wspanel/agent/internal/protocol"
)

// The kernel's tables on a little-endian machine: 8080 (1F90) on every
// address, 8443 (20FB) on loopback, 443 (01BB) on [::], UDP 8136 (1FC8).
const (
	procTCP = `  sl  local_address rem_address   st tx_queue rx_queue tr tm->when retrnsmt   uid  timeout inode
   0: 00000000:1F90 00000000:0000 0A 00000000:00000000 00:00000000 00000000     0        0 1001 1 0 100 0 0 10 0
   1: 0100007F:20FB 00000000:0000 0A 00000000:00000000 00:00000000 00000000     0        0 1002 1 0 100 0 0 10 0
   2: 0100007F:1F90 0100007F:C000 01 00000000:00000000 00:00000000 00000000     0        0 1009 1 0 100 0 0 10 0
`
	procTCP6 = `  sl  local_address                         remote_address                        st tx_queue rx_queue tr tm->when retrnsmt   uid  timeout inode
   0: 00000000000000000000000000000000:01BB 00000000000000000000000000000000:0000 0A 00000000:00000000 00:00000000 00000000     0        0 1003 1 0 100 0 0 10 0
   1: 00000000000000000000000000000000:1F90 00000000000000000000000000000000:0000 0A 00000000:00000000 00:00000000 00000000     0        0 1004 1 0 100 0 0 10 0
`
	procUDP = `   sl  local_address rem_address   st tx_queue rx_queue tr tm->when retrnsmt   uid  timeout inode ref pointer drops
  10: 00000000:1FC8 00000000:0000 07 00000000:00000000 00:00000000 00000000 54321        0 1005 2 0 0
`
)

func fakeProc(t *testing.T) string {
	t.Helper()
	root := t.TempDir()
	put := func(name, data string) {
		p := filepath.Join(root, name)
		if err := os.MkdirAll(filepath.Dir(p), 0o755); err != nil {
			t.Fatal(err)
		}
		if err := os.WriteFile(p, []byte(data), 0o644); err != nil {
			t.Fatal(err)
		}
	}
	put("net/tcp", procTCP)
	put("net/tcp6", procTCP6)
	put("net/udp", procUDP)
	proc := func(pid, comm, uid, unit string, inodes ...string) {
		put(pid+"/comm", comm+"\n")
		put(pid+"/status", "Name:\t"+comm+"\nUid:\t"+uid+"\t"+uid+"\t"+uid+"\t"+uid+"\n")
		put(pid+"/cgroup", "0::/system.slice/"+unit+"\n")
		if err := os.MkdirAll(filepath.Join(root, pid, "fd"), 0o755); err != nil {
			t.Fatal(err)
		}
		for i, inode := range inodes {
			if err := os.Symlink("socket:["+inode+"]", filepath.Join(root, pid, "fd", string(rune('3'+i)))); err != nil {
				t.Fatal(err)
			}
		}
	}
	proc("100", "node", "0", "code-server@root.service", "1001", "1002", "1004")
	proc("200", "nginx", "0", "nginx.service", "1003") // the master
	proc("201", "nginx", "54321", "nginx.service", "1003")
	return root
}

func TestWhoListensOnAPort(t *testing.T) {
	root := fakeProc(t)
	at := func(port int, proto string) []portListener {
		t.Helper()
		l, _, err := portListeners(root, port, proto)
		if err != nil {
			t.Fatal(err)
		}
		return l
	}
	// Both families of one program are one line, and it runs as root.
	if l := at(8080, "tcp"); len(l) != 1 || l[0].Process != "node" || l[0].Unit != "code-server@root.service" || !l[0].Root || l[0].Local || l[0].Address != "0.0.0.0" {
		t.Errorf("8080: %+v", l)
	}
	if l := at(8443, "tcp"); len(l) != 1 || !l[0].Local || l[0].Address != "127.0.0.1" {
		t.Errorf("8443 is on loopback only: %+v", l)
	}
	if _, addrs, _ := portListeners(root, 8443, "tcp"); len(addrs) != 0 {
		t.Errorf("8443 would be asked on %v, though nobody outside reaches it", addrs)
	}
	// Root opens the port, the workers serve it.
	if l := at(443, "tcp"); len(l) != 1 || l[0].Root || l[0].User != "54321" {
		t.Errorf("443: %+v", l)
	}
	// No process found (the kernel's own, or gone): the socket's owner.
	if l := at(8136, "udp"); len(l) != 1 || l[0].Process != "" || l[0].Root || l[0].User != "54321" {
		t.Errorf("8136/udp: %+v", l)
	}
	if l := at(8136, "tcp"); l == nil || len(l) != 0 {
		t.Errorf("nothing listens there: %+v", l)
	}
}

func TestPlainHTTPIsToldFromTheRest(t *testing.T) {
	ctx := context.Background()
	ok := http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {})
	plain := httptest.NewServer(ok)
	defer plain.Close()
	if !speaksPlainHTTP(ctx, plain.Listener.Addr().String()) {
		t.Error("plain HTTP was not recognised")
	}
	// Another program on another address of the same port.
	port := netip.MustParseAddrPort(plain.Listener.Addr().String()).Port()
	if !anyPlainHTTP(ctx, []netip.Addr{netip.MustParseAddr("::1"), netip.MustParseAddr("127.0.0.1")}, port) || anyPlainHTTP(ctx, nil, port) {
		t.Error("not every address was asked")
	}
	secure := httptest.NewUnstartedServer(ok)
	secure.Config.ErrorLog = nil
	secure.StartTLS()
	defer secure.Close()
	if speaksPlainHTTP(ctx, secure.Listener.Addr().String()) {
		t.Error("HTTPS was taken for plain HTTP")
	}
	// Something else that greets first, like SSH or MariaDB.
	ln, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	defer ln.Close()
	go func() {
		for {
			c, err := ln.Accept()
			if err != nil {
				return
			}
			_, _ = c.Write([]byte("SSH-2.0-test\r\n"))
			c.Close()
		}
	}()
	if speaksPlainHTTP(ctx, ln.Addr().String()) {
		t.Error("another protocol was taken for HTTP")
	}
}

func TestThePortAskedAboutIsChecked(t *testing.T) {
	env, _ := testEnv(t)
	for _, p := range []map[string]any{{"port": 0, "proto": "tcp"}, {"port": 70000, "proto": "tcp"}, {"port": 80, "proto": "icmp"}, {"port": 80, "proto": "tcp", "x": 1}} {
		if _, err := call(t, env, fwPort, p); code(err) != protocol.CodeInvalidParams {
			t.Errorf("%v: %v", p, err)
		}
	}
	out, err := call(t, env, fwPort, map[string]any{"port": 8080, "proto": "tcp"})
	b, _ := json.Marshal(out)
	if err != nil || !strings.Contains(string(b), `"listeners":[]`) {
		t.Errorf("%v %v", out, err)
	}
}
