package ops

import (
	"bufio"
	"bytes"
	"context"
	"encoding/json"
	"regexp"
	"sort"
	"strconv"
	"strings"
)

// Continuous profiling (Excimer): the requests' sampled call stacks from the
// site's spool, summed per hour and endpoint ("GET /orders/{n}"), the
// stacks kept collapsed ("a;b;c" -> samples) for flame graphs.

const (
	profileMaxEndpoints = 100 // per hour; the rest is "(ostatní)"
	profileMaxStacks    = 300 // per endpoint and hour; the rest is one "(ostatní)" stack
	profileSpoolMax     = 64 << 20
)

type profileEndpoint struct {
	Requests int64            `json:"requests"`
	Ms       int64            `json:"ms"`
	Samples  int64            `json:"samples"`
	Stacks   map[string]int64 `json:"stacks"`
}

var (
	pathNumRe = regexp.MustCompile(`/\d+(?:/|$)`)
	pathIDRe  = regexp.MustCompile(`/(?:[0-9a-fA-F]{8}-[0-9a-fA-F-]{27}|[0-9a-fA-F]{16,}|[A-Za-z0-9_-]{22,})(?:/|$)`)
)

// endpointOf: a request's method and path with its ids taken out.
func endpointOf(method, uri string) string {
	for _, re := range []*regexp.Regexp{pathIDRe, pathNumRe} {
		for re.MatchString(uri) {
			uri = re.ReplaceAllStringFunc(uri, func(m string) string {
				if strings.HasSuffix(m, "/") {
					return "/{id}/"
				}
				return "/{id}"
			})
		}
	}
	if uri == "" {
		uri = "/"
	}
	return method + " " + uri
}

// siteProfiles (site.profiles): takes the spool over (renamed first, so new
// requests start a fresh one) and returns it summed by hour and endpoint.
func siteProfiles(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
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
	reading := l.ProfileSpool + ".reading"
	// A previous run's file left behind (the agent stopped mid-way) is read first.
	if _, _, ok := siteFileStat(ctx, env, l.User, reading); !ok {
		if _, _, ok := siteFileStat(ctx, env, l.User, l.ProfileSpool); !ok {
			return map[string]any{"domain": p.Domain, "hours": map[int64]map[string]*profileEndpoint{}}, nil
		}
		if _, err := env.Exec.Run(ctx, "setpriv", append(userCreds(l.User), "/usr/bin/mv", "-f", "--", l.ProfileSpool, reading)...); err != nil {
			return nil, err
		}
	}
	data := siteFileRange(ctx, env, l.User, reading, 0, profileSpoolMax)
	_, _ = env.Exec.Run(ctx, "setpriv", append(userCreds(l.User), "/usr/bin/rm", "-f", "--", reading)...)
	return map[string]any{"domain": p.Domain, "hours": aggregateProfiles(data, l.Home)}, nil
}

func aggregateProfiles(data []byte, home string) map[int64]map[string]*profileEndpoint {
	hours := map[int64]map[string]*profileEndpoint{}
	sc := bufio.NewScanner(bytes.NewReader(data))
	sc.Buffer(make([]byte, 1<<20), 16<<20)
	for sc.Scan() {
		var r struct {
			T int64  `json:"t"`
			M string `json:"m"`
			U string `json:"u"`
			D int64  `json:"d"`
			S string `json:"s"`
		}
		if json.Unmarshal(sc.Bytes(), &r) != nil || r.T == 0 || r.S == "" {
			continue
		}
		hour := r.T / 3600 * 3600
		eps := hours[hour]
		if eps == nil {
			eps = map[string]*profileEndpoint{}
			hours[hour] = eps
		}
		name := endpointOf(r.M, r.U)
		if _, ok := eps[name]; !ok && len(eps) >= profileMaxEndpoints {
			name = "(ostatní)"
		}
		ep := eps[name]
		if ep == nil {
			ep = &profileEndpoint{Stacks: map[string]int64{}}
			eps[name] = ep
		}
		ep.Requests++
		ep.Ms += r.D
		for _, line := range strings.Split(r.S, "\n") {
			i := strings.LastIndexByte(line, ' ')
			if i <= 0 {
				continue
			}
			n, err := strconv.ParseInt(line[i+1:], 10, 64)
			if err != nil || n <= 0 {
				continue
			}
			stack := cleanStack(line[:i], home)
			ep.Stacks[stack] += n
			ep.Samples += n
		}
	}
	for _, eps := range hours {
		for _, ep := range eps {
			ep.Stacks = topStacks(ep.Stacks)
		}
	}
	return hours
}

// cleanStack: frames with the site's paths shortened and releases taken out.
func cleanStack(stack, home string) string {
	frames := strings.Split(stack, ";")
	for i, f := range frames {
		frames[i], _ = cleanPath(f, home)
	}
	return strings.Join(frames, ";")
}

func topStacks(m map[string]int64) map[string]int64 {
	if len(m) <= profileMaxStacks {
		return m
	}
	keys := make([]string, 0, len(m))
	for k := range m {
		keys = append(keys, k)
	}
	sort.Slice(keys, func(i, j int) bool { return m[keys[i]] > m[keys[j]] || (m[keys[i]] == m[keys[j]] && keys[i] < keys[j]) })
	out := make(map[string]int64, profileMaxStacks+1)
	for i, k := range keys {
		if i < profileMaxStacks {
			out[k] = m[k]
		} else {
			out["(ostatní)"] += m[k]
		}
	}
	return out
}
