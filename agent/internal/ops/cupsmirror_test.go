package ops

import (
	"context"
	"os"
	"path/filepath"
	"strings"
	"testing"

	"wspanel/agent/internal/executor"
)

const printersConf = `# Printer configuration file for CUPS v2.4.10
NextPrinterId 5
<DefaultPrinter Office>
PrinterId 1
Info Office \#2
Location 2nd floor
MakeModel HP LaserJet
DeviceURI ipp://192.168.1.20/ipp/print
Shared Yes
AllowUser root
ErrorPolicy retry-job
Option media a4
</DefaultPrinter>
<Printer Labels>
DeviceURI socket://192.168.1.30:9100
Shared No
</Printer>
<Printer Desk>
DeviceURI usb://HP/LaserJet?serial=1
</Printer>
<Printer Scans>
DeviceURI smb://user:secret@pc/share
</Printer>
`

func TestThePrimaryHandsOutItsNetworkPrinters(t *testing.T) {
	env, _ := cupsEnv(t)
	dir := t.TempDir()
	oldConf, oldPPD := cupsPrintersConf, cupsPPDDir
	cupsPrintersConf, cupsPPDDir = filepath.Join(dir, "printers.conf"), dir
	t.Cleanup(func() { cupsPrintersConf, cupsPPDDir = oldConf, oldPPD })
	for f, b := range map[string]string{"printers.conf": printersConf, "Office.ppd": "*PPD-Adobe", "Desk.ppd": "*PPD-Adobe usb"} {
		if err := os.WriteFile(filepath.Join(dir, f), []byte(b), 0o600); err != nil {
			t.Fatal(err)
		}
	}
	if err := os.MkdirAll(mirrorDir(env), 0o700); err != nil {
		t.Fatal(err)
	}
	st := &mirrorState{Role: rolePrimary}
	if err := saveMirror(env, st); err != nil {
		t.Fatal(err)
	}
	files := func() map[string][]byte {
		t.Helper()
		if err := exportPrinters(context.Background(), env); err != nil {
			t.Fatal(err)
		}
		out := map[string][]byte{}
		_ = filepath.WalkDir(env.Cfg.StateDir, func(p string, d os.DirEntry, err error) error {
			if err == nil && d.Type().IsRegular() && strings.HasPrefix(filepath.Base(filepath.Dir(p))+filepath.Base(p), "cups-") || err == nil && p == printerCopiesPath(env) {
				out[p], _ = os.ReadFile(p)
			}
			return nil
		})
		return out
	}
	if c := copiesFrom(env, files()); c != nil {
		t.Fatalf("off unless chosen: %+v", c)
	}
	st.Printers = true
	_ = saveMirror(env, st)
	c := copiesFrom(env, files())
	if c == nil || len(c.Printers) != 3 {
		t.Fatalf("%+v", c)
	}
	office, scans := c.Printers[0], c.Printers[2]
	if office.Name != "Office" || !office.Default || !office.Shared || office.Info != "Office #2" || office.Options["media"] != "a4" || !office.Driver || string(c.ppd["Office"]) != "*PPD-Adobe" {
		t.Errorf("%+v %q", office, c.ppd)
	}
	if scans.URI != "smb://user:secret@pc/share" || scans.Driver || c.ppd["Desk"] != nil {
		t.Errorf("%+v", scans)
	}
	if have := loadCopiedPrinters(env); len(have) != 3 {
		t.Errorf("what goes when it is removed on the other server: %v", have)
	}
	st.Printers = false
	_ = saveMirror(env, st)
	if c := copiesFrom(env, files()); c != nil {
		t.Errorf("switched off: %+v", c)
	}
}

func TestTheStandbyFollowsThePrimarysPrinters(t *testing.T) {
	env, dr := cupsEnv(t)
	if err := os.MkdirAll(mirrorDir(env), 0o700); err != nil {
		t.Fatal(err)
	}
	if err := saveMirror(env, &mirrorState{Role: roleStandby}); err != nil {
		t.Fatal(err)
	}
	respond := dr.Responder
	dr.Responder = func(c executor.Call) (executor.Result, error) {
		if c.Name == "lpstat" && c.Args[0] == "-v" {
			return executor.Result{Stdout: "device for Office: ipp://192.168.1.20/ipp/print\ndevice for Old: socket://192.168.1.9\ndevice for Own: socket://192.168.1.8\ndevice for Desk: usb://HP/x\n"}, nil
		}
		return respond(c)
	}
	if err := saveCopiedPrinters(env, map[string]string{"Old": "x", "Office": ""}); err != nil {
		t.Fatal(err)
	}
	from := &printerCopies{Printers: []printerCopy{
		{Name: "Office", URI: "ipp://192.168.1.21/ipp/print", Info: "Office", Default: true, Driver: true, OnError: "retry-job"},
		{Name: "Desk", URI: "socket://192.168.1.31"},
		{Name: "Raw", URI: "socket://192.168.1.30:9100", Options: map[string]string{"media": "a4"}},
		{Name: "Lost", URI: "socket://192.168.1.33", Driver: true},
	}, ppd: map[string][]byte{"Office": []byte("*PPD")}}
	did, problems := copyPrinters(context.Background(), env, from)
	calls := strings.Join(lpadminCalls(dr), "\n")
	for _, want := range []string{"-p Office -E -v ipp://192.168.1.21/ipp/print -D Office -L  -P ", "-d Office", "-x Old",
		"-p Raw -E -v socket://192.168.1.30:9100 -D  -L  -m raw -o media-default=a4", "-p Raw -u allow:root -o printer-op-policy=default"} {
		if !strings.Contains(calls, want) {
			t.Errorf("missing %q in\n%s", want, calls)
		}
	}
	if strings.Contains(calls, "Own") || strings.Contains(calls, "-p Desk") || strings.Contains(calls, "-p Lost") {
		t.Errorf("this server's own printers stay:\n%s", calls)
	}
	if len(problems) != 2 || len(did) != 2 {
		t.Errorf("did %v, problems %v", did, problems)
	}
	if !currentMirror(env).Printers {
		t.Error("the choice goes along")
	}
	n := len(lpadminCalls(dr))
	from.Printers = from.Printers[:1]
	if did, problems := copyPrinters(context.Background(), env, from); len(did)+len(problems) != 0 || len(lpadminCalls(dr)) != n+0 {
		t.Errorf("nothing has changed: %v %v %v", did, problems, lpadminCalls(dr)[n:])
	}
	if _, _ = copyPrinters(context.Background(), env, nil); len(loadCopiedPrinters(env)) != 0 || currentMirror(env).Printers {
		t.Error("switched off: the printers are this server's own")
	}
}
