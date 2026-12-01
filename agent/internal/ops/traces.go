package ops

import (
	"bufio"
	"bytes"
	"context"
	"encoding/json"
	"net/url"
	"sort"
)

// Tracing: requests timed by the opentelemetry hooks of the site's prepend
// (SQL, HTTP, Redis, views), summed per hour and endpoint. SQL keeps only its
// shape (values out); N+1 is the same query shape run many times within one
// request; a few slowest requests stay whole for a waterfall.

const (
	traceNPlusOne    = 5  // the same query this many times in one request
	traceSamples     = 3  // slowest requests kept per endpoint and hour
	traceTopQueries  = 30 // query shapes kept per endpoint and hour
	traceTopHosts    = 20
	traceSampleSpans = 300
)

type traceStat struct {
	Count int64   `json:"count"`
	Ms    float64 `json:"ms"`
	Max   float64 `json:"max"`
}

type traceN1 struct {
	Requests  int64 `json:"requests"`   // requests that repeated it
	MaxRepeat int64 `json:"max_repeat"` // the most times in one request
}

type traceSample struct {
	T      int64    `json:"t"`
	Ms     int64    `json:"ms"`
	Status int      `json:"status"`
	Memory int64    `json:"memory"`
	Spans  [][4]any `json:"spans"` // type, label, start ms, duration ms
}

type traceEndpoint struct {
	Requests int64                 `json:"requests"`
	Ms       int64                 `json:"ms"`
	ByType   map[string]*traceStat `json:"by_type"` // sql | http | cache | view
	Queries  map[string]*traceStat `json:"queries"`
	Hosts    map[string]*traceStat `json:"hosts"`
	N1       map[string]*traceN1   `json:"n1"`
	Samples  []traceSample         `json:"samples"`
}

func siteTraces(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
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
	reading := l.TraceSpool + ".reading"
	if _, _, ok := siteFileStat(ctx, env, l.User, reading); !ok {
		if _, _, ok := siteFileStat(ctx, env, l.User, l.TraceSpool); !ok {
			return map[string]any{"domain": p.Domain, "hours": map[int64]map[string]*traceEndpoint{}}, nil
		}
		if _, err := env.Exec.Run(ctx, "setpriv", append(userCreds(l.User), "/usr/bin/mv", "-f", "--", l.TraceSpool, reading)...); err != nil {
			return nil, err
		}
	}
	data := siteFileRange(ctx, env, l.User, reading, 0, profileSpoolMax)
	_, _ = env.Exec.Run(ctx, "setpriv", append(userCreds(l.User), "/usr/bin/rm", "-f", "--", reading)...)
	return map[string]any{"domain": p.Domain, "hours": aggregateTraces(data)}, nil
}

func addStat(m map[string]*traceStat, key string, ms float64) {
	s := m[key]
	if s == nil {
		s = &traceStat{}
		m[key] = s
	}
	s.Count++
	s.Ms += ms
	if ms > s.Max {
		s.Max = ms
	}
}

func spanLabel(typ, label string) string {
	switch typ {
	case "sql":
		return sqlShape(label)
	case "http":
		if u, err := url.Parse(label); err == nil && u.Host != "" {
			return u.Scheme + "://" + u.Host // the service, not each path
		}
	}
	return label
}

func aggregateTraces(data []byte) map[int64]map[string]*traceEndpoint {
	hours := map[int64]map[string]*traceEndpoint{}
	sc := bufio.NewScanner(bytes.NewReader(data))
	sc.Buffer(make([]byte, 1<<20), 16<<20)
	for sc.Scan() {
		var r struct {
			T   int64   `json:"t"`
			M   string  `json:"m"`
			U   string  `json:"u"`
			D   int64   `json:"d"`
			C   int     `json:"c"`
			Mem int64   `json:"mem"`
			Sp  [][]any `json:"sp"`
		}
		if json.Unmarshal(sc.Bytes(), &r) != nil || r.T == 0 {
			continue
		}
		hour := r.T / 3600 * 3600
		eps := hours[hour]
		if eps == nil {
			eps = map[string]*traceEndpoint{}
			hours[hour] = eps
		}
		name := endpointOf(r.M, r.U)
		if _, ok := eps[name]; !ok && len(eps) >= profileMaxEndpoints {
			name = "(ostatní)"
		}
		ep := eps[name]
		if ep == nil {
			ep = &traceEndpoint{ByType: map[string]*traceStat{}, Queries: map[string]*traceStat{}, Hosts: map[string]*traceStat{}, N1: map[string]*traceN1{}}
			eps[name] = ep
		}
		ep.Requests++
		ep.Ms += r.D
		perRequest := map[string]int64{}
		spans := make([][4]any, 0, len(r.Sp))
		for _, s := range r.Sp {
			if len(s) != 4 {
				continue
			}
			typ, _ := s[0].(string)
			label, _ := s[1].(string)
			start, _ := s[2].(float64)
			dur, _ := s[3].(float64)
			if typ == "" {
				continue
			}
			label = spanLabel(typ, label)
			addStat(ep.ByType, typ, dur)
			switch typ {
			case "sql":
				addStat(ep.Queries, label, dur)
				perRequest[label]++
			case "http":
				addStat(ep.Hosts, label, dur)
			}
			if len(spans) < traceSampleSpans {
				spans = append(spans, [4]any{typ, label, int64(start), dur})
			}
		}
		for q, n := range perRequest {
			if n >= traceNPlusOne {
				x := ep.N1[q]
				if x == nil {
					x = &traceN1{}
					ep.N1[q] = x
				}
				x.Requests++
				if n > x.MaxRepeat {
					x.MaxRepeat = n
				}
			}
		}
		sample := traceSample{T: r.T, Ms: r.D, Status: r.C, Memory: r.Mem, Spans: spans}
		ep.Samples = append(ep.Samples, sample)
		sort.Slice(ep.Samples, func(i, j int) bool { return ep.Samples[i].Ms > ep.Samples[j].Ms })
		if len(ep.Samples) > traceSamples {
			ep.Samples = ep.Samples[:traceSamples]
		}
	}
	for _, eps := range hours {
		for _, ep := range eps {
			ep.Queries = topTraceStats(ep.Queries, traceTopQueries)
			ep.Hosts = topTraceStats(ep.Hosts, traceTopHosts)
		}
	}
	return hours
}

func topTraceStats(m map[string]*traceStat, n int) map[string]*traceStat {
	if len(m) <= n {
		return m
	}
	keys := make([]string, 0, len(m))
	for k := range m {
		keys = append(keys, k)
	}
	sort.Slice(keys, func(i, j int) bool {
		return m[keys[i]].Ms > m[keys[j]].Ms || (m[keys[i]].Ms == m[keys[j]].Ms && keys[i] < keys[j])
	})
	out := make(map[string]*traceStat, n)
	for _, k := range keys[:n] {
		out[k] = m[k]
	}
	return out
}
