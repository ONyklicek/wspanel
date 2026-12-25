package ops

import (
	"bytes"
	"context"
	"encoding/binary"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"testing"

	"wspanel/agent/internal/executor"
	"wspanel/agent/internal/protocol"
)

// cupsEnv: an agent whose CUPS has an office printer and a label printer.
func cupsEnv(t *testing.T) (*Env, *executor.DryRun) {
	t.Helper()
	env, dr := testEnv(t)
	dir := t.TempDir()
	oldConf, oldPAM, oldPasswd := cupsdConfPath, cupsPAMPath, cupsPasswd
	cupsdConfPath, cupsPAMPath, cupsPasswd = filepath.Join(dir, "cupsd.conf"), filepath.Join(dir, "pam-cups"), filepath.Join(dir, "print.passwd")
	t.Cleanup(func() { cupsdConfPath, cupsPAMPath, cupsPasswd = oldConf, oldPAM, oldPasswd })
	dr.Responder = func(c executor.Call) (executor.Result, error) {
		switch c.Name {
		case "lpstat":
			switch strings.Join(c.Args, " ") {
			case "-v":
				return executor.Result{Stdout: "device for Office: ipp://192.168.1.20/ipp/print\ndevice for Labels: socket://192.168.1.30:9100\n"}, nil
			case "-p":
				return executor.Result{Stdout: "printer Labels disabled since Fri Dec 19 10:00:00 2026 -\n\tPaper out\nprinter Office now printing Office-7.  enabled since Fri Dec 19 10:00:00 2026\n"}, nil
			case "-a":
				return executor.Result{Stdout: "Labels not accepting requests since Fri Dec 19 10:00:00 2026 -\n\tPaper out\nOffice accepting requests since Fri Dec 19 10:00:00 2026\n"}, nil
			case "-d":
				return executor.Result{Stdout: "system default destination: Office\n"}, nil
			}
		case "lpoptions":
			if c.Args[1] == "Office" {
				return executor.Result{Stdout: `copies=1 device-uri=ipp://192.168.1.20/ipp/print printer-info='Office printer' printer-is-shared=true printer-location='2nd floor' printer-make-and-model='HP LaserJet M404'` + "\n"}, nil
			}
			return executor.Result{Stdout: "printer-info=Labels printer-is-shared=false printer-make-and-model='Zebra ZPL'\n"}, nil
		}
		return executor.Result{}, nil
	}
	return env, dr
}

func lpadminCalls(dr *executor.DryRun) []string {
	var out []string
	for _, c := range dr.Calls() {
		if c.Name == "lpadmin" {
			out = append(out, strings.Join(c.Args, " "))
		}
	}
	return out
}

func TestPrintersAreListedWithStateAndSites(t *testing.T) {
	env, _ := cupsEnv(t)
	out, err := call(t, env, cupsPrinters, map[string]any{})
	if err != nil {
		t.Fatal(err)
	}
	list := out.(map[string]any)["printers"].([]printerInfo)
	if len(list) != 2 || list[0].Name != "Labels" || list[1].Name != "Office" {
		t.Fatalf("%+v", list)
	}
	labels, office := list[0], list[1]
	if labels.State != "stopped" || labels.Reason != "Paper out" || labels.Accepting || labels.Default || labels.Shared {
		t.Fatalf("labels: %+v", labels)
	}
	if office.State != "printing" || !office.Accepting || !office.Default || !office.Shared || office.Info != "Office printer" || office.Location != "2nd floor" || office.MakeModel != "HP LaserJet M404" {
		t.Fatalf("office: %+v", office)
	}
}

func TestASitePrintsOnlyToThePrintersItWasGiven(t *testing.T) {
	env, dr := cupsEnv(t)
	if _, err := call(t, env, siteCreate, map[string]string{"domain": "shop.example.com", "framework": "laravel", "php_version": "8.4"}); err != nil {
		t.Fatal(err)
	}
	_, l, _ := loadSite(env, "shop.example.com")
	if _, err := call(t, env, sitePrinting, map[string]any{"domain": "shop.example.com", "printers": []string{"Ghost"}}); code(err) != protocol.CodeNotFound {
		t.Fatalf("an unknown printer: %v", err)
	}
	if _, err := call(t, env, sitePrinting, map[string]any{"domain": "shop.example.com", "printers": []string{"Labels"}, "default": "Office"}); code(err) != protocol.CodeInvalidParams {
		t.Fatalf("a default outside the list: %v", err)
	}
	out, err := call(t, env, sitePrinting, map[string]any{"domain": "shop.example.com", "printers": []string{"Labels"}})
	if err != nil {
		t.Fatal(err)
	}
	if out.(map[string]any)["default"] != "Labels" {
		t.Fatalf("%v", out)
	}
	// Not shared: root and the site's user only, under the policy that knows who sends.
	want := "-p Labels -u allow:root," + l.User + " -o printer-op-policy=default -o printer-is-shared=false"
	if calls := lpadminCalls(dr); !strings.Contains(strings.Join(calls, "\n"), want) {
		t.Fatalf("want %q in\n%s", want, strings.Join(calls, "\n"))
	}
	var envFile string
	for _, c := range dr.Calls() {
		if c.Name == "setpriv" && strings.Contains(c.String(), "tee") {
			envFile = c.Stdin
		}
	}
	if !strings.Contains(envFile, `PRINTER="Labels"`) || !strings.Contains(envFile, `CUPS_PRINTERS="Labels"`) {
		t.Fatalf(".env:\n%s", envFile)
	}
	// rawilk/laravel-printing signs in over IPP with the site's user and a
	// password CUPS checks against its own list.
	st, _, _ := loadSite(env, "shop.example.com")
	pw := st.Printing.Password
	for _, want := range []string{`PRINTING_DRIVER="cups"`, `CUPS_SERVER_IP="127.0.0.1"`, `CUPS_SERVER_PORT="631"`, `CUPS_SERVER_USERNAME="` + l.User + `"`,
		`CUPS_SERVER_PASSWORD="` + pw + `"`, `PRINTER_ID="ipp://localhost:631/printers/Labels"`} {
		if len(pw) < 32 || !strings.Contains(envFile, want) {
			t.Fatalf("want %s in .env:\n%s", want, envFile)
		}
	}
	passwd, _ := os.ReadFile(cupsPasswd)
	user, hash, _ := strings.Cut(strings.TrimSpace(string(passwd)), ":")
	if user != l.User || !sha512CryptMatches(pw, hash) || strings.Contains(string(passwd), pw) {
		t.Fatalf("passwords: %q", passwd)
	}
	// Another change keeps the password the application already has.
	if _, err := call(t, env, sitePrinting, map[string]any{"domain": "shop.example.com", "printers": []string{"Labels", "Office"}, "default": "Office"}); err != nil {
		t.Fatal(err)
	}
	if st, _, _ := loadSite(env, "shop.example.com"); st.Printing.Password != pw {
		t.Fatal("the password changed")
	}

	// Taken away: its user leaves the list.
	if _, err := call(t, env, sitePrinting, map[string]any{"domain": "shop.example.com", "printers": []string{}}); err != nil {
		t.Fatal(err)
	}
	calls := lpadminCalls(dr)
	for _, n := range []string{"Labels", "Office"} {
		if !slices.ContainsFunc(calls[len(calls)-2:], func(c string) bool { return strings.HasPrefix(c, "-p "+n+" -u allow:root -o") }) {
			t.Fatalf("%s kept the site: %s", n, strings.Join(calls[len(calls)-2:], "\n"))
		}
	}
	if st, _, _ := loadSite(env, "shop.example.com"); st.Printing != nil {
		t.Fatal("printing kept")
	}
	if passwd, _ := os.ReadFile(cupsPasswd); len(passwd) != 0 {
		t.Fatalf("password kept: %q", passwd)
	}
}

// A takeover brings the site with its printing password, not this node's list
// of who may print.
func TestATakeoverLetsTheSitesPrint(t *testing.T) {
	env, dr := cupsEnv(t)
	if _, err := call(t, env, siteCreate, map[string]string{"domain": "shop.example.com", "framework": "laravel", "php_version": "8.4"}); err != nil {
		t.Fatal(err)
	}
	st, l, _ := loadSite(env, "shop.example.com")
	st.Printing = &printingConfig{Printers: []string{"Labels", "Ghost"}, Default: "Labels", Password: "from-the-primary"}
	if err := saveSiteState(env, st); err != nil {
		t.Fatal(err)
	}
	rep := &RestoreReport{}
	renewSitePrinting(context.Background(), env, rep)

	passwd, _ := os.ReadFile(cupsPasswd)
	user, hash, _ := strings.Cut(strings.TrimSpace(string(passwd)), ":")
	if user != l.User || !sha512CryptMatches("from-the-primary", hash) {
		t.Errorf("passwords: %q", passwd)
	}
	if calls := strings.Join(lpadminCalls(dr), "\n"); !strings.Contains(calls, "-p Labels -u allow:root,"+l.User+" ") {
		t.Errorf("access:\n%s", calls)
	}
	if len(rep.Problems) != 1 || !strings.Contains(rep.Problems[0], "Ghost") {
		t.Errorf("a printer this server does not have is reported: %v", rep.Problems)
	}
}

func TestASharedPrinterIsOpenOnlyWhileTheServerShares(t *testing.T) {
	env, dr := cupsEnv(t)
	// The server does not share: even a printer marked shared keeps its list.
	if _, err := call(t, env, cupsPrinterUpdate, map[string]any{"name": "Office", "info": "Office printer", "location": "2nd floor", "shared": true}); err != nil {
		t.Fatal(err)
	}
	calls := lpadminCalls(dr)
	if last := calls[len(calls)-1]; last != "-p Office -u allow:root -o printer-op-policy=default -o printer-is-shared=true" {
		t.Fatalf("%s", last)
	}

	for _, bad := range [][]string{{"0.0.0.0/0"}, {"8.8.8.0/24"}, {"nonsense"}} {
		if _, err := call(t, env, cupsSharing, map[string]any{"enabled": true, "subnets": bad}); code(err) != protocol.CodeInvalidParams {
			t.Fatalf("%v accepted: %v", bad, err)
		}
	}
	if _, err := call(t, env, cupsSharing, map[string]any{"enabled": true, "subnets": []string{}}); code(err) != protocol.CodeInvalidParams {
		t.Fatal("sharing to no network accepted")
	}
	if _, err := call(t, env, cupsSharing, map[string]any{"enabled": true, "subnets": []string{"192.168.1.7/24"}}); err != nil {
		t.Fatal(err)
	}
	if !ranLike(dr, "ufw allow proto tcp from 192.168.1.0/24 to any port 631 comment wspanel cups") {
		t.Fatal("the office network not let in")
	}
	calls = lpadminCalls(dr)
	joined := strings.Join(calls, "\n")
	if !strings.Contains(joined, "-p Office -u allow:all -o printer-op-policy="+cupsPolicyLAN) || !strings.Contains(joined, "-p Labels -u allow:root -o printer-op-policy=default") {
		t.Fatalf("%s", joined)
	}
}

func TestCupsdConfKeepsAdministrationOnThisHost(t *testing.T) {
	local := cupsdConf(cupsState{})
	for _, want := range []string{"Listen localhost:631", "Listen /run/cups/cups.sock", "WebInterface No", "\nIdleExitTimeout 0\n", "Browsing Off", "Require valid-user", "<Policy wspanel-lan>"} {
		if !strings.Contains(local, want) {
			t.Errorf("local: missing %q", want)
		}
	}
	if strings.Contains(local, "Port 631") {
		t.Error("local: listens on the network")
	}
	shared := cupsdConf(cupsState{Shared: true, Subnets: []string{"192.168.1.0/24"}})
	if !strings.Contains(shared, "Port 631") || !strings.Contains(shared, "<Location />\n  Order allow,deny\n  Allow localhost\n  Allow 192.168.1.0/24\n</Location>") {
		t.Fatalf("shared:\n%s", shared)
	}
	// On the default policy every limit on a job asks who is there: an
	// unauthenticated limit would take the owner from requesting-user-name,
	// which any site can write.
	def := local[strings.Index(local, "<Policy default>"):strings.Index(local, "<Policy "+cupsPolicyLAN+">")]
	for _, limit := range strings.Split(def, "<Limit ")[1:] {
		if !strings.HasPrefix(limit, "All>") && !strings.Contains(limit, "AuthType Default") {
			t.Errorf("default policy: <Limit %s without AuthType", strings.SplitN(limit, ">", 2)[0])
		}
	}
	for _, op := range []string{"Cancel-Job", "Hold-Job", "CUPS-Get-Document", "Get-Jobs"} {
		if !strings.Contains(def, op) {
			t.Errorf("default policy: %s not limited", op)
		}
	}
	// Nobody on the network fetches a job's documents.
	lan := local[strings.Index(local, "<Policy "+cupsPolicyLAN+">"):]
	if !strings.Contains(lan, "<Limit CUPS-Get-Document>\n    AuthType Default\n    Require user @SYSTEM") {
		t.Errorf("LAN policy:\n%s", lan)
	}
	admin := shared[strings.Index(shared, "<Location /admin>"):]
	admin = admin[:strings.Index(admin, "</Location>")]
	if strings.Contains(admin, "192.168") {
		t.Fatal("administration open to the network")
	}
}

// Servers set up before CUPS was kept running get it with the update.
func TestAnOlderCupsConfigurationIsRenewed(t *testing.T) {
	env, dr := cupsEnv(t)
	ctx := context.Background()
	restarts := func() (n int) {
		for _, c := range dr.Calls() {
			if c.Name == "systemctl" && slices.Contains(c.Args, "restart") {
				n++
			}
		}
		return n
	}
	write := func(s string) {
		if err := os.WriteFile(cupsdConfPath, []byte(s), 0o640); err != nil {
			t.Fatal(err)
		}
	}
	conf := cupsdConf(cupsState{})
	write(strings.Replace(conf, "IdleExitTimeout 0\n", "", 1))
	if changed, err := renderCupsdConf(ctx, env); err != nil || !changed || restarts() != 1 {
		t.Fatalf("changed %v, %v, %d restarts", changed, err, restarts())
	}
	if b, _ := os.ReadFile(cupsdConfPath); string(b) != conf {
		t.Fatalf("not renewed:\n%s", b)
	}
	if changed, _ := renderCupsdConf(ctx, env); changed || restarts() != 1 {
		t.Fatal("restarted without a change")
	}
	write("Listen localhost:631\n")
	if changed, _ := renderCupsdConf(ctx, env); changed || restarts() != 1 {
		t.Fatal("somebody else's configuration was replaced")
	}
}

func TestCupsTakesNoSystemPassword(t *testing.T) {
	env, _ := cupsEnv(t)
	if err := applyCupsServer(context.Background(), env, cupsState{}); err != nil {
		t.Fatal(err)
	}
	pam, _ := os.ReadFile(cupsPAMPath)
	if !strings.Contains(string(pam), "auth     required pam_pwdfile.so pwdfile="+cupsPasswd+"\n") || strings.Contains(string(pam), "common-auth") || strings.Contains(string(pam), "pam_unix") {
		t.Fatalf("pam:\n%s", pam)
	}
	if fi, err := os.Stat(cupsPasswd); err != nil || fi.Mode().Perm() != 0o600 {
		t.Fatalf("passwords: %v %v", fi, err)
	}
}

func TestAddingAPrinterChecksItsAddressAndModel(t *testing.T) {
	env, dr := cupsEnv(t)
	for _, p := range []map[string]any{
		{"name": "bad name", "uri": "ipp://10.0.0.5/ipp/print"},
		{"name": "New", "uri": "file:///etc/shadow"},
		{"name": "New", "uri": "ipp://10.0.0.5/ipp/print; rm"},
		{"name": "New", "uri": "ipp://10.0.0.5/ipp/print", "model": "../../x"},
		{"name": "Office", "uri": "ipp://10.0.0.5/ipp/print"},
	} {
		if _, err := call(t, env, cupsPrinterAdd, p); err == nil {
			t.Fatalf("accepted %v", p)
		}
	}
	if err := validPrinterURI("ipps://Virtual%20Office._ipps._tcp.local/"); err != nil {
		t.Fatalf("a DNS-SD address: %v", err)
	}
	if _, err := call(t, env, cupsPrinterAdd, map[string]any{"name": "Hall", "uri": "ipp://10.0.0.5/ipp/print", "info": "Hall", "default": true}); err != nil {
		t.Fatal(err)
	}
	joined := strings.Join(lpadminCalls(dr), "\n")
	for _, want := range []string{"-p Hall -E -v ipp://10.0.0.5/ipp/print -m everywhere -u allow:root -o printer-is-shared=false", "-d Hall"} {
		if !strings.Contains(joined, want) {
			t.Fatalf("want %q in\n%s", want, joined)
		}
	}
}

func TestParseCupsDevicesAndOptions(t *testing.T) {
	devs := parseLpinfoDevices("Device: uri = socket\n        class = network\n        info = AppSocket/HP JetDirect\nDevice: uri = dnssd://HP%20LaserJet._ipp._tcp.local/?uuid=1\n        class = network\n        info = HP LaserJet M404\n        make-and-model = HP LaserJet M404\n        device-id = MFG:HP;MDL:M404;\n        location = \n")
	if len(devs) != 1 || devs[0].MakeModel != "HP LaserJet M404" || devs[0].Class != "network" {
		t.Fatalf("%+v", devs)
	}
	opts := parseLpoptions(`printer-info='It\'s "here"' printer-location=Hall\ 2 printer-is-shared=true`)
	if opts["printer-location"] != "Hall 2" || opts["printer-is-shared"] != "true" {
		t.Fatalf("%v", opts)
	}
}

func TestAJobIsActedOnOnlyByItsID(t *testing.T) {
	env, dr := cupsEnv(t)
	if _, err := call(t, env, cupsJobAction, map[string]any{"id": "Office-7; rm", "action": "cancel"}); code(err) != protocol.CodeInvalidParams {
		t.Fatal("a bad id accepted")
	}
	if _, err := call(t, env, cupsJobAction, map[string]any{"id": "Office-7", "action": "hold"}); err != nil {
		t.Fatal(err)
	}
	if !ranLike(dr, "lp -i Office-7 -H hold") {
		t.Fatal("not held")
	}
}

func TestTheModuleStaysWhileASitePrints(t *testing.T) {
	env, _ := cupsEnv(t)
	if _, err := call(t, env, siteCreate, map[string]string{"domain": "shop.example.com", "framework": "laravel", "php_version": "8.4"}); err != nil {
		t.Fatal(err)
	}
	if _, err := call(t, env, sitePrinting, map[string]any{"domain": "shop.example.com", "printers": []string{"Office"}}); err != nil {
		t.Fatal(err)
	}
	if _, err := call(t, env, cupsUninstall, map[string]any{}); code(err) != protocol.CodeConflict {
		t.Fatalf("removed while used: %v", err)
	}
}

// ippJobResponse: a Get-Jobs answer as CUPS sends it.
func ippJobResponse(jobs ...map[string]any) []byte {
	var b bytes.Buffer
	b.Write([]byte{0x02, 0x00, 0x00, 0x00, 0, 0, 0, 1})
	b.WriteByte(ippTagOperation)
	ippAttr(&b, ippCharset, "attributes-charset", []byte("utf-8"))
	for _, j := range jobs {
		b.WriteByte(ippTagJob)
		for k, v := range j {
			switch v := v.(type) {
			case int:
				n := make([]byte, 4)
				binary.BigEndian.PutUint32(n, uint32(v))
				tag := byte(ippInteger)
				if k == "job-state" {
					tag = ippEnum
				}
				ippAttr(&b, tag, k, n)
			case string:
				tag := byte(ippName)
				if k == "job-printer-uri" {
					tag = ippURI
				}
				ippAttr(&b, tag, k, []byte(v))
			}
		}
	}
	b.WriteByte(ippTagEnd)
	return b.Bytes()
}

func TestJobsComeFromCupsWithTheirRealState(t *testing.T) {
	env, _ := cupsEnv(t)
	if _, err := call(t, env, siteCreate, map[string]string{"domain": "shop.example.com", "framework": "laravel", "php_version": "8.4"}); err != nil {
		t.Fatal(err)
	}
	_, l, _ := loadSite(env, "shop.example.com")
	body := ippJobResponse(
		map[string]any{"job-id": 3, "job-printer-uri": "ipp://localhost/printers/Office", "job-originating-user-name": l.User, "job-name": "Faktura 2026-001", "job-k-octets": 12, "time-at-creation": 1797660000, "job-state": 7},
		map[string]any{"job-id": 4, "job-printer-uri": "ipp://localhost/printers/my-label-printer", "job-originating-user-name": "root", "job-k-octets": 1, "time-at-creation": 1797660100, "job-state": 9},
	)
	raw, err := parseGetJobs(body)
	if err != nil {
		t.Fatal(err)
	}
	var asked string
	cupsGetJobs = func(_ context.Context, which string) ([]map[string][]any, error) { asked = which; return raw, nil }
	t.Cleanup(func() { cupsGetJobs = nil })
	out, err := call(t, env, cupsJobs, map[string]any{"which": "completed"})
	if err != nil {
		t.Fatal(err)
	}
	jobs := out.(map[string]any)["jobs"].([]cupsJob)
	if asked != "completed" || len(jobs) != 2 {
		t.Fatalf("%s %+v", asked, jobs)
	}
	// Newest first; a cancelled job is not a printed one.
	if jobs[0].ID != "my-label-printer-4" || jobs[0].State != "completed" || jobs[1].ID != "Office-3" || jobs[1].State != "canceled" {
		t.Fatalf("%+v", jobs)
	}
	if jobs[1].Site != "shop.example.com" || jobs[1].Title != "Faktura 2026-001" || jobs[1].Size != 12*1024 {
		t.Fatalf("%+v", jobs[1])
	}
	if _, err := call(t, env, cupsJobs, map[string]any{"which": "all"}); code(err) != protocol.CodeInvalidParams {
		t.Fatal("which=all accepted")
	}
}
