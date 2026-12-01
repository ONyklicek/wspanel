package ops

import (
	"bufio"
	"context"
	"encoding/json"
	"io"
	"net/url"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strings"
	"syscall"

	"wspanel/agent/internal/fsx"
)

// Traffic stats from the edge's per-site JSON access log. Each call reads
// what was added since the last one (offset kept per site, reset when the
// log rotates) and returns it summed up by hour; the panel adds the hours up.

type trafficBucket struct {
	Hour     int64 `json:"hour"` // unix time, start of the hour (UTC)
	Requests int64 `json:"requests"`
	Bytes    int64 `json:"bytes"`
	S2xx     int64 `json:"s2xx"`
	S3xx     int64 `json:"s3xx"`
	S4xx     int64 `json:"s4xx"`
	S5xx     int64 `json:"s5xx"`
	Bots     int64 `json:"bots"`
	TotalMs  int64 `json:"total_ms"` // sum of response times
	// Pages: requests that are not static files (the app answered them),
	// their summed time and a histogram of their response times over
	// latencyEdges (the last bucket is everything slower), so percentiles add
	// up across hours.
	Pages    int64               `json:"pages"`
	PagesMs  int64               `json:"pages_ms"`
	Latency  []int64             `json:"latency"`
	Slow     map[string][2]int64 `json:"slow"` // page path -> [requests, summed ms], the slowest in total
	Paths    map[string]int64    `json:"paths"`
	IPs      map[string]int64    `json:"ips"`
	Referers map[string]int64    `json:"referers"` // other sites linking here (host)
}

type trafficCursor struct {
	Inode  uint64 `json:"inode"`
	Offset int64  `json:"offset"`
}

// latencyEdges: upper bounds (ms) of the response-time histogram buckets.
var latencyEdges = []int64{10, 25, 50, 100, 200, 300, 500, 750, 1000, 1500, 2000, 3000, 5000, 10000}

// staticRe: files the web server hands out itself (not the app's pages).
var staticRe = regexp.MustCompile(`(?i)\.(css|js|mjs|map|png|jpe?g|gif|webp|avif|svg|ico|bmp|woff2?|ttf|eot|otf|mp4|webm|ogg|mp3|wav|pdf|zip|gz|txt|webmanifest)$`)

func latencyBucket(ms int64) int {
	for i, edge := range latencyEdges {
		if ms <= edge {
			return i
		}
	}
	return len(latencyEdges)
}

var botRe = regexp.MustCompile(`(?i)bot|crawl|spider|slurp|curl|wget|python-requests|go-http-client|headless|scrapy`)

const (
	trafficMaxLines = 200000
	trafficTop      = 25
)

func trafficCursorPath(env *Env, domain string) string {
	return filepath.Join(env.Cfg.StateDir, "traffic", domain+".json")
}

func siteTraffic(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Domain string `json:"domain"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	_, l, err := loadSite(env, p.Domain)
	if err != nil {
		return nil, err
	}
	f, err := os.Open(l.AccessLog)
	if os.IsNotExist(err) {
		return map[string]any{"domain": p.Domain, "buckets": []trafficBucket{}, "more": false}, nil
	}
	if err != nil {
		return nil, err
	}
	defer f.Close()
	fi, err := f.Stat()
	if err != nil {
		return nil, err
	}
	var inode uint64
	if st, ok := fi.Sys().(*syscall.Stat_t); ok {
		inode = uint64(st.Ino)
	}
	var cur trafficCursor
	if b, err := os.ReadFile(trafficCursorPath(env, p.Domain)); err == nil {
		_ = json.Unmarshal(b, &cur)
	}
	if cur.Inode != inode || cur.Offset > fi.Size() { // rotated or truncated: from the start
		cur = trafficCursor{Inode: inode}
	}
	if _, err := f.Seek(cur.Offset, io.SeekStart); err != nil {
		return nil, err
	}
	buckets, read, more := aggregateAccessLog(bufio.NewReaderSize(f, 1<<16), p.Domain)
	cur.Offset += read
	b, _ := json.Marshal(cur)
	if err := env.FS.MkdirAll(filepath.Dir(trafficCursorPath(env, p.Domain)), 0o700, fsx.Root); err != nil {
		return nil, err
	}
	if err := env.FS.WriteFile(trafficCursorPath(env, p.Domain), b, 0o600, fsx.Root); err != nil {
		return nil, err
	}
	return map[string]any{"domain": p.Domain, "buckets": buckets, "more": more}, nil
}

// aggregateAccessLog sums complete lines (a line still being written stays
// for the next call). Returns the buckets, the bytes consumed and whether
// the line limit stopped it early.
func aggregateAccessLog(r *bufio.Reader, domain string) ([]trafficBucket, int64, bool) {
	byHour := map[int64]*trafficBucket{}
	var read int64
	lines := 0
	for lines < trafficMaxLines {
		line, err := r.ReadBytes('\n')
		if err != nil { // EOF: an incomplete last line is left for later
			break
		}
		read += int64(len(line))
		lines++
		var e struct {
			Ts       float64 `json:"ts"`
			Status   int     `json:"status"`
			Size     int64   `json:"size"`
			Duration float64 `json:"duration"`
			Request  struct {
				ClientIP string              `json:"client_ip"`
				RemoteIP string              `json:"remote_ip"`
				URI      string              `json:"uri"`
				Headers  map[string][]string `json:"headers"`
			} `json:"request"`
		}
		if json.Unmarshal(line, &e) != nil || e.Ts == 0 {
			continue
		}
		hour := int64(e.Ts) / 3600 * 3600
		bk := byHour[hour]
		if bk == nil {
			bk = &trafficBucket{Hour: hour, Latency: make([]int64, len(latencyEdges)+1), Slow: map[string][2]int64{}, Paths: map[string]int64{}, IPs: map[string]int64{}, Referers: map[string]int64{}}
			byHour[hour] = bk
		}
		bk.Requests++
		bk.Bytes += e.Size
		bk.TotalMs += int64(e.Duration * 1000)
		switch {
		case e.Status >= 500:
			bk.S5xx++
		case e.Status >= 400:
			bk.S4xx++
		case e.Status >= 300:
			bk.S3xx++
		default:
			bk.S2xx++
		}
		if ua := first(e.Request.Headers["User-Agent"]); ua == "" || botRe.MatchString(ua) {
			bk.Bots++
		}
		path, _, _ := strings.Cut(e.Request.URI, "?")
		if len(path) > 200 {
			path = path[:200]
		}
		bk.Paths[path]++
		if ms := int64(e.Duration * 1000); !staticRe.MatchString(path) && e.Status != 304 && e.Status != 101 {
			bk.Pages++
			bk.PagesMs += ms
			bk.Latency[latencyBucket(ms)]++
			s := bk.Slow[path]
			bk.Slow[path] = [2]int64{s[0] + 1, s[1] + ms}
		}
		ip := e.Request.ClientIP
		if ip == "" {
			ip = e.Request.RemoteIP
		}
		bk.IPs[ip]++
		if ref := first(e.Request.Headers["Referer"]); ref != "" {
			if u, err := url.Parse(ref); err == nil && u.Host != "" && !strings.EqualFold(u.Hostname(), domain) {
				bk.Referers[strings.ToLower(u.Hostname())]++
			}
		}
	}
	out := make([]trafficBucket, 0, len(byHour))
	for _, bk := range byHour {
		bk.Paths, bk.IPs, bk.Referers = topN(bk.Paths), topN(bk.IPs), topN(bk.Referers)
		bk.Slow = slowest(bk.Slow)
		out = append(out, *bk)
	}
	sort.Slice(out, func(i, j int) bool { return out[i].Hour < out[j].Hour })
	return out, read, lines >= trafficMaxLines
}

func first(v []string) string {
	if len(v) == 0 {
		return ""
	}
	return v[0]
}

// slowest keeps the trafficTop pages that took the most time in total
// (requests x time: what slows the site down most).
func slowest(m map[string][2]int64) map[string][2]int64 {
	if len(m) <= trafficTop {
		return m
	}
	keys := make([]string, 0, len(m))
	for k := range m {
		keys = append(keys, k)
	}
	sort.Slice(keys, func(i, j int) bool {
		a, b := m[keys[i]][1], m[keys[j]][1]
		return a > b || (a == b && keys[i] < keys[j])
	})
	out := make(map[string][2]int64, trafficTop)
	for _, k := range keys[:trafficTop] {
		out[k] = m[k]
	}
	return out
}

// topN keeps the trafficTop largest counts.
func topN(m map[string]int64) map[string]int64 {
	if len(m) <= trafficTop {
		return m
	}
	keys := make([]string, 0, len(m))
	for k := range m {
		keys = append(keys, k)
	}
	sort.Slice(keys, func(i, j int) bool { return m[keys[i]] > m[keys[j]] || (m[keys[i]] == m[keys[j]] && keys[i] < keys[j]) })
	out := make(map[string]int64, trafficTop)
	for _, k := range keys[:trafficTop] {
		out[k] = m[k]
	}
	return out
}
