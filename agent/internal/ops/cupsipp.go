package ops

import (
	"bytes"
	"context"
	"encoding/binary"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"strings"
	"time"
)

// The jobs come from CUPS itself, by IPP (Get-Jobs) over its local socket:
// lpstat cannot tell a cancelled job from a printed one. The agent is root
// and says so with peer credentials, which CUPS checks against the socket,
// so it sees every job's owner and title.

var cupsSocket = "/run/cups/cups.sock"

// cupsGetJobs: set in tests (no CUPS there); nil = ask CUPS.
var cupsGetJobs func(ctx context.Context, which string) ([]map[string][]any, error)

const (
	ippTagOperation = 0x01
	ippTagJob       = 0x02
	ippTagEnd       = 0x03
	ippInteger      = 0x21
	ippBoolean      = 0x22
	ippEnum         = 0x23
	ippTextLang     = 0x35
	ippNameLang     = 0x36
	ippKeyword      = 0x44
	ippURI          = 0x45
	ippCharset      = 0x47
	ippLanguage     = 0x48
	ippName         = 0x42
)

// ippAttr writes one attribute (several values: the further ones nameless).
func ippAttr(b *bytes.Buffer, tag byte, name string, values ...[]byte) {
	for i, v := range values {
		b.WriteByte(tag)
		n := name
		if i > 0 {
			n = ""
		}
		_ = binary.Write(b, binary.BigEndian, uint16(len(n)))
		b.WriteString(n)
		_ = binary.Write(b, binary.BigEndian, uint16(len(v)))
		b.Write(v)
	}
}

func getJobsRequest(which string) []byte {
	var b bytes.Buffer
	b.Write([]byte{0x02, 0x00, 0x00, 0x0a, 0, 0, 0, 1}) // IPP 2.0, Get-Jobs, request 1
	b.WriteByte(ippTagOperation)
	ippAttr(&b, ippCharset, "attributes-charset", []byte("utf-8"))
	ippAttr(&b, ippLanguage, "attributes-natural-language", []byte("en"))
	ippAttr(&b, ippURI, "printer-uri", []byte("ipp://localhost/"))
	ippAttr(&b, ippName, "requesting-user-name", []byte("root"))
	ippAttr(&b, ippKeyword, "which-jobs", []byte(which))
	ippAttr(&b, ippBoolean, "my-jobs", []byte{0})
	limit := make([]byte, 4)
	binary.BigEndian.PutUint32(limit, 500)
	ippAttr(&b, ippInteger, "limit", limit)
	var req [][]byte
	for _, a := range []string{"job-id", "job-printer-uri", "job-originating-user-name", "job-name", "job-k-octets", "time-at-creation", "job-state", "job-state-reasons"} {
		req = append(req, []byte(a))
	}
	ippAttr(&b, ippKeyword, "requested-attributes", req...)
	b.WriteByte(ippTagEnd)
	return b.Bytes()
}

// parseGetJobs reads a Get-Jobs response into jobs (attribute name => its values).
func parseGetJobs(body []byte) ([]map[string][]any, error) {
	if len(body) < 8 {
		return nil, errors.New("ipp: short response")
	}
	if status := binary.BigEndian.Uint16(body[2:4]); status >= 0x0100 {
		if status == 0x0406 { // not found: no jobs
			return nil, nil
		}
		return nil, fmt.Errorf("ipp: status 0x%04x", status)
	}
	var jobs []map[string][]any
	var cur map[string][]any
	last := ""
	p := body[8:]
	read := func(n int) ([]byte, error) {
		if len(p) < n {
			return nil, errors.New("ipp: truncated")
		}
		v := p[:n]
		p = p[n:]
		return v, nil
	}
	for len(p) > 0 {
		tag := p[0]
		p = p[1:]
		if tag == ippTagEnd {
			break
		}
		if tag < 0x10 { // a group
			if tag == ippTagJob {
				cur = map[string][]any{}
				jobs = append(jobs, cur)
			} else {
				cur = nil
			}
			continue
		}
		nl, err := read(2)
		if err != nil {
			return nil, err
		}
		name, err := read(int(binary.BigEndian.Uint16(nl)))
		if err != nil {
			return nil, err
		}
		vl, err := read(2)
		if err != nil {
			return nil, err
		}
		val, err := read(int(binary.BigEndian.Uint16(vl)))
		if err != nil {
			return nil, err
		}
		if len(name) > 0 {
			last = string(name)
		}
		if cur == nil {
			continue
		}
		var v any
		switch tag {
		case ippInteger, ippEnum:
			if len(val) == 4 {
				v = int64(int32(binary.BigEndian.Uint32(val)))
			}
		case ippBoolean:
			v = len(val) == 1 && val[0] != 0
		case ippTextLang, ippNameLang: // language length, language, text length, text
			if len(val) >= 2 {
				ll := int(binary.BigEndian.Uint16(val))
				if len(val) >= 2+ll+2 {
					v = string(val[2+ll+2:])
				}
			}
		default:
			v = string(val)
		}
		if v != nil {
			cur[last] = append(cur[last], v)
		}
	}
	return jobs, nil
}

func ippGetJobs(ctx context.Context, which string) ([]map[string][]any, error) {
	client := &http.Client{Timeout: 20 * time.Second, Transport: &http.Transport{
		DialContext: func(ctx context.Context, _, _ string) (net.Conn, error) {
			var d net.Dialer
			return d.DialContext(ctx, "unix", cupsSocket)
		},
	}}
	req, err := http.NewRequestWithContext(ctx, http.MethodPost, "http://localhost/", bytes.NewReader(getJobsRequest(which)))
	if err != nil {
		return nil, err
	}
	req.Header.Set("Content-Type", "application/ipp")
	req.Header.Set("Authorization", "PeerCred root")
	res, err := client.Do(req)
	if err != nil {
		return nil, fmt.Errorf("CUPS does not answer: %w", err)
	}
	defer res.Body.Close()
	body, err := io.ReadAll(io.LimitReader(res.Body, 8<<20))
	if err != nil {
		return nil, err
	}
	if res.StatusCode != http.StatusOK {
		return nil, fmt.Errorf("CUPS: HTTP %d", res.StatusCode)
	}
	return parseGetJobs(body)
}

// ippJobs: Get-Jobs' answer as the panel's jobs.
func ippJobs(raw []map[string][]any) []cupsJob {
	str := func(j map[string][]any, k string) string {
		if v, ok := j[k]; ok && len(v) > 0 {
			if s, ok := v[0].(string); ok {
				return s
			}
		}
		return ""
	}
	num := func(j map[string][]any, k string) int64 {
		if v, ok := j[k]; ok && len(v) > 0 {
			if n, ok := v[0].(int64); ok {
				return n
			}
		}
		return 0
	}
	states := map[int64]string{3: "pending", 4: "held", 5: "printing", 6: "stopped", 7: "canceled", 8: "failed", 9: "completed"}
	jobs := []cupsJob{}
	for _, j := range raw {
		uri := str(j, "job-printer-uri")
		printer := uri[strings.LastIndex(uri, "/")+1:]
		id := num(j, "job-id")
		if id == 0 || !printerNameRe.MatchString(printer) {
			continue
		}
		state := states[num(j, "job-state")]
		if state == "" {
			state = "pending"
		}
		created := num(j, "time-at-creation")
		job := cupsJob{ID: fmt.Sprintf("%s-%d", printer, id), Printer: printer, User: str(j, "job-originating-user-name"),
			Title: str(j, "job-name"), Size: num(j, "job-k-octets") * 1024, Submitted: created, State: state}
		if created > 0 {
			job.When = time.Unix(created, 0).Format(time.RFC3339)
		}
		jobs = append(jobs, job)
	}
	return jobs
}
