package ops

import (
	"bufio"
	"bytes"
	"compress/zlib"
	"context"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"time"

	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/protocol"
)

// sys.vulnerabilities: installed Debian packages with known holes. What is
// vulnerable says the Debian Security Tracker (the list made for debsecan,
// per release); which holes are being used in attacks, CISA's catalogue.
// Nothing is installed here, the panel only tells. Nothing about the server
// leaves it: both lists are downloaded whole.

var (
	trackerURL = func(codename string) string {
		return "https://security-tracker.debian.org/tracker/debsecan/release/1/" + codename
	}
	kevURL     = "https://www.cisa.gov/sites/default/files/feeds/known_exploited_vulnerabilities.json"
	osRelease  = "/etc/os-release"
	codenameRe = regexp.MustCompile(`^[a-z]{2,30}$`)
	cveRe      = regexp.MustCompile(`^CVE-\d{4}-\d{4,}$`)
)

type vulnFinding struct {
	ID       string `json:"id"`
	Urgency  string `json:"urgency,omitempty"` // high | medium | low
	Remote   bool   `json:"remote,omitempty"`
	Exploits bool   `json:"exploited,omitempty"` // in CISA's catalogue
	Fixed    bool   `json:"fixed"`               // an update that solves it is out
	Summary  string `json:"summary,omitempty"`
}

type vulnPackage struct {
	Source   string        `json:"source"`
	Version  string        `json:"version"`
	Packages []string      `json:"packages"`
	Findings []vulnFinding `json:"findings"`
}

type vulnReport struct {
	Supported bool          `json:"supported"`
	Release   string        `json:"release,omitempty"`
	Checked   string        `json:"checked,omitempty"`
	KEV       bool          `json:"kev"` // the catalogue could be read
	Packages  []vulnPackage `json:"packages"`
	Unfixed   int           `json:"unfixed"` // further holes Debian has no update for
}

func debianCodename() string {
	b, err := os.ReadFile(osRelease)
	if err != nil {
		return ""
	}
	v := map[string]string{}
	for _, l := range strings.Split(string(b), "\n") {
		if k, val, ok := strings.Cut(l, "="); ok {
			v[k] = strings.Trim(strings.TrimSpace(val), `"'`)
		}
	}
	if v["ID"] != "debian" || !codenameRe.MatchString(v["VERSION_CODENAME"]) {
		return ""
	}
	return v["VERSION_CODENAME"]
}

func download(ctx context.Context, url string, most int64) ([]byte, error) {
	ctx, cancel := context.WithTimeout(ctx, 2*time.Minute)
	defer cancel()
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, url, nil)
	if err != nil {
		return nil, err
	}
	resp, err := http.DefaultClient.Do(req)
	if err != nil {
		return nil, err
	}
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		return nil, fmt.Errorf("%s: HTTP %d", url, resp.StatusCode)
	}
	b, err := io.ReadAll(io.LimitReader(resp.Body, most+1))
	if err == nil && int64(len(b)) > most {
		err = fmt.Errorf("%s: too large", url)
	}
	return b, err
}

func sysVulnerabilities(ctx context.Context, env *Env, _ json.RawMessage) (any, error) {
	out := vulnReport{Packages: []vulnPackage{}, Release: debianCodename()}
	if out.Release == "" {
		return out, nil
	}
	out.Supported = true
	packed, err := download(ctx, trackerURL(out.Release), 64<<20)
	if err != nil {
		return nil, protocol.Conflict("the list of vulnerabilities cannot be downloaded: " + err.Error())
	}
	z, err := zlib.NewReader(bytes.NewReader(packed))
	if err != nil {
		return nil, fmt.Errorf("the list of vulnerabilities: %w", err)
	}
	exploited, err := exploitedCVEs(ctx, env)
	out.KEV = err == nil
	// Source package and version of everything installed.
	res, err := env.Exec.Run(ctx, "dpkg-query", "-W", "-f=${Package}\t${db:Status-Abbrev}\t${source:Package}\t${source:Version}\n")
	if err != nil {
		return nil, err
	}
	installed := map[string]map[string][]string{} // source -> version -> packages
	for _, l := range strings.Split(res.Stdout, "\n") {
		f := strings.Split(l, "\t")
		if len(f) != 4 || len(f[1]) < 2 || f[1][1] != 'i' {
			continue
		}
		if installed[f[2]] == nil {
			installed[f[2]] = map[string][]string{}
		}
		if !slices.Contains(installed[f[2]][f[3]], f[0]) {
			installed[f[2]][f[3]] = append(installed[f[2]][f[3]], f[0])
		}
	}
	found, unfixed, err := matchVulnerabilities(io.LimitReader(z, 512<<20), installed, exploited)
	if err != nil {
		return nil, err
	}
	out.Packages, out.Unfixed, out.Checked = found, unfixed, time.Now().UTC().Format(time.RFC3339)
	return out, nil
}

// exploitedCVEs: CISA's catalogue; the last one when it cannot be reached.
func exploitedCVEs(ctx context.Context, env *Env) (map[string]bool, error) {
	path := filepath.Join(env.Cfg.StateDir, "kev.json")
	parse := func(b []byte) (map[string]bool, []string) {
		var k struct {
			Vulnerabilities []struct {
				ID string `json:"cveID"`
			} `json:"vulnerabilities"`
		}
		_ = json.Unmarshal(b, &k)
		ids, list := map[string]bool{}, []string{}
		for _, v := range k.Vulnerabilities {
			if cveRe.MatchString(v.ID) {
				ids[v.ID] = true
				list = append(list, v.ID)
			}
		}
		return ids, list
	}
	b, err := download(ctx, kevURL, 32<<20)
	if err == nil {
		if ids, list := parse(b); len(ids) > 0 {
			keep, _ := json.Marshal(list)
			if env.FS.MkdirAll(env.Cfg.StateDir, 0o700, fsx.Root) == nil {
				_ = env.FS.WriteFile(path, keep, 0o600, fsx.Root)
			}
			return ids, nil
		}
		err = fmt.Errorf("%s: no vulnerabilities in it", kevURL)
	}
	kept, readErr := os.ReadFile(path)
	if readErr != nil {
		return nil, err
	}
	var list []string
	if json.Unmarshal(kept, &list) != nil {
		return nil, err
	}
	ids := map[string]bool{}
	for _, id := range list {
		ids[id] = true
	}
	return ids, nil
}

// matchVulnerabilities reads debsecan's format: "VERSION 1", the
// vulnerabilities (name,flags,summary), an empty line, and which package has
// which: "package,number,flags,version fixed in unstable,versions fixed
// elsewhere". The flags are B or S (binary or source package), the urgency,
// R for remote and F when this release has a fix.
// Listed is what an update solves and what is used in attacks; the rest
// (hundreds of holes Debian holds for minor) is only counted.
func matchVulnerabilities(r io.Reader, installed map[string]map[string][]string, exploited map[string]bool) ([]vulnPackage, int, error) {
	sc := bufio.NewScanner(r)
	sc.Buffer(make([]byte, 1<<16), 4<<20)
	if !sc.Scan() || sc.Text() != "VERSION 1" {
		return nil, 0, fmt.Errorf("the list of vulnerabilities has an unknown format")
	}
	type vuln struct{ name, summary string }
	var vulns []vuln
	for sc.Scan() && sc.Text() != "" {
		f := strings.SplitN(sc.Text(), ",", 3)
		if len(f) != 3 {
			return nil, 0, fmt.Errorf("the list of vulnerabilities is damaged")
		}
		vulns = append(vulns, vuln{f[0], f[2]})
	}
	binaries := map[string]map[string][]string{}
	for src, versions := range installed {
		for v, names := range versions {
			for _, n := range names {
				if binaries[n] == nil {
					binaries[n] = map[string][]string{}
				}
				binaries[n][v] = append(binaries[n][v], src)
			}
		}
	}
	found := map[[2]string]*vulnPackage{}
	unfixed, rows := 0, 0
	for sc.Scan() && sc.Text() != "" {
		rows++
		f := strings.SplitN(sc.Text(), ",", 5)
		if len(f) != 5 || len(f[2]) < 4 {
			return nil, 0, fmt.Errorf("the list of vulnerabilities is damaged")
		}
		n, err := strconv.Atoi(f[1])
		if err != nil || n < 0 || n >= len(vulns) {
			return nil, 0, fmt.Errorf("the list of vulnerabilities is damaged")
		}
		binary := f[2][0] == 'B'
		have := installed[f[0]]
		if binary {
			have = binaries[f[0]]
		}
		for version, names := range have {
			if (f[3] != "" && compareDebian(version, f[3]) >= 0) || slices.Contains(strings.Fields(f[4]), version) {
				continue
			}
			v := vulnFinding{ID: vulns[n].name, Summary: vulns[n].summary, Remote: f[2][2] == 'R', Fixed: f[2][3] == 'F', Exploits: exploited[vulns[n].name],
				Urgency: map[byte]string{'H': "high", 'M': "medium", 'L': "low"}[f[2][1]]}
			if !v.Fixed && !v.Exploits {
				unfixed++
				continue
			}
			src := f[0]
			if binary {
				src, names = names[0], []string{f[0]}
			}
			key := [2]string{src, version}
			if found[key] == nil {
				found[key] = &vulnPackage{Source: src, Version: version}
			}
			for _, name := range names {
				if !slices.Contains(found[key].Packages, name) {
					found[key].Packages = append(found[key].Packages, name)
				}
			}
			found[key].Findings = append(found[key].Findings, v)
		}
	}
	if err := sc.Err(); err != nil {
		return nil, 0, err
	}
	if rows == 0 {
		return nil, 0, fmt.Errorf("the list of vulnerabilities is empty")
	}
	out := []vulnPackage{}
	weight := func(v vulnFinding) int {
		return map[string]int{"high": 3, "medium": 2, "low": 1}[v.Urgency] + map[bool]int{true: 10}[v.Exploits]
	}
	for _, p := range found {
		slices.Sort(p.Packages)
		slices.SortFunc(p.Findings, func(a, b vulnFinding) int {
			if d := weight(b) - weight(a); d != 0 {
				return d
			}
			return strings.Compare(b.ID, a.ID)
		})
		out = append(out, *p)
	}
	slices.SortFunc(out, func(a, b vulnPackage) int {
		if d := weight(b.Findings[0]) - weight(a.Findings[0]); d != 0 {
			return d
		}
		return strings.Compare(a.Source+" "+a.Version, b.Source+" "+b.Version)
	})
	return out, unfixed, nil
}

// compareDebian orders two Debian versions as dpkg does ([epoch:]upstream[-revision]).
func compareDebian(a, b string) int {
	split := func(v string) (int, string, string) {
		epoch := 0
		if e, rest, ok := strings.Cut(v, ":"); ok {
			if n, err := strconv.Atoi(e); err == nil {
				epoch, v = n, rest
			}
		}
		if i := strings.LastIndexByte(v, '-'); i >= 0 {
			return epoch, v[:i], v[i+1:]
		}
		return epoch, v, ""
	}
	ea, ua, ra := split(a)
	eb, ub, rb := split(b)
	if ea != eb {
		return ea - eb
	}
	if d := compareDebianPart(ua, ub); d != 0 {
		return d
	}
	return compareDebianPart(ra, rb)
}

func compareDebianPart(a, b string) int {
	digit := func(s string, i int) bool { return i < len(s) && s[i] >= '0' && s[i] <= '9' }
	// "~" before the end, the end before letters, letters before the rest.
	order := func(s string, i int) int {
		switch {
		case i >= len(s) || digit(s, i):
			return 0
		case s[i] == '~':
			return -1
		case s[i] >= 'a' && s[i] <= 'z', s[i] >= 'A' && s[i] <= 'Z':
			return int(s[i])
		}
		return int(s[i]) + 256
	}
	i, j := 0, 0
	for i < len(a) || j < len(b) {
		for (i < len(a) && !digit(a, i)) || (j < len(b) && !digit(b, j)) {
			if d := order(a, i) - order(b, j); d != 0 {
				return d
			}
			i, j = i+1, j+1
		}
		for i < len(a) && a[i] == '0' {
			i++
		}
		for j < len(b) && b[j] == '0' {
			j++
		}
		first := 0
		for digit(a, i) && digit(b, j) {
			if first == 0 {
				first = int(a[i]) - int(b[j])
			}
			i, j = i+1, j+1
		}
		if digit(a, i) {
			return 1
		}
		if digit(b, j) {
			return -1
		}
		if first != 0 {
			return first
		}
	}
	return 0
}
