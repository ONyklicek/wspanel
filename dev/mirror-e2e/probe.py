"""Asks sites through the floating IP without a pause (rolling-upgrade).

probe.py STOPFILE VIP HOST=TEXT...  until STOPFILE exists; then one line a
site: requests, the longest time without a good answer, connections closed
by a reload of the edge, and every other error.
"""
import collections, http.client, os, socket, ssl, sys, threading, time

stop, vip, sites = sys.argv[1], sys.argv[2], [a.split("=", 1) for a in sys.argv[3:]]
ctx = ssl._create_unverified_context()
lock, log = threading.Lock(), collections.defaultdict(list)


class Conn(http.client.HTTPSConnection):
    def connect(self):
        self.sock = ctx.wrap_socket(socket.create_connection((vip, 443), 12), server_hostname=self.host)


def visit(host, text, keep):
    c = Conn(host, timeout=12)
    while not os.path.exists(stop):
        try:
            c.request("GET", "/")
            r = c.getresponse()
            body = r.read().decode("utf-8", "replace")
            s = "ok" if r.status == 200 and text in body else "wrong-body" if r.status == 200 else str(r.status)
        except (http.client.RemoteDisconnected, ConnectionResetError, BrokenPipeError, ssl.SSLEOFError):
            s = "dropped"
        except Exception as e:
            s = type(e).__name__
        with lock:
            log[host].append((time.monotonic(), s))
        if not keep or s != "ok":
            c.close()
            c = Conn(host, timeout=12)
        time.sleep(0.1)


start = time.monotonic()
threads = [threading.Thread(target=visit, args=(h, t, k)) for h, t in sites for k in (False, True)]
[t.start() for t in threads]
[t.join() for t in threads]
end = time.monotonic()
for host, _ in sites:
    good = [start] + sorted(at for at, s in log[host] if s == "ok") + [end]
    gap = max(b - a for a, b in zip(good, good[1:]))
    n = collections.Counter(s for _, s in log[host])
    errors = ",".join(f"{s}:{k}" for s, k in sorted(n.items()) if s not in ("ok", "dropped")) or "none"
    print(f"{host} requests={len(log[host])} gap={gap:.1f} dropped={n['dropped']} errors={errors}")
