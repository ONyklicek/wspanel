package ops

import (
	"io"
	"net"
	"regexp"
	"strings"
	"testing"
)

func TestDefinersGoFromLinesOfAnyLength(t *testing.T) {
	clause := "DEFINER=`shop`@`localhost`"
	pad := strings.Repeat("x", 1<<20)
	for name, in := range map[string]string{
		"short":        "CREATE " + clause + " VIEW v;\nSELECT 1;\n",
		"no newline":   "CREATE " + clause + " VIEW v",
		"over the cut": pad[:len(pad)-20] + clause + pad,
		"long, twice":  clause + pad + pad + clause + "\nend",
		"no clause":    pad + pad + "\n" + pad,
		"empty":        "",
	} {
		out, err := io.ReadAll(withoutDefiners(strings.NewReader(in)))
		if err != nil {
			t.Fatalf("%s: %v", name, err)
		}
		if want := strings.ReplaceAll(in, clause, ""); string(out) != want {
			t.Errorf("%s: %d bytes instead of %d", name, len(out), len(want))
		}
	}
	// Whatever the length around it, a clause is never cut in two.
	for shift := range 60 {
		in := strings.Repeat("y", 1<<20-1<<10-30+shift) + clause + strings.Repeat("z", 3000)
		out, _ := io.ReadAll(withoutDefiners(strings.NewReader(in)))
		if strings.Contains(string(out), "DEFINER") || len(out) != len(in)-len(clause) {
			t.Fatalf("shift %d: %d bytes", shift, len(out))
		}
	}
}

func TestAListingIsReadByLinesOfBoundedLength(t *testing.T) {
	var got []string
	w := &boundedLines{max: 5, line: func(s string) { got = append(got, s) }}
	for _, p := range []string{"ab", "c\nlonger than five\n", "\nx"} {
		if n, err := w.Write([]byte(p)); n != len(p) || err != nil {
			t.Fatal(n, err)
		}
	}
	w.flush()
	if strings.Join(got, "|") != "abc|longe|x" {
		t.Errorf("%q", got)
	}
}

func TestAnEndlessAnswerIsCut(t *testing.T) {
	a, b := net.Pipe()
	defer a.Close()
	go func() {
		for {
			if _, err := b.Write(make([]byte, 100)); err != nil {
				return
			}
		}
	}()
	defer b.Close()
	n, err := io.Copy(io.Discard, &cappedConn{Conn: a, left: 1000})
	if n != 1000 || err == nil {
		t.Errorf("%d bytes, %v", n, err)
	}
}

func TestTheBannedAddressIsTheOneMariaDBSaw(t *testing.T) {
	line := regexp.MustCompile(`failregex = (.*)`).FindStringSubmatch(mariadbFail2banFilter)[1]
	re := regexp.MustCompile(strings.ReplaceAll(line, "<HOST>", `([0-9.]+)`))
	for in, want := range map[string]string{
		`2026-12-31 10:00:00 5 [Warning] Access denied for user 'app'@'203.0.113.5' (using password: YES)`:             "203.0.113.5",
		`2026-12-31 10:00:00 5 [Warning] Access denied for user 'x'@'198.51.100.9'@'203.0.113.5' (using password: NO)`: "203.0.113.5",
		`2026-12-31 10:00:00 5 [Warning] Access denied for user 'app'@'203.0.113.5' to database 'shop'`:                "203.0.113.5",
	} {
		if m := re.FindStringSubmatch(in); m == nil || m[1] != want {
			t.Errorf("%s: %v", in, m)
		}
	}
}

func TestWebRulesNameTheirHeadersAndVariables(t *testing.T) {
	for _, bad := range []string{
		"request_header {vars.h} x", "request_header * * a b", "request_header @m Host x", "request_header /a X-Forwarded-For x",
		"request_header -X-*", "request_header {\n\t{vars.h} x\n}", "vars trusted_proxy true", "vars wsp_host x", "vars * client_ip x",
		"vars {\n\ttrusted_proxy true\n}", "vars {a} b",
	} {
		if err := checkDirectives(bad); err == nil {
			t.Errorf("must be refused: %s", bad)
		}
	}
	for _, good := range []string{
		"request_header X-Api-Version 2", "request_header -Cookie", "request_header @old +X-Old 1", "request_header * X-A b", "vars theme dark",
		"@old path /old/*\nvars @old section old", "vars {\n\ta b\n}",
	} {
		if err := checkDirectives(good); err != nil {
			t.Errorf("%s: %v", good, err)
		}
	}
	for _, bad := range []map[string]any{
		{"handler": "vars", "trusted_proxy": true},
		{"handler": "headers", "request": map[string]any{"replace": map[string]any{"*": []any{}}}},
		{"handler": "headers", "request": map[string]any{"set": map[string]any{"{http.vars.h}": []any{"x"}}}},
	} {
		if err := checkAdapted(bad); err == nil {
			t.Errorf("must be refused: %v", bad)
		}
	}
}
