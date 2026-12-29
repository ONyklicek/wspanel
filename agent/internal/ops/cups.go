package ops

import (
	"context"
	"encoding/json"
	"fmt"
	"net/netip"
	"os"
	"path/filepath"
	"regexp"
	"slices"
	"strconv"
	"strings"
	"time"

	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/protocol"
	"wspanel/agent/internal/validate"
)

// Printing (CUPS, Server → Moduly → Tisk): one CUPS server on this host.
// The panel adds the printers, and gives each site the printers it may use:
// the site's PHP (or Node, Python) prints with lp as its own system user,
// and CUPS lets a job in only from the users a printer allows. Over the
// local socket CUPS knows who is asking (peer credentials), so a site
// cannot print as another one. An application that speaks IPP itself
// (rawilk/laravel-printing) comes over localhost:631 instead, and signs in
// with the site's user and a password only CUPS knows (its .env holds it):
// CUPS checks it against its own list (PAM, pam_pwdfile), never against the
// system's passwords, and the printer's list of users holds the same way.
// A printer may also be shared to the office
// network: then the server listens on 631 for the networks the panel names,
// the firewall lets only those in, and anybody there (and every site) may
// print to it, as in any office print server.

var (
	cupsdConfPath = "/etc/cups/cupsd.conf"
	cupsTestPage  = "/usr/share/cups/data/testprint"
	cupsDaemon    = "/usr/sbin/cupsd"
	cupsPAMPath   = "/etc/pam.d/cups"
	cupsPasswd    = "/etc/cups/wspanel-print.passwd"
)

const (
	cupsPolicyLAN  = "wspanel-lan"
	cupsFWComment  = "wspanel cups"
	cupsPort       = 631
	cupsEnvHeading = "Printing (WSPanel)"
	cupsdConfHead  = "# Managed by WSPanel (Server → Tisk): changes here are overwritten."
)

// cupsState: what the panel set for the whole server (state dir: in the
// server backup).
type cupsState struct {
	Shared  bool     `json:"shared"`
	Subnets []string `json:"subnets,omitempty"`
}

// printingConfig: the printers a site may use, and the one its .env names.
type printingConfig struct {
	Printers []string `json:"printers"`
	Default  string   `json:"default,omitempty"`
	// Password: the site's CUPS password over IPP (state dir is root's).
	Password string `json:"password,omitempty"`
}

var (
	printerNameRe = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9_.-]{0,62}$`)
	printerModel  = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9_.:/+@,()=-]{0,254}$`)
	printerURIRe  = regexp.MustCompile(`^([A-Za-z]+)://[A-Za-z0-9._~%!$&()*+,;=:@\[\]-]+(/\S*)?$`)
	cupsJobIDRe   = regexp.MustCompile(`^([A-Za-z0-9][A-Za-z0-9_.-]{0,62})-([0-9]{1,9})$`)
	printerScheme = []string{"ipp", "ipps", "http", "https", "socket", "lpd", "dnssd", "usb", "smb"}
	// Driver packages from Debian the panel offers (Server → Tisk → Ovladače).
	printerDriverPackages = []string{
		"printer-driver-gutenprint", "printer-driver-hpcups", "printer-driver-brlaser", "printer-driver-escpr",
		"printer-driver-foo2zjs", "printer-driver-splix", "printer-driver-ptouch", "printer-driver-cups-pdf",
		"printer-driver-pxljr", "printer-driver-c2esp", "printer-driver-postscript-hp",
	}
)

func cupsInstalled(env *Env) bool { return env.Cfg.DryRun || fsx.Exists(cupsDaemon) }

func cupsStatePath(env *Env) string { return filepath.Join(env.Cfg.StateDir, "cups.json") }

func loadCupsState(env *Env) cupsState {
	var st cupsState
	if b, err := os.ReadFile(cupsStatePath(env)); err == nil {
		_ = json.Unmarshal(b, &st)
	}
	return st
}

func saveCupsState(env *Env, st cupsState) error {
	if err := env.FS.MkdirAll(env.Cfg.StateDir, 0o700, fsx.Root); err != nil {
		return err
	}
	b, _ := json.MarshalIndent(st, "", "  ")
	return env.FS.WriteFile(cupsStatePath(env), b, 0o600, fsx.Root)
}

func requireCups(env *Env) error {
	if !cupsInstalled(env) {
		return protocol.Conflict("printing (CUPS) is not installed (Server → Moduly)")
	}
	return nil
}

// cupsRun runs a CUPS tool with a bound of its own (lpadmin with a driverless
// printer asks the printer, lpinfo listens to the network).
func cupsRun(ctx context.Context, env *Env, timeout time.Duration, name string, args ...string) (string, error) {
	ctx, cancel := context.WithTimeout(ctx, timeout)
	defer cancel()
	res, err := env.Exec.Run(ctx, name, args...)
	return res.Stdout, err
}

func validPrinterName(name string) error {
	if !printerNameRe.MatchString(name) {
		return protocol.Invalid("name: letters, digits, '.', '_' and '-' (up to 63), starting with a letter or digit")
	}
	return nil
}

func validPrinterURI(raw string) error {
	if raw == "" || len(raw) > 512 || strings.ContainsAny(raw, " \t\r\n\"'`\\<>") {
		return protocol.Invalid("uri: an address such as ipp://192.168.1.20/ipp/print")
	}
	// Not url.Parse: a DNS-SD address has the service's name, escaped, as its
	// host (ipps://Office%20Printer._ipps._tcp.local/), which Go refuses.
	m := printerURIRe.FindStringSubmatch(raw)
	if m == nil || !slices.Contains(printerScheme, strings.ToLower(m[1])) {
		return protocol.Invalid("uri: ipp://, ipps://, socket://, lpd://, dnssd://, usb:// or smb:// with a host")
	}
	return nil
}

func validPrinterModel(m string) error {
	if m == "everywhere" || m == "raw" {
		return nil
	}
	if !printerModel.MatchString(m) || strings.Contains(m, "..") {
		return protocol.Invalid("model: everywhere, raw, or a driver from the list")
	}
	return nil
}

// ---------------------------------------------------------------- module

func cupsInstall(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	if err := decode(raw, &struct{}{}); err != nil {
		return nil, err
	}
	if _, err := runModuleScript(ctx, env, "cups-setup", "install"); err != nil {
		return nil, err
	}
	if err := applyCupsServer(ctx, env, loadCupsState(env)); err != nil {
		return nil, err
	}
	return map[string]any{"installed": true}, nil
}

func cupsUninstall(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	if err := decode(raw, &struct{}{}); err != nil {
		return nil, err
	}
	if using := printingSites(env, ""); len(using) > 0 {
		return nil, protocol.Conflict("printers are used by " + strings.Join(using, ", ") + ": take them away there first")
	}
	if err := syncCupsFirewall(ctx, env, nil); err != nil {
		return nil, err
	}
	if _, err := runModuleScript(ctx, env, "cups-setup", "--remove"); err != nil {
		return nil, err
	}
	_ = os.Remove(cupsStatePath(env))
	return map[string]any{"installed": false}, nil
}

// printingSites: the domains of the sites that may print (to that printer).
func printingSites(env *Env, printer string) []string {
	var out []string
	for _, st := range allSiteStates(env.Cfg) {
		if st.Printing != nil && len(st.Printing.Printers) > 0 && (printer == "" || slices.Contains(st.Printing.Printers, printer)) {
			out = append(out, st.Domain)
		}
	}
	slices.Sort(out)
	return out
}

// cupsStatus (cups.status): installed, running, how many printers and sites.
func cupsStatus(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	if err := decode(raw, &struct{}{}); err != nil {
		return nil, err
	}
	if !cupsInstalled(env) {
		return map[string]any{"installed": false}, nil
	}
	_, err := env.Exec.Run(ctx, "systemctl", "is-active", "--quiet", "cups.service")
	running := err == nil
	version := ""
	if res, err := env.Exec.Run(ctx, "dpkg-query", "-W", "-f=${Version}", "cups-daemon"); err == nil {
		version = strings.TrimSpace(res.Stdout)
	}
	printers := 0
	if running {
		if out, err := cupsRun(ctx, env, 15*time.Second, "lpstat", "-v"); err == nil {
			printers = len(parseLpstatDevices(out))
		}
	}
	st := loadCupsState(env)
	return map[string]any{"installed": true, "running": running, "version": version, "printers": printers,
		"sites": len(printingSites(env, "")), "shared": st.Shared, "subnets": nonNil(st.Subnets)}, nil
}

// ---------------------------------------------------------------- server

// cupsdConf: the whole of cupsd.conf. The default policy wants the sender
// known for a new job (on the local socket CUPS reads it from the socket),
// so a printer's list of allowed users holds; a printer shared to the
// network has the LAN policy, which asks nobody, as an office printer does.
// Administration stays on this host (lpadmin as root).
func cupsdConf(st cupsState) string {
	var b strings.Builder
	b.WriteString(cupsdConfHead + "\n")
	// Always running: Debian starts cupsd on demand (-l), and without the web
	// interface it ends after a minute without work. Only the local socket
	// wakes it again, not port 631, which the sites print through.
	b.WriteString("IdleExitTimeout 0\n")
	b.WriteString("LogLevel warn\nPageLogFormat\nMaxLogSize 1m\nErrorPolicy retry-job\nMaxJobs 500\nPreserveJobHistory 7d\nPreserveJobFiles 1d\n")
	b.WriteString("WebInterface No\nDefaultShared No\nDefaultAuthType Basic\n")
	b.WriteString("Listen /run/cups/cups.sock\n")
	if st.Shared && len(st.Subnets) > 0 {
		b.WriteString("Port 631\nServerAlias *\nBrowsing On\nBrowseLocalProtocols dnssd\n")
	} else {
		b.WriteString("Listen localhost:631\nBrowsing Off\nBrowseLocalProtocols none\n")
	}
	b.WriteString("\n<Location />\n  Order allow,deny\n  Allow localhost\n")
	if st.Shared {
		for _, s := range st.Subnets {
			b.WriteString("  Allow " + s + "\n")
		}
	}
	b.WriteString("</Location>\n<Location /admin>\n  Order allow,deny\n  Allow localhost\n</Location>\n")
	b.WriteString("<Location /admin/conf>\n  AuthType Default\n  Require user @SYSTEM\n  Order allow,deny\n  Allow localhost\n</Location>\n")
	b.WriteString("<Location /admin/log>\n  AuthType Default\n  Require user @SYSTEM\n  Order allow,deny\n  Allow localhost\n</Location>\n")
	// Who acts on a job is the login, never the requesting-user-name a
	// client writes itself: on the default policy every job operation, and
	// reading jobs (whose titles are private to their owner), asks CUPS who
	// is there (peer credentials on the socket, the site's printing password
	// over 631). The LAN policy asks nobody, as an office printer does, so
	// there the documents of a job stay CUPS's own: no one fetches them.
	const jobOps = "Send-Document Send-URI Hold-Job Release-Job Restart-Job Purge-Jobs Set-Job-Attributes Create-Job-Subscription Renew-Subscription Cancel-Subscription Get-Notifications Reprocess-Job Cancel-Current-Job Suspend-Current-Job Resume-Job Cancel-My-Jobs Close-Job CUPS-Move-Job"
	const system = "    AuthType Default\n    Require user @SYSTEM\n    Order deny,allow\n  </Limit>\n"
	policy := func(name string, authenticated bool) {
		auth := ""
		if authenticated {
			auth = "    AuthType Default\n"
		}
		create := auth
		if authenticated {
			create += "    Require valid-user\n"
		}
		b.WriteString("\n<Policy " + name + ">\n")
		b.WriteString("  JobPrivateAccess default\n  JobPrivateValues default\n  SubscriptionPrivateAccess default\n  SubscriptionPrivateValues default\n")
		b.WriteString("  <Limit Create-Job Print-Job Print-URI Validate-Job>\n" + create + "    Order deny,allow\n  </Limit>\n")
		b.WriteString("  <Limit " + jobOps + ">\n" + auth + "    Require user @OWNER @SYSTEM\n    Order deny,allow\n  </Limit>\n")
		b.WriteString("  <Limit Cancel-Job CUPS-Authenticate-Job>\n" + auth + "    Require user @OWNER @SYSTEM\n    Order deny,allow\n  </Limit>\n")
		if authenticated {
			b.WriteString("  <Limit CUPS-Get-Document>\n    AuthType Default\n    Require user @OWNER @SYSTEM\n    Order deny,allow\n  </Limit>\n")
			b.WriteString("  <Limit Get-Jobs Get-Job-Attributes>\n    AuthType Default\n    Require valid-user\n    Order deny,allow\n  </Limit>\n")
		} else {
			b.WriteString("  <Limit CUPS-Get-Document>\n" + system)
		}
		b.WriteString("  <Limit CUPS-Add-Modify-Printer CUPS-Delete-Printer CUPS-Add-Modify-Class CUPS-Delete-Class CUPS-Set-Default CUPS-Get-Devices>\n" + system)
		b.WriteString("  <Limit Pause-Printer Resume-Printer Enable-Printer Disable-Printer Pause-Printer-After-Current-Job Hold-New-Jobs Release-Held-New-Jobs Deactivate-Printer Activate-Printer Restart-Printer Shutdown-Printer Startup-Printer Promote-Job Schedule-Job-After Cancel-Jobs CUPS-Accept-Jobs CUPS-Reject-Jobs>\n" + system)
		b.WriteString("  <Limit All>\n    Order deny,allow\n  </Limit>\n</Policy>\n")
	}
	policy("default", true)
	policy(cupsPolicyLAN, false)
	return b.String()
}

// writeCupsdConf restarts CUPS when its configuration changed.
func writeCupsdConf(ctx context.Context, env *Env, st cupsState) (bool, error) {
	conf := cupsdConf(st)
	if old, _ := os.ReadFile(cupsdConfPath); string(old) == conf {
		return false, nil
	}
	if err := env.FS.WriteFile(cupsdConfPath, []byte(conf), 0o640, fsx.Root); err != nil {
		return false, err
	}
	if _, err := env.Exec.Run(ctx, "systemctl", "restart", "cups.service"); err != nil {
		return true, err
	}
	waitForCups(ctx, env)
	return true, nil
}

// RenderCupsOnStart: a print server set up by an older version gets this
// version's cupsd.conf. One the panel did not write is left alone.
func RenderCupsOnStart(ctx context.Context, env *Env, logf func(string, ...any)) {
	if env.Cfg.DryRun {
		return
	}
	_ = withMutate(env, func() error {
		changed, err := renderCupsdConf(ctx, env)
		if err != nil {
			logf("the configuration of CUPS: %v", err)
		} else if changed {
			logf("CUPS has a new configuration and was restarted")
		}
		return nil
	})
}

func renderCupsdConf(ctx context.Context, env *Env) (bool, error) {
	old, err := os.ReadFile(cupsdConfPath)
	if err != nil || !strings.HasPrefix(string(old), cupsdConfHead) {
		return false, nil
	}
	return writeCupsdConf(ctx, env, loadCupsState(env))
}

// applyCupsServer writes cupsd.conf, restarts CUPS when it changed and lets
// the shared networks through the firewall.
func applyCupsServer(ctx context.Context, env *Env, st cupsState) error {
	if err := writeCupsPasswords(env, ""); err != nil {
		return err
	}
	if err := env.FS.WriteFile(cupsPAMPath, []byte(cupsPAM()), 0o644, fsx.Root); err != nil {
		return err
	}
	if _, err := writeCupsdConf(ctx, env, st); err != nil {
		return err
	}
	var subnets []string
	if st.Shared {
		subnets = st.Subnets
	}
	return syncCupsFirewall(ctx, env, subnets)
}

// cupsPAM: who CUPS lets in by password (Basic, over IPP on 631): the sites
// in its own list, with the password the panel gave them, and no one else.
// Root and lp go by the local socket, which needs no password.
func cupsPAM() string {
	return "# Managed by WSPanel (Server → Tisk): changes here are overwritten.\n" +
		"# Sites sign in to CUPS with their printing password; no system password works here.\n" +
		"auth     required pam_pwdfile.so pwdfile=" + cupsPasswd + "\n" +
		"account  required pam_permit.so\n" +
		"session  required pam_permit.so\n"
}

// writeCupsPasswords: every printing site's user and password hash
// (SHA512-CRYPT), except the site that is leaving.
func writeCupsPasswords(env *Env, except string) error {
	var b strings.Builder
	for _, st := range allSiteStates(env.Cfg) {
		if st.Domain == except || st.Printing == nil || st.Printing.Password == "" || len(st.Printing.Printers) == 0 {
			continue
		}
		b.WriteString(validate.SiteUser(st.Domain) + ":" + sha512CryptHash(st.Printing.Password) + "\n")
	}
	return env.FS.WriteFile(cupsPasswd, []byte(b.String()), 0o600, fsx.Root)
}

// waitForCups: a restarted cupsd takes a moment to answer.
func waitForCups(ctx context.Context, env *Env) {
	if env.Cfg.DryRun {
		return
	}
	for range 20 {
		if _, err := cupsRun(ctx, env, 5*time.Second, "lpstat", "-r"); err == nil {
			return
		}
		time.Sleep(500 * time.Millisecond)
	}
}

// syncCupsFirewall: port 631 open for exactly these networks, through the
// rules carrying the module's comment.
func syncCupsFirewall(ctx context.Context, env *Env, subnets []string) error {
	res, err := env.Exec.Run(ctx, "ufw", "status")
	if err != nil {
		return nil // no firewall: nothing to keep in step
	}
	_, rules := parseUFWStatus(res.Stdout)
	have := map[string]bool{}
	for _, r := range rules {
		if r.Comment != cupsFWComment || r.Port != cupsPort {
			continue
		}
		from := strings.TrimSpace(strings.TrimSuffix(r.From, "(v6)"))
		if slices.Contains(subnets, from) {
			have[from] = true
			continue
		}
		if _, err := env.Exec.Run(ctx, "ufw", "delete", "allow", "proto", "tcp", "from", from, "to", "any", "port", strconv.Itoa(cupsPort)); err != nil {
			return err
		}
	}
	for _, s := range subnets {
		if have[s] {
			continue
		}
		if _, err := env.Exec.Run(ctx, "ufw", "allow", "proto", "tcp", "from", s, "to", "any", "port", strconv.Itoa(cupsPort), "comment", cupsFWComment); err != nil {
			return err
		}
	}
	return nil
}

// cupsSharing (cups.sharing): sharing to the office network on or off, and
// for which networks. Only private networks: a print server is never open
// to the internet.
func cupsSharing(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Enabled bool     `json:"enabled"`
		Subnets []string `json:"subnets"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if err := requireCups(env); err != nil {
		return nil, err
	}
	if len(p.Subnets) > 16 {
		return nil, protocol.Invalid("subnets: at most 16")
	}
	var subnets []string
	for _, s := range p.Subnets {
		pfx, err := netip.ParsePrefix(strings.TrimSpace(s))
		if err != nil {
			addr, aerr := netip.ParseAddr(strings.TrimSpace(s))
			if aerr != nil {
				return nil, protocol.Invalid(fmt.Sprintf("subnets: %q is not a network (192.168.1.0/24)", s))
			}
			pfx = netip.PrefixFrom(addr, addr.BitLen())
		}
		pfx = pfx.Masked()
		a := pfx.Addr()
		if !(a.IsPrivate() || a.IsLinkLocalUnicast()) || pfx.Bits() < 8 {
			return nil, protocol.Invalid(fmt.Sprintf("subnets: %s is not a private network (10/8, 172.16/12, 192.168/16, fc00::/7)", pfx))
		}
		if !slices.Contains(subnets, pfx.String()) {
			subnets = append(subnets, pfx.String())
		}
	}
	if p.Enabled && len(subnets) == 0 {
		return nil, protocol.Invalid("subnets: name the office network to share to")
	}
	st := cupsState{Shared: p.Enabled, Subnets: subnets}
	if err := saveCupsState(env, st); err != nil {
		return nil, err
	}
	if err := applyCupsServer(ctx, env, st); err != nil {
		return nil, err
	}
	// Who may print to a shared printer follows the switch.
	printers, err := listPrinters(ctx, env)
	if err != nil {
		return nil, err
	}
	for _, pr := range printers {
		if err := applyPrinterAccess(ctx, env, pr.Name, pr.Shared, ""); err != nil {
			return nil, err
		}
	}
	return map[string]any{"shared": st.Shared, "subnets": nonNil(st.Subnets)}, nil
}

// ---------------------------------------------------------------- printers

type printerInfo struct {
	Name      string   `json:"name"`
	URI       string   `json:"uri"`
	Info      string   `json:"info"`
	Location  string   `json:"location"`
	MakeModel string   `json:"make_model"`
	State     string   `json:"state"` // idle | printing | stopped
	Reason    string   `json:"reason,omitempty"`
	Accepting bool     `json:"accepting"`
	Default   bool     `json:"default"`
	Shared    bool     `json:"shared"`
	Sites     []string `json:"sites"`
}

// parseLpstatDevices: "device for NAME: URI" lines.
func parseLpstatDevices(out string) map[string]string {
	m := map[string]string{}
	for _, line := range strings.Split(out, "\n") {
		rest, ok := strings.CutPrefix(strings.TrimSpace(line), "device for ")
		if !ok {
			continue
		}
		if name, uri, ok := strings.Cut(rest, ": "); ok && printerNameRe.MatchString(name) {
			m[name] = strings.TrimSpace(uri)
		}
	}
	return m
}

type lpstatPrinter struct {
	state  string
	reason string
}

// parseLpstatPrinters: "printer NAME is idle.  enabled since …",
// "printer NAME now printing NAME-3.  enabled since …",
// "printer NAME disabled since … -" with the reason on the indented lines.
func parseLpstatPrinters(out string) map[string]lpstatPrinter {
	m := map[string]lpstatPrinter{}
	last := ""
	for _, line := range strings.Split(out, "\n") {
		if rest, ok := strings.CutPrefix(line, "printer "); ok {
			name, tail, _ := strings.Cut(rest, " ")
			p := lpstatPrinter{state: "idle"}
			switch {
			case strings.HasPrefix(tail, "disabled"):
				p.state = "stopped"
			case strings.HasPrefix(tail, "now printing"):
				p.state = "printing"
			}
			m[name], last = p, name
			continue
		}
		if t := strings.TrimSpace(line); last != "" && t != "" && (line[0] == '\t' || line[0] == ' ') {
			p := m[last]
			p.reason = strings.TrimSpace(strings.TrimSpace(p.reason + " " + t))
			m[last] = p
		}
	}
	return m
}

// parseLpstatAccepting: "NAME accepting requests since …" / "NAME not accepting …".
func parseLpstatAccepting(out string) map[string]bool {
	m := map[string]bool{}
	for _, line := range strings.Split(out, "\n") {
		name, rest, ok := strings.Cut(line, " ")
		if !ok || !printerNameRe.MatchString(name) {
			continue
		}
		if strings.HasPrefix(rest, "accepting requests") {
			m[name] = true
		} else if strings.HasPrefix(rest, "not accepting requests") {
			m[name] = false
		}
	}
	return m
}

func parseLpstatDefault(out string) string {
	for _, line := range strings.Split(out, "\n") {
		if name, ok := strings.CutPrefix(strings.TrimSpace(line), "system default destination: "); ok {
			return strings.TrimSpace(name)
		}
	}
	return ""
}

// parseLpoptions: lpoptions' key=value pairs, values quoted as for a shell.
func parseLpoptions(out string) map[string]string {
	m := map[string]string{}
	s := strings.TrimSpace(out)
	for len(s) > 0 {
		s = strings.TrimLeft(s, " ")
		eq := strings.IndexByte(s, '=')
		sp := strings.IndexByte(s, ' ')
		if eq < 0 || (sp >= 0 && sp < eq) {
			if sp < 0 {
				break
			}
			s = s[sp+1:] // a bare flag
			continue
		}
		key := s[:eq]
		s = s[eq+1:]
		var val strings.Builder
		var quote byte
		i := 0
		for ; i < len(s); i++ {
			c := s[i]
			switch {
			case quote != 0 && c == quote:
				quote = 0
			case quote == 0 && (c == '\'' || c == '"'):
				quote = c
			case c == '\\' && i+1 < len(s) && quote != '\'':
				i++
				val.WriteByte(s[i])
			case quote == 0 && c == ' ':
				goto done
			default:
				val.WriteByte(c)
			}
		}
	done:
		m[key] = val.String()
		if i >= len(s) {
			break
		}
		s = s[i+1:]
	}
	return m
}

func listPrinters(ctx context.Context, env *Env) ([]printerInfo, error) {
	devs, err := cupsRun(ctx, env, 20*time.Second, "lpstat", "-v")
	if err != nil {
		if strings.Contains(err.Error(), "No destinations added") {
			return []printerInfo{}, nil
		}
		return nil, err
	}
	pOut, _ := cupsRun(ctx, env, 20*time.Second, "lpstat", "-p")
	aOut, _ := cupsRun(ctx, env, 20*time.Second, "lpstat", "-a")
	dOut, _ := cupsRun(ctx, env, 20*time.Second, "lpstat", "-d")
	states, accepting, def := parseLpstatPrinters(pOut), parseLpstatAccepting(aOut), parseLpstatDefault(dOut)
	uris := parseLpstatDevices(devs)
	names := sortedKeys(uris)
	out := make([]printerInfo, 0, len(names))
	for _, name := range names {
		opts := map[string]string{}
		if o, err := cupsRun(ctx, env, 15*time.Second, "lpoptions", "-p", name); err == nil {
			opts = parseLpoptions(o)
		}
		st := states[name]
		if st.state == "" {
			st.state = "idle"
		}
		reason := st.reason
		if r := strings.ToLower(strings.TrimSuffix(reason, ".")); r == "idle" || r == "printing" || r == "ready to print" {
			reason = "" // what CUPS says of a working printer, not a reason
		}
		out = append(out, printerInfo{
			Name: name, URI: uris[name], Info: opts["printer-info"], Location: opts["printer-location"],
			MakeModel: opts["printer-make-and-model"], State: st.state, Reason: reason,
			Accepting: accepting[name], Default: def == name, Shared: opts["printer-is-shared"] == "true",
			Sites: nonNil(printingSites(env, name)),
		})
	}
	return out, nil
}

// cupsPrinters (cups.printers): every printer with its state and its sites.
func cupsPrinters(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	if err := decode(raw, &struct{}{}); err != nil {
		return nil, err
	}
	if err := requireCups(env); err != nil {
		return nil, err
	}
	printers, err := listPrinters(ctx, env)
	if err != nil {
		return nil, err
	}
	st := loadCupsState(env)
	return map[string]any{"printers": printers, "shared": st.Shared, "subnets": nonNil(st.Subnets)}, nil
}

func printerExists(ctx context.Context, env *Env, name string) (bool, error) {
	out, err := cupsRun(ctx, env, 20*time.Second, "lpstat", "-v")
	if err != nil {
		if strings.Contains(err.Error(), "No destinations added") {
			return false, nil
		}
		return false, err
	}
	_, ok := parseLpstatDevices(out)[name]
	return ok, nil
}

// applyPrinterAccess: who may print to it. Shared to the network (while the
// server shares): anybody, under the LAN policy. Otherwise root (the panel's
// test page) and the users of the sites given it, under the default policy,
// which knows who sends. except: a site on its way out.
func applyPrinterAccess(ctx context.Context, env *Env, name string, shared bool, except string) error {
	effective := shared && loadCupsState(env).Shared
	allow, policy := "allow:all", cupsPolicyLAN
	if !effective {
		users := []string{"root"}
		for _, st := range allSiteStates(env.Cfg) {
			if st.Printing == nil || !slices.Contains(st.Printing.Printers, name) {
				continue
			}
			if l, err := layout(env.Cfg, st); err == nil && l.User != "" && l.User != except && !slices.Contains(users, l.User) {
				users = append(users, l.User)
			}
		}
		allow, policy = "allow:"+strings.Join(users, ","), "default"
	}
	_, err := cupsRun(ctx, env, 30*time.Second, "lpadmin", "-p", name, "-u", allow,
		"-o", "printer-op-policy="+policy, "-o", "printer-is-shared="+strconv.FormatBool(shared))
	return err
}

// cupsPrinterAdd (cups.printer_add, in the background): a printer. With the
// driverless model (IPP Everywhere) lpadmin asks the printer what it can do,
// which takes a while and fails when the printer does not answer.
func cupsPrinterAdd(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Name     string `json:"name"`
		URI      string `json:"uri"`
		Model    string `json:"model"`
		Info     string `json:"info"`
		Location string `json:"location"`
		Default  bool   `json:"default"`
		Shared   bool   `json:"shared"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if err := validPrinterName(p.Name); err != nil {
		return nil, err
	}
	if err := validPrinterURI(p.URI); err != nil {
		return nil, err
	}
	if p.Model == "" {
		p.Model = "everywhere"
	}
	if err := validPrinterModel(p.Model); err != nil {
		return nil, err
	}
	if err := validPrinterText(p.Info, p.Location); err != nil {
		return nil, err
	}
	if err := requireCups(env); err != nil {
		return nil, err
	}
	if ok, err := printerExists(ctx, env, p.Name); err != nil {
		return nil, err
	} else if ok {
		return nil, protocol.Conflict("a printer named " + p.Name + " already exists")
	}
	args := []string{"-p", p.Name, "-E", "-v", p.URI, "-m", p.Model, "-u", "allow:root", "-o", "printer-is-shared=false", "-o", "printer-error-policy=retry-job"}
	if p.Info != "" {
		args = append(args, "-D", p.Info)
	}
	if p.Location != "" {
		args = append(args, "-L", p.Location)
	}
	if _, err := cupsRun(ctx, env, 2*time.Minute, "lpadmin", args...); err != nil {
		// A driverless printer that does not answer leaves a queue without
		// a driver behind: it goes again.
		if ok, _ := printerExists(ctx, env, p.Name); ok {
			_, _ = cupsRun(ctx, env, 30*time.Second, "lpadmin", "-x", p.Name)
		}
		return nil, fmt.Errorf("adding the printer: %w", err)
	}
	if p.Default {
		if _, err := cupsRun(ctx, env, 30*time.Second, "lpadmin", "-d", p.Name); err != nil {
			return nil, err
		}
	}
	if err := applyPrinterAccess(ctx, env, p.Name, p.Shared, ""); err != nil {
		return nil, err
	}
	return map[string]any{"name": p.Name, "added": true}, nil
}

func validPrinterText(values ...string) error {
	for _, v := range values {
		if len(v) > 127 || strings.ContainsAny(v, "\r\n\t\x00") {
			return protocol.Invalid("description and location: one line, up to 127 characters")
		}
	}
	return nil
}

// cupsPrinterUpdate (cups.printer_update): its description, location,
// sharing and whether it is the server's default.
func cupsPrinterUpdate(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Name     string `json:"name"`
		Info     string `json:"info"`
		Location string `json:"location"`
		Shared   bool   `json:"shared"`
		Default  bool   `json:"default"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if err := validPrinterName(p.Name); err != nil {
		return nil, err
	}
	if err := validPrinterText(p.Info, p.Location); err != nil {
		return nil, err
	}
	if err := requireCups(env); err != nil {
		return nil, err
	}
	if ok, err := printerExists(ctx, env, p.Name); err != nil {
		return nil, err
	} else if !ok {
		return nil, protocol.NotFound("no printer " + p.Name)
	}
	if _, err := cupsRun(ctx, env, 30*time.Second, "lpadmin", "-p", p.Name, "-D", p.Info, "-L", p.Location); err != nil {
		return nil, err
	}
	if p.Default {
		if _, err := cupsRun(ctx, env, 30*time.Second, "lpadmin", "-d", p.Name); err != nil {
			return nil, err
		}
	}
	if err := applyPrinterAccess(ctx, env, p.Name, p.Shared, ""); err != nil {
		return nil, err
	}
	return map[string]any{"name": p.Name}, nil
}

// cupsPrinterState (cups.printer_state): pause/resume printing, accept/reject new jobs.
func cupsPrinterState(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Name   string `json:"name"`
		Action string `json:"action"`
		Reason string `json:"reason"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if err := validPrinterName(p.Name); err != nil {
		return nil, err
	}
	if err := validPrinterText(p.Reason); err != nil {
		return nil, err
	}
	if err := requireCups(env); err != nil {
		return nil, err
	}
	tool := map[string]string{"pause": "cupsdisable", "resume": "cupsenable", "accept": "cupsaccept", "reject": "cupsreject"}[p.Action]
	if tool == "" {
		return nil, protocol.Invalid("action: pause, resume, accept or reject")
	}
	args := []string{}
	if p.Reason != "" && (p.Action == "pause" || p.Action == "reject") {
		args = append(args, "-r", p.Reason)
	}
	if _, err := cupsRun(ctx, env, 30*time.Second, tool, append(args, p.Name)...); err != nil {
		return nil, err
	}
	return map[string]any{"name": p.Name, "action": p.Action}, nil
}

// cupsPrinterRemove (cups.printer_remove): the printer and its jobs; the
// sites that had it lose it (and their .env its name).
func cupsPrinterRemove(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Name string `json:"name"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if err := validPrinterName(p.Name); err != nil {
		return nil, err
	}
	if err := requireCups(env); err != nil {
		return nil, err
	}
	if _, err := cupsRun(ctx, env, 30*time.Second, "lpadmin", "-x", p.Name); err != nil {
		return nil, err
	}
	var sites []string
	for _, domain := range printingSites(env, p.Name) {
		release, err := claimSite(domain)
		if err != nil {
			return nil, err
		}
		st, l, err := loadSite(env, domain)
		if err == nil {
			cfg := *st.Printing
			cfg.Printers = slices.DeleteFunc(slices.Clone(cfg.Printers), func(s string) bool { return s == p.Name })
			if cfg.Default == p.Name {
				cfg.Default = ""
			}
			err = setSitePrinting(ctx, env, &st, l, cfg)
		}
		release()
		if err != nil {
			return nil, err
		}
		sites = append(sites, domain)
	}
	return map[string]any{"name": p.Name, "removed": true, "sites": nonNil(sites)}, nil
}

var lpRequestRe = regexp.MustCompile(`request id is (\S+)`)

// cupsPrinterTest (cups.printer_test): CUPS's test page, sent as root.
func cupsPrinterTest(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Name string `json:"name"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if err := validPrinterName(p.Name); err != nil {
		return nil, err
	}
	if err := requireCups(env); err != nil {
		return nil, err
	}
	out, err := cupsRun(ctx, env, 60*time.Second, "lp", "-d", p.Name, "-t", "WSPanel test page", cupsTestPage)
	if err != nil {
		return nil, err
	}
	job := ""
	if m := lpRequestRe.FindStringSubmatch(out); m != nil {
		job = m[1]
	}
	return map[string]any{"name": p.Name, "job": job}, nil
}

// ---------------------------------------------------------------- discovery and drivers

type cupsDevice struct {
	URI       string `json:"uri"`
	Class     string `json:"class"`
	Info      string `json:"info"`
	MakeModel string `json:"make_model"`
	Location  string `json:"location"`
	DeviceID  string `json:"device_id,omitempty"`
}

// parseLpinfoDevices: lpinfo -l -v's blocks ("Device: uri = …" and its
// fields), only those with an address (not the bare backends).
func parseLpinfoDevices(out string) []cupsDevice {
	var list []cupsDevice
	var cur *cupsDevice
	flush := func() {
		if cur != nil && strings.Contains(cur.URI, "://") && !slices.ContainsFunc(list, func(d cupsDevice) bool { return d.URI == cur.URI }) {
			list = append(list, *cur)
		}
		cur = nil
	}
	for _, line := range strings.Split(out, "\n") {
		t := strings.TrimSpace(line)
		if uri, ok := strings.CutPrefix(t, "Device: uri = "); ok {
			flush()
			cur = &cupsDevice{URI: strings.TrimSpace(uri)}
			continue
		}
		if cur == nil {
			continue
		}
		key, val, ok := strings.Cut(t, " = ")
		if !ok {
			continue
		}
		switch key {
		case "class":
			cur.Class = val
		case "info":
			cur.Info = val
		case "make-and-model":
			cur.MakeModel = val
		case "location":
			cur.Location = val
		case "device-id":
			cur.DeviceID = val
		}
	}
	flush()
	return list
}

// cupsDiscover (cups.discover, in the background): printers on the network
// (DNS-SD, SNMP) and on USB, as CUPS's backends find them.
func cupsDiscover(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	if err := decode(raw, &struct{}{}); err != nil {
		return nil, err
	}
	if err := requireCups(env); err != nil {
		return nil, err
	}
	out, err := cupsRun(ctx, env, 90*time.Second, "lpinfo", "--timeout", "20", "-l", "-v")
	if err != nil {
		return nil, err
	}
	devices := parseLpinfoDevices(out)
	if devices == nil {
		devices = []cupsDevice{}
	}
	return map[string]any{"devices": devices, "at": time.Now().Unix()}, nil
}

// cupsDrivers (cups.drivers): drivers whose name or model has the words.
func cupsDrivers(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Query string `json:"query"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if err := requireCups(env); err != nil {
		return nil, err
	}
	if len(p.Query) > 80 {
		return nil, protocol.Invalid("query: up to 80 characters")
	}
	out, err := cupsRun(ctx, env, 60*time.Second, "lpinfo", "-m")
	if err != nil {
		return nil, err
	}
	words := strings.Fields(strings.ToLower(p.Query))
	drivers := []map[string]string{}
	for _, line := range strings.Split(out, "\n") {
		name, model, ok := strings.Cut(strings.TrimSpace(line), " ")
		if !ok || !printerModel.MatchString(name) {
			continue
		}
		hay := strings.ToLower(name + " " + model)
		if slices.ContainsFunc(words, func(w string) bool { return !strings.Contains(hay, w) }) {
			continue
		}
		drivers = append(drivers, map[string]string{"name": name, "model": strings.TrimSpace(model)})
		if len(drivers) == 100 {
			break
		}
	}
	return map[string]any{"drivers": drivers, "packages": printerDriverPackages, "installed": installedPrinterDrivers(ctx, env)}, nil
}

func installedPrinterDrivers(ctx context.Context, env *Env) []string {
	installed := []string{}
	if res, err := env.Exec.Run(ctx, "dpkg-query", append([]string{"-W", "-f=${Package} ${Status}\\n"}, printerDriverPackages...)...); err == nil || res.Stdout != "" {
		for _, line := range strings.Split(res.Stdout, "\n") {
			if f := strings.Fields(line); len(f) > 0 && strings.HasSuffix(line, "ok installed") {
				installed = append(installed, f[0])
			}
		}
	}
	return installed
}

// cupsDriverInstall (cups.driver_install, in the background): a driver package from Debian.
func cupsDriverInstall(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Package string `json:"package"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if !slices.Contains(printerDriverPackages, p.Package) {
		return nil, protocol.Invalid("package: one of " + strings.Join(printerDriverPackages, ", "))
	}
	if err := requireCups(env); err != nil {
		return nil, err
	}
	if _, err := aptRun(ctx, env, "--no-install-recommends", "install", p.Package); err != nil {
		return nil, err
	}
	return map[string]any{"package": p.Package, "installed": true}, nil
}

// ---------------------------------------------------------------- jobs

type cupsJob struct {
	ID        string `json:"id"`
	Printer   string `json:"printer"`
	User      string `json:"user"`
	Site      string `json:"site,omitempty"`
	Title     string `json:"title,omitempty"`
	Size      int64  `json:"size"`
	Submitted int64  `json:"submitted,omitempty"`
	When      string `json:"when"`
	State     string `json:"state"` // pending | held | printing | stopped | completed | canceled | failed
}

// cupsJobs (cups.jobs): the queue (active) or the recent history (completed),
// with the site each job came from.
func cupsJobs(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Which string `json:"which"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	which := map[string]string{"": "not-completed", "active": "not-completed", "completed": "completed"}[p.Which]
	if which == "" {
		return nil, protocol.Invalid("which: active or completed")
	}
	if err := requireCups(env); err != nil {
		return nil, err
	}
	getJobs := cupsGetJobs
	if getJobs == nil {
		if env.Cfg.DryRun {
			return map[string]any{"jobs": []cupsJob{}}, nil
		}
		getJobs = ippGetJobs
	}
	found, err := getJobs(ctx, which)
	if err != nil {
		return nil, err
	}
	jobs := ippJobs(found)
	sites := map[string]string{}
	for _, st := range allSiteStates(env.Cfg) {
		if l, err := layout(env.Cfg, st); err == nil && l.User != "" {
			sites[l.User] = st.Domain
		}
	}
	for i := range jobs {
		jobs[i].Site = sites[jobs[i].User]
	}
	// Newest first, the history capped.
	slices.SortStableFunc(jobs, func(a, b cupsJob) int { return int(b.Submitted - a.Submitted) })
	if len(jobs) > 300 {
		jobs = jobs[:300]
	}
	return map[string]any{"jobs": jobs}, nil
}

// cupsJob (cups.job): cancel, hold, release or print again a job; or cancel
// every job of a printer.
func cupsJobAction(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		ID      string `json:"id"`
		Printer string `json:"printer"`
		Action  string `json:"action"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if err := requireCups(env); err != nil {
		return nil, err
	}
	if p.Action == "cancel_all" {
		if err := validPrinterName(p.Printer); err != nil {
			return nil, err
		}
		if _, err := cupsRun(ctx, env, 30*time.Second, "cancel", "-a", p.Printer); err != nil {
			return nil, err
		}
		return map[string]any{"printer": p.Printer, "action": p.Action}, nil
	}
	if !cupsJobIDRe.MatchString(p.ID) {
		return nil, protocol.Invalid("id: a job such as Office-12")
	}
	var err error
	switch p.Action {
	case "cancel":
		_, err = cupsRun(ctx, env, 30*time.Second, "cancel", p.ID)
	case "hold":
		_, err = cupsRun(ctx, env, 30*time.Second, "lp", "-i", p.ID, "-H", "hold")
	case "release":
		_, err = cupsRun(ctx, env, 30*time.Second, "lp", "-i", p.ID, "-H", "resume")
	case "restart":
		_, err = cupsRun(ctx, env, 30*time.Second, "lp", "-i", p.ID, "-H", "restart")
	default:
		return nil, protocol.Invalid("action: cancel, hold, release, restart or cancel_all")
	}
	if err != nil {
		return nil, err
	}
	return map[string]any{"id": p.ID, "action": p.Action}, nil
}

// ---------------------------------------------------------------- sites

// sitePrinting (site.printing): the printers the site may use, and its
// default one; both go into its .env (PRINTER, which lp reads too, and
// CUPS_PRINTERS).
func sitePrinting(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Domain   string   `json:"domain"`
		Printers []string `json:"printers"`
		Default  string   `json:"default"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if err := requireCups(env); err != nil {
		return nil, err
	}
	if len(p.Printers) > 50 {
		return nil, protocol.Invalid("printers: at most 50")
	}
	printers := []string{}
	for _, name := range p.Printers {
		if err := validPrinterName(name); err != nil {
			return nil, err
		}
		if !slices.Contains(printers, name) {
			printers = append(printers, name)
		}
	}
	if p.Default != "" && !slices.Contains(printers, p.Default) {
		return nil, protocol.Invalid("default: one of the site's printers")
	}
	if len(printers) > 0 {
		out, err := cupsRun(ctx, env, 20*time.Second, "lpstat", "-v")
		if err != nil {
			return nil, err
		}
		have := parseLpstatDevices(out)
		for _, name := range printers {
			if _, ok := have[name]; !ok {
				return nil, protocol.NotFound("no printer " + name)
			}
		}
	}
	release, err := claimSite(p.Domain)
	if err != nil {
		return nil, err
	}
	defer release()
	st, l, err := loadSite(env, p.Domain)
	if err != nil {
		return nil, err
	}
	def := p.Default
	if def == "" && len(printers) > 0 {
		def = printers[0]
	}
	if err := setSitePrinting(ctx, env, &st, l, printingConfig{Printers: printers, Default: def}); err != nil {
		return nil, err
	}
	return map[string]any{"domain": p.Domain, "printers": printers, "default": def}, nil
}

// setSitePrinting saves the site's printers, then sets who may print to each
// printer it gained or lost and writes its .env.
func setSitePrinting(ctx context.Context, env *Env, st *siteState, l siteLayout, cfg printingConfig) error {
	var before []string
	if st.Printing != nil {
		before = st.Printing.Printers
	}
	if len(cfg.Printers) == 0 {
		st.Printing = nil
	} else {
		if cfg.Password == "" && st.Printing != nil {
			cfg.Password = st.Printing.Password
		}
		if cfg.Password == "" {
			cfg.Password = randomToken(32)
		}
		st.Printing = &cfg
	}
	if err := saveSiteState(env, *st); err != nil {
		return err
	}
	if err := writeCupsPasswords(env, ""); err != nil {
		return err
	}
	touched := slices.Clone(before)
	for _, n := range cfg.Printers {
		if !slices.Contains(touched, n) {
			touched = append(touched, n)
		}
	}
	if len(touched) > 0 {
		shared := printersShared(ctx, env)
		for _, n := range touched {
			if ok, _ := printerExists(ctx, env, n); !ok {
				continue // removed
			}
			if err := applyPrinterAccess(ctx, env, n, shared[n], ""); err != nil {
				return err
			}
		}
	}
	return writePrintingEnv(ctx, env, l, cfg)
}

// renewSitePrinting: after a takeover, the sites that came from the primary
// may print here: their passwords, the sharing the primary had, and who may
// print to this node's printers (its own or copied, cupsmirror.go; matched by
// name).
func renewSitePrinting(ctx context.Context, env *Env, rep *RestoreReport) {
	var wanted []string
	for _, st := range allSiteStates(env.Cfg) {
		if st.Printing != nil {
			wanted = append(wanted, st.Printing.Printers...)
		}
	}
	if !cupsInstalled(env) {
		if len(wanted) > 0 {
			rep.problem("sites print, and printing is not installed on this server (Server → Tisk)")
		}
		return
	}
	if err := applyCupsServer(ctx, env, loadCupsState(env)); err != nil {
		rep.problem("printing: %v", err)
	}
	shared := printersShared(ctx, env)
	for _, n := range sortedKeys(shared) {
		if err := applyPrinterAccess(ctx, env, n, shared[n], ""); err != nil {
			rep.problem("printer %s: %v", n, err)
		}
	}
	slices.Sort(wanted)
	for _, n := range slices.Compact(wanted) {
		if _, ok := shared[n]; !ok {
			rep.problem("printer %s of the sites is not on this server (Server → Tisk)", n)
		}
	}
}

// printersShared: which printers are marked shared (lpoptions).
func printersShared(ctx context.Context, env *Env) map[string]bool {
	m := map[string]bool{}
	out, err := cupsRun(ctx, env, 20*time.Second, "lpstat", "-v")
	if err != nil {
		return m
	}
	for name := range parseLpstatDevices(out) {
		if o, err := cupsRun(ctx, env, 15*time.Second, "lpoptions", "-p", name); err == nil {
			m[name] = parseLpoptions(o)["printer-is-shared"] == "true"
		}
	}
	return m
}

func writePrintingEnv(ctx context.Context, env *Env, l siteLayout, cfg printingConfig) error {
	path := envFilePath(l)
	if path == "" {
		return nil
	}
	old, err := readSiteFile(ctx, env, l, path)
	if err != nil {
		return err
	}
	var content string
	if len(cfg.Printers) == 0 {
		content = removeEnvKeys(old, printingEnvKeys)
	} else {
		content = mergeEnvSection(old, printingEnvKeys, printingEnv(l.User, cfg), cupsEnvHeading)
	}
	if content == old {
		return nil
	}
	if err := writeSiteFile(ctx, env, l, path, content); err != nil {
		return err
	}
	refreshAppConfig(ctx, env, l)
	return nil
}

// printingEnvKeys: lp reads PRINTER; rawilk/laravel-printing reads the
// CUPS_SERVER_* keys (its config/printing.php), and PRINTER_ID is the
// default printer as it names one (a URI).
var printingEnvKeys = []string{"PRINTER", "CUPS_PRINTERS", "PRINTER_ID", "PRINTING_DRIVER",
	"CUPS_SERVER_IP", "CUPS_SERVER_PORT", "CUPS_SERVER_SECURE", "CUPS_SERVER_USERNAME", "CUPS_SERVER_PASSWORD"}

func printingEnv(user string, cfg printingConfig) map[string]string {
	return map[string]string{
		"PRINTER":              cfg.Default,
		"CUPS_PRINTERS":        strings.Join(cfg.Printers, ","),
		"PRINTER_ID":           "ipp://localhost:" + strconv.Itoa(cupsPort) + "/printers/" + cfg.Default,
		"PRINTING_DRIVER":      "cups",
		"CUPS_SERVER_IP":       "127.0.0.1",
		"CUPS_SERVER_PORT":     strconv.Itoa(cupsPort),
		"CUPS_SERVER_SECURE":   "false",
		"CUPS_SERVER_USERNAME": user,
		"CUPS_SERVER_PASSWORD": cfg.Password,
	}
}

// removeSitePrinting: a deleted site's user leaves its printers' lists.
func removeSitePrinting(ctx context.Context, env *Env, domain string, l siteLayout) {
	printers := []string{}
	for _, st := range allSiteStates(env.Cfg) {
		if st.Domain == domain && st.Printing != nil {
			printers = st.Printing.Printers
		}
	}
	if len(printers) == 0 || !cupsInstalled(env) {
		return
	}
	_ = writeCupsPasswords(env, domain)
	shared := printersShared(ctx, env)
	for _, n := range printers {
		if _, ok := shared[n]; ok {
			_ = applyPrinterAccess(ctx, env, n, shared[n], l.User)
		}
	}
}
