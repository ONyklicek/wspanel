package ops

import (
	"bufio"
	"bytes"
	"context"
	"encoding/json"
	"io"
	"os"
	"strings"
	"syscall"

	"wspanel/agent/internal/protocol"
)

// site.traffic_window: requests, 5xx and page response times of a site in an
// exact time window (a deploy's before and after), from the end of its
// access log backwards: the hourly sums are too coarse for "the 30 minutes
// since the deploy".

const windowMaxRead = 64 << 20

type windowStats struct {
	Requests int64   `json:"requests"`
	S5xx     int64   `json:"s5xx"`
	Pages    int64   `json:"pages"`
	PagesMs  int64   `json:"pages_ms"`
	Latency  []int64 `json:"latency"` // over latencyEdges, like the hourly buckets
}

func siteTrafficWindow(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Domain string  `json:"domain"`
		From   float64 `json:"from"` // unix time
		To     float64 `json:"to"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if p.To <= p.From || p.To-p.From > 7*24*3600 {
		return nil, protocol.Invalid("from/to: a window of at most 7 days")
	}
	_, l, err := loadSite(env, p.Domain)
	if err != nil {
		return nil, err
	}
	out := windowStats{Latency: make([]int64, len(latencyEdges)+1)}
	f, err := os.OpenFile(l.AccessLog, os.O_RDONLY|syscall.O_NOFOLLOW|syscall.O_NONBLOCK, 0)
	if os.IsNotExist(err) {
		return out, nil
	}
	if err != nil {
		return nil, err
	}
	defer f.Close()
	fi, err := f.Stat()
	if err != nil || !fi.Mode().IsRegular() {
		return nil, protocol.Invalid("access log: not a regular file")
	}
	// Back from the end in steps until the window's start is behind us.
	start := fi.Size()
	for start > 0 && fi.Size()-start < windowMaxRead {
		step := int64(4 << 20)
		if start < step {
			step = start
		}
		start -= step
		buf := make([]byte, 4096)
		n, _ := f.ReadAt(buf, start)
		if ts := firstTS(buf[:n], start > 0); ts > 0 && ts < p.From {
			break
		}
	}
	if _, err := f.Seek(start, io.SeekStart); err != nil {
		return nil, err
	}
	r := bufio.NewReaderSize(f, 1<<20)
	if start > 0 {
		_, _ = r.ReadBytes('\n') // a partial first line
	}
	for {
		line, err := r.ReadBytes('\n')
		if err != nil {
			break
		}
		var e struct {
			Ts       float64 `json:"ts"`
			Status   int     `json:"status"`
			Duration float64 `json:"duration"`
			Request  struct {
				URI string `json:"uri"`
			} `json:"request"`
		}
		if !bytes.Contains(line, []byte(`"ts"`)) || json.Unmarshal(line, &e) != nil || e.Ts < p.From || e.Ts >= p.To {
			continue
		}
		out.Requests++
		if e.Status >= 500 {
			out.S5xx++
		}
		path, _, _ := strings.Cut(e.Request.URI, "?")
		if ms := int64(e.Duration * 1000); !staticRe.MatchString(path) && e.Status != 304 && e.Status != 101 {
			out.Pages++
			out.PagesMs += ms
			out.Latency[latencyBucket(ms)]++
		}
	}
	return out, nil
}

// firstTS: the ts of the first whole line in a piece of the log.
func firstTS(b []byte, partial bool) float64 {
	if partial {
		i := bytes.IndexByte(b, '\n')
		if i < 0 {
			return 0
		}
		b = b[i+1:]
	}
	line, _, _ := bytes.Cut(b, []byte("\n"))
	var e struct {
		Ts float64 `json:"ts"`
	}
	if json.Unmarshal(line, &e) != nil {
		return 0
	}
	return e.Ts
}
