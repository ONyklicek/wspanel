package ops

import (
	"bytes"
	"cmp"
	"context"
	"encoding/json"
	"hash/maphash"
	"io"
	"net"
	"net/netip"
	"net/url"
	"os"
	"path"
	"regexp"
	"slices"
	"strings"
	"syscall"
	"time"
)

// The protection's eyes: new lines of every watched site's access log, a few
// seconds after they were written. Counts are kept in memory only, per
// minute, and are bounded: an attack from more addresses than are counted is
// still seen in the total of the site.

const (
	shieldTick       = 5 * time.Second
	shieldMaxRead    = 32 << 20 // of one log at once; what is older is skipped
	shieldMaxClients = 50000    // the least busy are forgotten then
	shieldNetFactor  = 5        // a network may ask this many times what one address may
	shieldNetClients = 5        // and is blocked as one only when so many of it ask
	shieldStrictBy   = 4        // "under attack": the limits divided by this

	attackClients = 50              // fewer addresses are blocked one by one
	attackOver    = 5               // times what is usual for the site
	attackQuiet   = 5 * time.Minute // below half of the limit for so long: over
	maxBotChecks  = 5               // names asked for at one tick
)

var (
	shieldLoginRe = regexp.MustCompile(`(?i)/((wp-login|xmlrpc)\.php(/|$)|(login|log-in|signin|sign-in|prihlaseni|prihlasit)/?$)`)
	// What only a scanner asks for; one that is not there counts as five.
	shieldProbeRe = regexp.MustCompile(`(?i)(^|/)(\.env|\.git/|\.aws/|\.ssh/|\.svn/|wp-config\.php|phpinfo\.php|phpunit/|cgi-bin/|boaform|HNAP1|actuator/|vendor/.+\.php$)`)

	// Addresses that speak for many visitors (cloudflare.com/ips): never
	// blocked, and only their header names the visitor.
	cloudflare = parsePrefixes(strings.Fields(`173.245.48.0/20 103.21.244.0/22 103.22.200.0/22 103.31.4.0/22 141.101.64.0/18
		108.162.192.0/18 190.93.240.0/20 188.114.96.0/20 197.234.240.0/22 198.41.128.0/17 162.158.0.0/15 104.16.0.0/13
		104.24.0.0/14 172.64.0.0/13 131.0.72.0/22 2400:cb00::/32 2606:4700::/32 2803:f800::/32 2405:b500::/32
		2405:8100::/32 2a06:98c0::/29 2c0f:f248::/32`))
	carrierNAT = netip.MustParsePrefix("100.64.0.0/10")

	searchBotRe = regexp.MustCompile(`(?i)googlebot|bingbot|seznambot|applebot|yandexbot|duckduckbot`)
	searchHosts = []string{".googlebot.com", ".google.com", ".search.msn.com", ".seznam.cz", ".applebot.apple.com", ".yandex.ru", ".yandex.net", ".yandex.com", ".duckduckgo.com"}
)

var pathSeed = maphash.MakeSeed()

type shieldHit struct {
	at     time.Time
	client netip.Addr
	cdn    bool
	method string
	path   string
	status int
	agent  string
}

// parseShieldHit reads a line of the access log.
func parseShieldHit(line []byte) (shieldHit, bool) {
	var e struct {
		Ts      float64 `json:"ts"`
		Status  int     `json:"status"`
		Request struct {
			ClientIP string              `json:"client_ip"`
			RemoteIP string              `json:"remote_ip"`
			Method   string              `json:"method"`
			URI      string              `json:"uri"`
			Headers  map[string][]string `json:"headers"`
		} `json:"request"`
	}
	if json.Unmarshal(line, &e) != nil || e.Ts == 0 {
		return shieldHit{}, false
	}
	ip := e.Request.ClientIP
	if ip == "" {
		ip = e.Request.RemoteIP
	}
	addr, err := netip.ParseAddr(ip)
	if err != nil {
		return shieldHit{}, false
	}
	h := shieldHit{at: time.UnixMilli(int64(e.Ts * 1000)), client: addr.Unmap().WithZone(""), method: e.Request.Method, path: plainPath(e.Request.URI), status: e.Status, agent: first(e.Request.Headers["User-Agent"])}
	if slices.ContainsFunc(cloudflare, func(p netip.Prefix) bool { return p.Contains(h.client) }) {
		h.cdn = true
		if a, err := netip.ParseAddr(first(e.Request.Headers["Cf-Connecting-Ip"])); err == nil {
			h.client = a.Unmap().WithZone("")
		}
	}
	return h, true
}

// plainPath is the path as the application understands it: /%6Cogin and
// //login are /login.
func plainPath(uri string) string {
	p, _, _ := strings.Cut(uri, "?")
	if d, err := url.PathUnescape(p); err == nil {
		p = d
	}
	return path.Clean("/" + p)
}

// rate counts by minutes; its value is that of the last sixty seconds.
type rate struct {
	minute    int64
	cur, prev float64
}

func (r *rate) roll(minute int64) {
	switch {
	case minute <= r.minute:
	case minute == r.minute+1:
		r.minute, r.prev, r.cur = minute, r.cur, 0
	default:
		r.minute, r.prev, r.cur = minute, 0, 0
	}
}

func (r *rate) add(at time.Time, n float64) {
	r.roll(at.Unix() / 60)
	r.cur += n
}

func (r *rate) value(at time.Time) float64 {
	r.roll(at.Unix() / 60)
	return r.cur + r.prev*(1-float64(at.Unix()%60)/60)
}

type clientStat struct {
	pages, scans, logins rate
	missing              map[uint64]bool // hashes of paths, of this minute: one wrong link asked again and again is no scan
	missingAt            int64
}

type netStat struct {
	pages   rate
	clients map[netip.Prefix]bool // the first few: whether it is more than one
}

// clientKey: what came through Cloudflare is counted apart. It is only
// reported, and its header can name anybody.
type clientKey struct {
	prefix netip.Prefix
	cdn    bool
}

// activity is what the least busy are forgotten by.
func (c *clientStat) activity() float64 { return c.pages.cur + c.pages.prev }
func (n *netStat) activity() float64    { return n.pages.cur + n.pages.prev }

// makeRoom keeps a full table going: the least busy quarter goes, so those
// who ask a lot stay counted however many others come.
func makeRoom[K comparable, V interface{ activity() float64 }](m map[K]V) {
	if len(m) < shieldMaxClients {
		return
	}
	keys := make([]K, 0, len(m))
	for k := range m {
		keys = append(keys, k)
	}
	slices.SortFunc(keys, func(a, b K) int { return cmp.Compare(m[a].activity(), m[b].activity()) })
	for _, k := range keys[:len(keys)/4] {
		delete(m, k)
	}
}

type shieldAttack struct {
	Domain  string `json:"domain"`
	Since   int64  `json:"since"`
	Peak    int    `json:"peak"`    // pages a minute
	Clients int    `json:"clients"` // addresses, at the peak
	last    time.Time
}

type siteWatch struct {
	f       *os.File
	rest    []byte // a line still being written
	clients map[clientKey]*clientStat
	nets    map[netip.Prefix]*netStat
	told    map[string]time.Time
	total   rate
	usual   float64
	minute  int64
	attack  *shieldAttack
}

func newSiteWatch() *siteWatch {
	return &siteWatch{clients: map[clientKey]*clientStat{}, nets: map[netip.Prefix]*netStat{}, told: map[string]time.Time{}}
}

// forget drops what was counted for an address or a network.
func (w *siteWatch) forget(p netip.Prefix) {
	for c := range w.clients {
		if p.Overlaps(c.prefix) {
			delete(w.clients, c)
		}
	}
	for n := range w.nets {
		if p.Overlaps(n) {
			delete(w.nets, n)
		}
	}
	for k := range w.told {
		if strings.HasPrefix(k, p.String()+" ") {
			delete(w.told, k)
		}
	}
}

// clientPrefix: one visitor. Of IPv6 a whole /64, which one machine has.
func clientPrefix(a netip.Addr) netip.Prefix {
	bits := 32
	if a.Is6() {
		bits = 64
	}
	p, _ := a.Prefix(bits)
	return p
}

// networkOf: the network an address is counted with as a whole. One who has
// an IPv6 /48 has 65 536 networks of the size of clientPrefix.
func networkOf(a netip.Addr) netip.Prefix {
	bits := 24
	if a.Is6() {
		bits = 48
	}
	p, _ := a.Prefix(bits)
	return p
}

type offence struct {
	prefix netip.Prefix
	addr   netip.Addr
	reason string
	count  int
	cdn    bool
	agent  string
}

// count takes the new requests of a site and says who is over a limit.
func (w *siteWatch) count(hits []shieldHit, lim shieldLimits, spare func(netip.Addr) bool) []offence {
	var out []offence
	over := func(p netip.Prefix, h shieldHit, reason string, n float64) {
		key := p.String() + " " + reason
		if h.cdn {
			key += " cdn"
		}
		if t, ok := w.told[key]; ok && h.at.Sub(t) < shieldRepeat {
			return
		}
		w.told[key] = h.at
		out = append(out, offence{p, h.client, reason, int(n), h.cdn, h.agent})
	}
	for _, h := range hits {
		weight := 1.0
		// Only a file that is there: the rest is answered by the application.
		static := h.status < 400 && !strings.Contains(h.path, ".php/") && staticRe.MatchString(h.path)
		if static {
			weight = 0.1
		}
		w.total.add(h.at, weight)
		if spare(h.client) {
			continue
		}
		p := clientPrefix(h.client)
		c := w.clients[clientKey{p, h.cdn}]
		if c == nil {
			makeRoom(w.clients)
			c = &clientStat{}
			w.clients[clientKey{p, h.cdn}] = c
		}
		c.pages.add(h.at, weight)
		if v := c.pages.value(h.at); v > float64(lim.Requests) {
			over(p, h, "requests", v)
		}
		if h.status == 404 || h.status == 403 || h.status == 400 {
			if m := h.at.Unix() / 60; m != c.missingAt || c.missing == nil {
				c.missing, c.missingAt = map[uint64]bool{}, m
			}
			probe := shieldProbeRe.MatchString(h.path)
			id := maphash.String(pathSeed, h.path)
			if (probe || !staticRe.MatchString(h.path)) && len(c.missing) <= lim.Scans && !c.missing[id] {
				c.missing[id] = true
				c.scans.add(h.at, map[bool]float64{true: 5, false: 1}[probe])
				if v := c.scans.value(h.at); v > float64(lim.Scans) {
					over(p, h, "scans", v)
				}
			}
		}
		if h.method == "POST" && shieldLoginRe.MatchString(h.path) {
			c.logins.add(h.at, 1)
			if v := c.logins.value(h.at); v > float64(lim.Logins) {
				over(p, h, "logins", v)
			}
		}
		if !h.cdn {
			np := networkOf(h.client)
			n := w.nets[np]
			if n == nil {
				makeRoom(w.nets)
				n = &netStat{clients: map[netip.Prefix]bool{}}
				w.nets[np] = n
			}
			n.pages.add(h.at, weight)
			if len(n.clients) < shieldNetClients {
				n.clients[p] = true
			}
			if v := n.pages.value(h.at); v > float64(lim.Requests*shieldNetFactor) && len(n.clients) >= shieldNetClients {
				over(np, h, "requests", v)
			}
		}
	}
	return out
}

// settle looks at the site as a whole and forgets who went away. It says
// whether an attack from many addresses has just been recognized.
func (w *siteWatch) settle(now time.Time, lim shieldLimits) bool {
	v := w.total.value(now)
	limit := max(float64(lim.Attack), attackOver*w.usual)
	began := false
	switch {
	case w.attack == nil && v >= limit && len(w.clients) >= attackClients:
		w.attack = &shieldAttack{Since: now.Unix(), Peak: int(v), Clients: len(w.clients), last: now}
		began = true
	case w.attack != nil && v >= limit/2:
		w.attack.last = now
		if int(v) > w.attack.Peak {
			w.attack.Peak, w.attack.Clients = int(v), len(w.clients)
		}
	case w.attack != nil && now.Sub(w.attack.last) >= attackQuiet:
		w.attack = nil
	}
	m := now.Unix() / 60
	if m == w.minute {
		return began
	}
	w.minute = m
	if w.attack == nil {
		w.usual = w.usual*0.95 + v*0.05
	}
	for p, c := range w.clients {
		if c.pages.minute < m-1 {
			delete(w.clients, p)
		}
	}
	for p, n := range w.nets {
		if n.pages.minute < m-1 {
			delete(w.nets, p)
		}
	}
	for k, t := range w.told {
		if now.Sub(t) >= shieldRepeat {
			delete(w.told, k)
		}
	}
	return began
}

func openLog(path string) (*os.File, os.FileInfo, error) {
	f, err := os.OpenFile(path, os.O_RDONLY|syscall.O_NOFOLLOW|syscall.O_NONBLOCK, 0)
	if err != nil {
		return nil, nil, err
	}
	fi, err := f.Stat()
	if err != nil || !fi.Mode().IsRegular() {
		_ = f.Close()
		return nil, nil, os.ErrInvalid
	}
	return f, fi, nil
}

// read returns what came since the last call: from the end at the first one,
// and across a rotation (the rest of the old file, then the new one).
func (w *siteWatch) read(path string) []shieldHit {
	if w.f == nil {
		f, _, err := openLog(path)
		if err != nil {
			return nil
		}
		_, _ = f.Seek(0, io.SeekEnd)
		w.f = f
		return nil
	}
	hits := w.drain()
	old, err := w.f.Stat()
	if err != nil {
		w.close()
		return hits
	}
	if f, fi, err := openLog(path); err == nil {
		if os.SameFile(old, fi) {
			_ = f.Close()
		} else {
			w.close()
			w.f = f
			hits = append(hits, w.drain()...)
		}
	}
	return hits
}

func (w *siteWatch) drain() []shieldHit {
	pos, err := w.f.Seek(0, io.SeekCurrent)
	fi, statErr := w.f.Stat()
	if err != nil || statErr != nil {
		return nil
	}
	skipped := false
	if fi.Size() < pos { // truncated
		pos, w.rest = 0, nil
	}
	if fi.Size()-pos > shieldMaxRead {
		pos, w.rest, skipped = fi.Size()-shieldMaxRead, nil, true
	}
	if _, err := w.f.Seek(pos, io.SeekStart); err != nil {
		return nil
	}
	b, err := io.ReadAll(io.LimitReader(w.f, shieldMaxRead))
	if err != nil {
		return nil
	}
	b = append(w.rest, b...)
	w.rest = nil
	if skipped {
		_, b, _ = bytes.Cut(b, []byte("\n"))
	}
	var hits []shieldHit
	for {
		line, more, ok := bytes.Cut(b, []byte("\n"))
		if !ok {
			if len(b) < 1<<20 {
				w.rest = bytes.Clone(b)
			}
			return hits
		}
		if h, ok := parseShieldHit(line); ok {
			hits = append(hits, h)
		}
		b = more
	}
}

func (w *siteWatch) close() {
	if w.f != nil {
		_ = w.f.Close()
	}
	w.f, w.rest = nil, nil
}

type botCheck struct {
	real bool
	at   time.Time
}

// lookups, for tests.
var (
	lookupAddr = net.DefaultResolver.LookupAddr
	lookupHost = net.DefaultResolver.LookupNetIP
)

// searchEngine: is it really the search engine it says it is? Its address
// has a name of the engine's, and that name has the address.
func searchEngine(ctx context.Context, a netip.Addr) bool {
	ctx, cancel := context.WithTimeout(ctx, 2*time.Second)
	defer cancel()
	names, err := lookupAddr(ctx, a.String())
	if err != nil {
		return false
	}
	for _, n := range names {
		n = strings.ToLower(strings.TrimSuffix(n, "."))
		if !slices.ContainsFunc(searchHosts, func(s string) bool { return strings.HasSuffix(n, s) }) {
			continue
		}
		back, err := lookupHost(ctx, "ip", n)
		if err == nil && slices.ContainsFunc(back, func(b netip.Addr) bool { return b.Unmap() == a }) {
			return true
		}
	}
	return false
}

// spared: never counted. The local network and the server itself (sites that
// call one another), and who the administrator allowed.
func (s *shield) spared(own []netip.Addr) func(netip.Addr) bool {
	return func(a netip.Addr) bool {
		return a.IsPrivate() || a.IsLoopback() || a.IsLinkLocalUnicast() || a.IsUnspecified() || carrierNAT.Contains(a) || slices.Contains(own, a) || s.allowed(a)
	}
}

func ownAddresses() []netip.Addr {
	var out []netip.Addr
	addrs, _ := net.InterfaceAddrs()
	for _, a := range addrs {
		if p, err := netip.ParsePrefix(a.String()); err == nil {
			out = append(out, p.Addr().Unmap())
		}
	}
	return out
}

func (l shieldLimits) strict() shieldLimits {
	l.Requests, l.Scans, l.Logins = max(1, l.Requests/shieldStrictBy), max(1, l.Scans/shieldStrictBy), max(1, l.Logins/shieldStrictBy)
	return l
}

// tick reads the logs once and blocks who is over the limits. The names of
// search engines are asked for without the lock: it may take seconds.
func (s *shield) tick(ctx context.Context, env *Env, domains map[string]string, now time.Time) error {
	type found struct {
		domain string
		block  bool
		offence
	}
	var all []found
	s.mu.Lock()
	dirty := s.expire(now)
	for d, w := range s.sites {
		if m, _ := s.mode(d, now); domains[d] == "" || m == shieldOff {
			w.close()
			delete(s.sites, d)
		}
	}
	spare := s.spared(ownAddresses())
	for d, path := range domains {
		mode, strict := s.mode(d, now)
		if mode == shieldOff {
			continue
		}
		w := s.sites[d]
		if w == nil {
			w = newSiteWatch()
			s.sites[d] = w
		}
		lim := s.state.Limits
		if strict {
			lim = lim.strict()
		}
		for _, o := range w.count(w.read(path), lim, spare) {
			all = append(all, found{d, mode == shieldBlock && !o.cdn, o})
		}
		if w.settle(now, s.state.Limits) {
			s.note(shieldEvent{At: now.Unix(), Domain: d, Kind: "attack", Count: w.attack.Peak})
			dirty = true
		}
	}
	ask := map[netip.Addr]bool{}
	for _, f := range all {
		if f.prefix.IsSingleIP() || f.prefix.Addr().Is6() {
			if _, known := s.bots[f.addr]; !known && searchBotRe.MatchString(f.agent) && len(ask) < maxBotChecks {
				ask[f.addr] = true
			}
		}
	}
	s.mu.Unlock()
	checked := map[netip.Addr]botCheck{}
	for a := range ask {
		checked[a] = botCheck{searchEngine(ctx, a), now}
	}

	s.mu.Lock()
	defer s.mu.Unlock()
	for a, c := range checked {
		s.bots[a] = c
	}
	blocked := false
	for _, f := range all {
		if s.bots[f.addr].real && f.reason != "logins" {
			continue
		}
		// The setting may have changed meanwhile.
		mode, _ := s.mode(f.domain, now)
		block := f.block && mode == shieldBlock && !s.allowed(f.addr) && s.block(f.domain, f.offence, now)
		blocked = blocked || block
		s.note(shieldEvent{At: now.Unix(), Domain: f.domain, Kind: f.reason, Prefix: f.prefix.String(), Count: f.count, Blocked: block, CDN: f.cdn})
		dirty = true
	}
	if blocked {
		if err := s.apply(ctx, env, now); err != nil {
			return err
		}
	}
	if dirty {
		return writeShieldFile(env, shieldLogPath(env), s.log)
	}
	return nil
}

func (s *shield) note(e shieldEvent) {
	s.log.Events = append(s.log.Events, e)
	if n := len(s.log.Events) - shieldMaxEvents; n > 0 {
		s.log.Events = slices.Delete(s.log.Events, 0, n)
	}
}

// block adds one; longer for who was blocked within the last day.
func (s *shield) block(domain string, o offence, now time.Time) bool {
	strikes, at := 0, -1
	for i, b := range s.log.Blocks {
		if b.Prefix == o.prefix.String() {
			strikes, at = b.Strikes, i
		}
	}
	if at < 0 && len(s.log.Blocks) >= shieldMaxBlocks {
		return false
	}
	length := time.Duration(s.state.Limits.Minutes) * time.Minute
	for range min(strikes, 6) {
		length *= 4
	}
	b := shieldBlocked{Prefix: o.prefix.String(), Domain: domain, Reason: o.reason, Count: o.count, At: now.Unix(), Until: now.Add(min(length, shieldLongest)).Unix(), Strikes: strikes + 1}
	if at >= 0 {
		b.Until = max(b.Until, s.log.Blocks[at].Until)
		s.log.Blocks[at] = b
	} else {
		s.log.Blocks = append(s.log.Blocks, b)
	}
	return true
}

// expire forgets blocks that ended over a day ago, and lets a block that has
// just ended be told and made again.
func (s *shield) expire(now time.Time) bool {
	n := len(s.log.Blocks)
	s.log.Blocks = slices.DeleteFunc(s.log.Blocks, func(b shieldBlocked) bool { return now.Unix()-b.Until > int64(shieldStrikes/time.Second) })
	for i := range s.log.Blocks {
		if b := &s.log.Blocks[i]; b.Until <= now.Unix() && !b.over {
			b.over = true
			if p, err := netip.ParsePrefix(b.Prefix); err == nil {
				for _, w := range s.sites {
					w.forget(p)
				}
			}
		}
	}
	for a, c := range s.bots {
		if now.Sub(c.at) > 24*time.Hour {
			delete(s.bots, a)
		}
	}
	return len(s.log.Blocks) != n
}

// ShieldRun follows the logs while the module is on; started by the agent.
func ShieldRun(ctx context.Context, env *Env, logf func(string, ...any)) {
	if env.Cfg.DryRun {
		return
	}
	s, err := shieldOf(env)
	if err != nil {
		logf("protection of sites: %v", err)
		return
	}
	s.mu.Lock()
	// The firewall was emptied by a restart of the server.
	if err := s.apply(ctx, env, time.Now()); err != nil {
		logf("protection of sites: %v", err)
	}
	s.mu.Unlock()
	tick := time.NewTicker(shieldTick)
	defer tick.Stop()
	said := ""
	for {
		select {
		case <-ctx.Done():
			return
		case <-tick.C:
		}
		s.mu.Lock()
		on := s.state.Enabled
		if !on {
			for d, w := range s.sites {
				w.close()
				delete(s.sites, d)
			}
		}
		s.mu.Unlock()
		if !on {
			continue
		}
		domains := map[string]string{}
		for _, st := range allSiteStates(env.Cfg) {
			domains[st.Domain] = env.Cfg.AccessLogDir + "/" + st.Domain + ".log"
		}
		msg := ""
		if err := s.tick(ctx, env, domains, time.Now()); err != nil {
			msg = err.Error()
		}
		if msg != said && msg != "" {
			logf("protection of sites: %s", msg)
		}
		said = msg
	}
}
