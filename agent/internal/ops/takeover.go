package ops

import (
	"context"
	"crypto/tls"
	"encoding/json"
	"errors"
	"fmt"
	"net"
	"net/http"
	"net/url"
	"os"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"time"

	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/protocol"
)

// Taking over the sites of the server the panel was installed on (install.sh
// --takeover). Until then the web server that served them (Apache, nginx)
// keeps ports 80 and 443 and the sites keep running there; the edge listens
// on other ports (8080/8444) and the sites are copied into the panel from
// this server itself (import with the source "local"), checked there with
// the panel's internal certificate. The switch stops the old web server,
// moves the edge onto 80 and 443 and keeps the old one masked; a rollback
// brings it back while the copies stay in the panel.
//
// State: <state dir>/takeover.json, written by the installer; the edge's
// ports and the panel's certificate come from two files its Caddyfile
// imports (ports.caddy in the global options, panel-tls.caddy in the panel's
// block when it has a domain).

type takeoverState struct {
	State     string   `json:"state"` // pending | switched
	HTTPPort  int      `json:"http_port"`
	HTTPSPort int      `json:"https_port"`
	Services  []string `json:"services"` // the old web servers' units
	// PanelTLS: the panel's domain waits with an internal certificate (no
	// ACME while another server holds 80 and 443).
	PanelTLS   bool   `json:"panel_tls"`
	Since      string `json:"since,omitempty"`
	SwitchedAt string `json:"switched_at,omitempty"`
}

var takeoverUnitRe = regexp.MustCompile(`^[A-Za-z0-9@._-]{1,128}\.service$`)

func takeoverFile(env *Env) string { return filepath.Join(env.Cfg.StateDir, "takeover.json") }

func takeoverPortsFile(env *Env) string {
	return filepath.Join(filepath.Dir(env.Cfg.ProxyConfig), "ports.caddy")
}

func takeoverPanelTLSFile(env *Env) string {
	return filepath.Join(filepath.Dir(env.Cfg.ProxyConfig), "panel-tls.caddy")
}

// loadTakeover: nil when no takeover is under way.
func loadTakeover(env *Env) (*takeoverState, error) {
	b, err := os.ReadFile(takeoverFile(env))
	if os.IsNotExist(err) {
		return nil, nil
	}
	if err != nil {
		return nil, err
	}
	var st takeoverState
	if err := json.Unmarshal(b, &st); err != nil {
		return nil, fmt.Errorf("takeover.json: %w", err)
	}
	if st.State != "pending" && st.State != "switched" {
		return nil, fmt.Errorf("takeover.json: unknown state %q", st.State)
	}
	if st.HTTPPort < 1 || st.HTTPPort > 65535 || st.HTTPSPort < 1 || st.HTTPSPort > 65535 {
		return nil, fmt.Errorf("takeover.json: ports")
	}
	for _, u := range st.Services {
		if !takeoverUnitRe.MatchString(u) {
			return nil, fmt.Errorf("takeover.json: unit %q", u)
		}
	}
	return &st, nil
}

func saveTakeover(env *Env, st *takeoverState) error {
	b, err := json.MarshalIndent(st, "", "  ")
	if err != nil {
		return err
	}
	return env.FS.WriteFile(takeoverFile(env), append(b, '\n'), 0o600, fsx.Root)
}

// writeEdgePorts: the edge on its own ports (aside) or on 80 and 443.
func writeEdgePorts(env *Env, st *takeoverState, aside bool) error {
	owner, err := lookupGroupOwner(env, env.Cfg.ProxyGroup)
	if err != nil {
		return err
	}
	ports := "# Managed by WSPanel agent (takeover): the edge on 80 and 443.\n"
	tls := "# Managed by WSPanel agent (takeover): the panel's own certificate.\n"
	if aside {
		ports = fmt.Sprintf("# Managed by WSPanel agent (takeover): another web server has 80 and 443 until the switch.\nhttp_port %d\nhttps_port %d\n", st.HTTPPort, st.HTTPSPort)
		tls = "# Managed by WSPanel agent (takeover): no public certificate until the switch.\ntls internal\n"
	}
	if err := env.FS.WriteFile(takeoverPortsFile(env), []byte(ports), 0o640, owner); err != nil {
		return err
	}
	if st.PanelTLS {
		return env.FS.WriteFile(takeoverPanelTLSFile(env), []byte(tls), 0o640, owner)
	}
	return nil
}

func reloadEdge(ctx context.Context, env *Env) error {
	if err := validateEdge(ctx, env); err != nil {
		return err
	}
	_, err := env.Exec.Run(ctx, "systemctl", "reload", env.Cfg.ProxyUnit)
	return err
}

// takeoverStatus (takeover.status): the takeover and the old web servers.
func takeoverStatus(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	if err := decode(raw, &struct{}{}); err != nil {
		return nil, err
	}
	st, err := loadTakeover(env)
	if err != nil {
		return nil, err
	}
	if st == nil {
		return map[string]any{"state": "none"}, nil
	}
	services := []map[string]any{}
	for _, u := range st.Services {
		res, _ := env.Exec.Run(ctx, "systemctl", "is-active", u)
		services = append(services, map[string]any{"unit": u, "active": strings.TrimSpace(res.Stdout) == "active"})
	}
	return map[string]any{"state": st.State, "http_port": st.HTTPPort, "https_port": st.HTTPSPort, "services": services,
		"panel_tls": st.PanelTLS, "since": st.Since, "switched_at": st.SwitchedAt}, nil
}

// takeoverStopOld (takeover.stop_old): the old web servers stop (the last
// sync copies what they no longer change); takeover.start_old brings them
// back when that fails.
func takeoverStopOld(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	return takeoverOld(ctx, env, raw, "stop")
}

func takeoverStartOld(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	return takeoverOld(ctx, env, raw, "start")
}

func takeoverOld(ctx context.Context, env *Env, raw json.RawMessage, action string) (any, error) {
	if err := decode(raw, &struct{}{}); err != nil {
		return nil, err
	}
	st, err := loadTakeover(env)
	if err != nil {
		return nil, err
	}
	if st == nil || st.State != "pending" {
		return nil, protocol.Conflict("no takeover waits for its switch")
	}
	for _, u := range st.Services {
		if _, err := env.Exec.Run(ctx, "systemctl", action, u); err != nil {
			return nil, fmt.Errorf("%s %s: %w", action, u, err)
		}
	}
	return map[string]any{"services": st.Services, "action": action}, nil
}

// takeoverSwitch (takeover.switch): the old web servers stop for good
// (disabled and masked: nothing starts them again), the edge takes 80 and
// 443. Whatever fails puts the old ones back.
func takeoverSwitch(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	if err := decode(raw, &struct{}{}); err != nil {
		return nil, err
	}
	st, err := loadTakeover(env)
	if err != nil {
		return nil, err
	}
	if st == nil || st.State != "pending" {
		return nil, protocol.Conflict("no takeover waits for its switch")
	}
	back := func(cause error) error {
		bctx := context.WithoutCancel(ctx)
		_ = writeEdgePorts(env, st, true)
		_ = reloadEdge(bctx, env)
		for _, u := range st.Services {
			_, _ = env.Exec.Run(bctx, "systemctl", "unmask", u)
			_, _ = env.Exec.Run(bctx, "systemctl", "enable", u)
			_, _ = env.Exec.Run(bctx, "systemctl", "start", u)
		}
		return cause
	}
	for _, u := range st.Services {
		if _, err := env.Exec.Run(ctx, "systemctl", "stop", u); err != nil {
			return nil, back(fmt.Errorf("stop %s: %w", u, err))
		}
	}
	if err := writeEdgePorts(env, st, false); err != nil {
		return nil, back(err)
	}
	if err := reloadEdge(ctx, env); err != nil {
		return nil, back(fmt.Errorf("the edge on ports 80 and 443: %w", err))
	}
	if err := takeoverEdgeListens(ctx, env, 443); err != nil {
		return nil, back(err)
	}
	// Nothing starts them again (a reboot, a package upgrade): what cannot be
	// masked is said, the switch stands.
	warnings := []string{}
	for _, u := range st.Services {
		for _, verb := range []string{"disable", "mask"} {
			if _, err := env.Exec.Run(ctx, "systemctl", verb, u); err != nil {
				warnings = append(warnings, fmt.Sprintf("systemctl %s %s: %v", verb, u, err))
			}
		}
	}
	st.State, st.SwitchedAt = "switched", time.Now().UTC().Format(time.RFC3339)
	if err := saveTakeover(env, st); err != nil {
		return nil, back(err)
	}
	return map[string]any{"state": st.State, "services": st.Services, "warnings": warnings}, nil
}

// takeoverEdgeListens: the reload took the port (a reload that cannot bind
// keeps the old configuration and says so only in its log).
func takeoverEdgeListens(_ context.Context, env *Env, port int) error {
	if env.Cfg.DryRun {
		return nil
	}
	var last error
	for i := 0; i < 10; i++ {
		c, err := net.DialTimeout("tcp", net.JoinHostPort("127.0.0.1", strconv.Itoa(port)), time.Second)
		if err == nil {
			c.Close()
			return nil
		}
		last = err
		time.Sleep(500 * time.Millisecond)
	}
	return fmt.Errorf("the edge does not listen on %d: %w", port, last)
}

// takeoverRollback (takeover.rollback): the old web servers serve again,
// the edge goes back aside. The sites copied into the panel stay.
func takeoverRollback(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	if err := decode(raw, &struct{}{}); err != nil {
		return nil, err
	}
	st, err := loadTakeover(env)
	if err != nil {
		return nil, err
	}
	if st == nil || st.State != "switched" {
		return nil, protocol.Conflict("the sites were not taken over")
	}
	if err := writeEdgePorts(env, st, true); err != nil {
		return nil, err
	}
	if err := reloadEdge(ctx, env); err != nil {
		_ = writeEdgePorts(env, st, false)
		_ = reloadEdge(context.WithoutCancel(ctx), env)
		return nil, fmt.Errorf("the edge aside: %w", err)
	}
	for _, u := range st.Services {
		_, _ = env.Exec.Run(ctx, "systemctl", "unmask", u)
		_, _ = env.Exec.Run(ctx, "systemctl", "enable", u)
	}
	var failed []string
	for _, u := range st.Services {
		if _, err := env.Exec.Run(ctx, "systemctl", "start", u); err != nil {
			failed = append(failed, u)
		}
	}
	st.State, st.SwitchedAt = "pending", ""
	if err := saveTakeover(env, st); err != nil {
		return nil, err
	}
	if len(failed) > 0 {
		return nil, fmt.Errorf("the edge is aside again, but %s did not start: see journalctl -u %s", strings.Join(failed, ", "), failed[0])
	}
	return map[string]any{"state": st.State, "services": st.Services}, nil
}

// takeoverFinish (takeover.finish): done; the old web servers stay
// installed, stopped and masked (removing them is the administrator's),
// the port the copies were checked on closes.
func takeoverFinish(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	if err := decode(raw, &struct{}{}); err != nil {
		return nil, err
	}
	st, err := loadTakeover(env)
	if err != nil {
		return nil, err
	}
	if st == nil || st.State != "switched" {
		return nil, protocol.Conflict("the sites were not taken over yet")
	}
	if err := os.Remove(takeoverFile(env)); err != nil {
		return nil, err
	}
	// The port the copies were checked on closes again.
	_, _ = env.Exec.Run(ctx, "ufw", "delete", "allow", strconv.Itoa(st.HTTPSPort)+"/tcp")
	return map[string]any{"state": "none", "services": st.Services}, nil
}

// takeoverCheck (takeover.check): each site asked over HTTPS on this
// server, the way a visitor asks it (its name in SNI and Host, no redirect
// followed). Before the switch: through the edge on its own port and,
// beside it, through the old web server on 443, so the two answers can be
// compared before anything stops. After the switch: through the edge on 443.
// Certificates are not checked: the copies have the panel's internal one
// until the switch, and a public one may still be on its way after it.
func takeoverCheck(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Domains []string `json:"domains"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	st, err := loadTakeover(env)
	if err != nil {
		return nil, err
	}
	if st == nil {
		return nil, protocol.Conflict("no takeover is under way")
	}
	if len(p.Domains) == 0 || len(p.Domains) > 500 {
		return nil, protocol.Invalid("domains: 1 to 500")
	}
	for _, d := range p.Domains {
		if _, _, err := loadSite(env, d); err != nil {
			return nil, err
		}
	}
	edge, old := 443, 0
	if st.State == "pending" {
		edge, old = st.HTTPSPort, 443
	}
	results := make([]map[string]any, len(p.Domains))
	sem := make(chan struct{}, 8)
	done := make(chan struct{})
	for i, d := range p.Domains {
		go func(i int, d string) {
			sem <- struct{}{}
			defer func() { <-sem; done <- struct{}{} }()
			r := map[string]any{"domain": d, "panel": takeoverProbe(ctx, env, d, "https", edge)}
			if old > 0 {
				r["old"] = takeoverOldAnswer(ctx, env, d, old)
			}
			r["ok"], r["problem"] = takeoverVerdict(r["panel"].(map[string]any), r["old"])
			results[i] = r
		}(i, d)
	}
	for range p.Domains {
		<-done
	}
	return map[string]any{"state": st.State, "port": edge, "sites": results}, nil
}

// takeoverOldAnswer: the old server's answer for the site. Over HTTPS when
// it serves the site there (its certificate names it); a server that has
// no HTTPS for the site answers 443 with another site's certificate and
// page (its default vhost), so then it is asked over HTTP on port 80.
func takeoverOldAnswer(ctx context.Context, env *Env, domain string, port int) map[string]any {
	r := takeoverProbe(ctx, env, domain, "https", port)
	if _, answered := r["status"]; answered && r["cert_match"] != false {
		return r
	}
	h := takeoverProbe(ctx, env, domain, "http", 80)
	if _, answered := h["status"]; !answered {
		return r
	}
	return h
}

// takeoverProbe: one GET / of the site through 127.0.0.1:port.
func takeoverProbe(ctx context.Context, env *Env, domain, scheme string, port int) map[string]any {
	if env.Cfg.DryRun {
		return map[string]any{"status": 200, "ms": 0, "scheme": scheme}
	}
	addr := net.JoinHostPort("127.0.0.1", strconv.Itoa(port))
	client := &http.Client{
		Timeout: 10 * time.Second,
		Transport: &http.Transport{
			DialContext: func(ctx context.Context, _, _ string) (net.Conn, error) {
				return (&net.Dialer{Timeout: 3 * time.Second}).DialContext(ctx, "tcp", addr)
			},
			TLSClientConfig:   &tls.Config{ServerName: domain, InsecureSkipVerify: true}, //nolint:gosec // see takeoverCheck
			DisableKeepAlives: true,
		},
		CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse },
	}
	req, _ := http.NewRequestWithContext(ctx, http.MethodGet, scheme+"://"+domain+"/", nil)
	req.Header.Set("User-Agent", "wspanel-takeover-check")
	start := time.Now()
	resp, err := client.Do(req)
	out := map[string]any{"ms": time.Since(start).Milliseconds(), "scheme": scheme}
	if err != nil {
		out["error"] = takeoverErr(err)
		return out
	}
	defer resp.Body.Close()
	out["status"] = resp.StatusCode
	if resp.TLS != nil && len(resp.TLS.PeerCertificates) > 0 {
		out["cert_match"] = resp.TLS.PeerCertificates[0].VerifyHostname(domain) == nil
	}
	if loc := resp.Header.Get("Location"); loc != "" {
		out["location"] = loc
	}
	return out
}

// takeoverErr: the reason without Go's "Get "https://…": " prefix.
func takeoverErr(err error) string {
	var ue *url.Error
	if errors.As(err, &ue) {
		err = ue.Err
	}
	return err.Error()
}

// takeoverVerdict: the panel's copy answers (no server error), and as the
// old server does: a page where it gives a page, a redirect where it
// redirects. What the old server cannot answer is not held against the copy.
func takeoverVerdict(panel map[string]any, oldAny any) (bool, string) {
	ps, _ := panel["status"].(int)
	if ps == 0 {
		return false, fmt.Sprintf("the panel does not answer: %v", panel["error"])
	}
	if ps >= 500 {
		return false, fmt.Sprintf("the panel answers HTTP %d", ps)
	}
	old, _ := oldAny.(map[string]any)
	was, _ := old["status"].(int)
	if was == 0 || was >= 500 {
		return true, ""
	}
	// Plain HTTP sending the visitor to HTTPS says nothing of the site's page.
	if loc, _ := old["location"].(string); old["scheme"] == "http" && was/100 == 3 && strings.HasPrefix(loc, "https://") {
		return true, ""
	}
	if was/100 != ps/100 {
		return false, fmt.Sprintf("the old server answers HTTP %d, the panel HTTP %d", was, ps)
	}
	return true, ""
}
