package ops

import (
	"context"
	"crypto/tls"
	"encoding/json"
	"io"
	"net"
	"net/http"
	"net/url"
	"regexp"
	"strconv"
	"time"
)

// siteCompression shows what a visitor gets: the home page and the first
// stylesheet and script it links, each asked for through the edge (as a
// browser would, over TLS on this server) once without and once with
// compression. Read-only; the answer is sizes and the encoding used.

type compressionProbe struct {
	Path        string `json:"path"`
	Status      int    `json:"status,omitempty"`
	ContentType string `json:"content_type,omitempty"`
	Encoding    string `json:"encoding,omitempty"` // "" = sent uncompressed
	Size        int64  `json:"size"`               // bytes without compression
	Transferred int64  `json:"transferred"`        // bytes with it
	Error       string `json:"error,omitempty"`
}

const probeMaxBody = 32 << 20

var (
	probeCSSRe = regexp.MustCompile(`(?i)<link[^>]+href=["']([^"'#]+\.css(\?[^"'#]*)?)["']`)
	probeJSRe  = regexp.MustCompile(`(?i)<script[^>]+src=["']([^"'#]+\.m?js(\?[^"'#]*)?)["']`)
)

func siteCompression(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Domain string `json:"domain"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	st, _, err := loadSite(env, p.Domain)
	if err != nil {
		return nil, err
	}
	level := ""
	if st.Edge != nil {
		level = st.Edge.Compression
	}
	out := map[string]any{"domain": p.Domain, "compression": level, "precompress": st.Edge != nil && st.Edge.Precompress}
	if env.Cfg.DryRun {
		out["dry_run"], out["probes"] = true, []compressionProbe{}
		return out, nil
	}

	// The edge on this server: 443, or its own port while another web
	// server still holds 443 (takeover).
	addr := "127.0.0.1:443"
	if tk, _ := loadTakeover(env); tk != nil && tk.State == "pending" {
		addr = "127.0.0.1:" + strconv.Itoa(tk.HTTPSPort)
	}
	client := &http.Client{
		Timeout: 15 * time.Second,
		Transport: &http.Transport{
			DialContext: func(ctx context.Context, _, _ string) (net.Conn, error) {
				return (&net.Dialer{Timeout: 3 * time.Second}).DialContext(ctx, "tcp", addr)
			},
			// Only sizes are measured: a site on the internal CA (or one whose
			// certificate is still on its way) is measured all the same.
			TLSClientConfig:    &tls.Config{ServerName: p.Domain, InsecureSkipVerify: true}, //nolint:gosec
			ForceAttemptHTTP2:  true,
			DisableCompression: true, // Accept-Encoding is ours, the body is counted as sent
		},
		CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse },
	}
	base := &url.URL{Scheme: "https", Host: p.Domain, Path: "/"}

	home, body := probeCompression(ctx, client, base)
	probes := []compressionProbe{home}
	for _, re := range []*regexp.Regexp{probeCSSRe, probeJSRe} {
		m := re.FindSubmatch(body)
		if m == nil {
			continue
		}
		ref, err := url.Parse(string(m[1]))
		if err != nil {
			continue
		}
		u := base.ResolveReference(ref)
		if u.Host != p.Domain || u.Scheme != "https" {
			continue // another site or a CDN: not this server's
		}
		pr, _ := probeCompression(ctx, client, u)
		probes = append(probes, pr)
	}
	out["probes"] = probes
	return out, nil
}

// probeCompression asks for u twice; the uncompressed body comes back (for
// the home page's links).
func probeCompression(ctx context.Context, client *http.Client, u *url.URL) (compressionProbe, []byte) {
	pr := compressionProbe{Path: u.RequestURI()}
	get := func(accept string, keep bool) (*http.Response, int64, []byte, error) {
		req, _ := http.NewRequestWithContext(ctx, http.MethodGet, u.String(), nil)
		req.Header.Set("Accept-Encoding", accept)
		req.Header.Set("User-Agent", "wspanel-compression-probe")
		resp, err := client.Do(req)
		if err != nil {
			return nil, 0, nil, err
		}
		defer resp.Body.Close()
		var kept []byte
		var n int64
		if keep {
			kept, err = io.ReadAll(io.LimitReader(resp.Body, probeMaxBody))
			n = int64(len(kept))
		} else {
			n, err = io.Copy(io.Discard, io.LimitReader(resp.Body, probeMaxBody))
		}
		return resp, n, kept, err
	}
	plain, size, body, err := get("identity", true)
	if err != nil {
		pr.Error = err.Error()
		return pr, nil
	}
	pr.Status, pr.ContentType, pr.Size = plain.StatusCode, plain.Header.Get("Content-Type"), size
	packed, sent, _, err := get("zstd, br, gzip", false)
	if err != nil {
		pr.Error = err.Error()
		return pr, body
	}
	pr.Encoding, pr.Transferred = packed.Header.Get("Content-Encoding"), sent
	return pr, body
}
