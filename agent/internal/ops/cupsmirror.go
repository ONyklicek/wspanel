package ops

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"time"

	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/protocol"
)

// Printers in the mirror (Server → Zrcadlo → Nastavení, off unless chosen):
// the primary puts its network printers into the state it hands out, and the
// standby sets up the same ones, so that the sites print after a takeover. A
// printer on USB stays with the server it is plugged into.

var (
	cupsPrintersConf = "/etc/cups/printers.conf"
	cupsPPDDir       = "/etc/cups/ppd"
)

type printerCopy struct {
	Name     string            `json:"name"`
	URI      string            `json:"uri"` // with the password of an SMB one, which lpstat leaves out
	Info     string            `json:"info,omitempty"`
	Location string            `json:"location,omitempty"`
	Shared   bool              `json:"shared,omitempty"`
	Default  bool              `json:"default,omitempty"`
	OnError  string            `json:"on_error,omitempty"`
	Options  map[string]string `json:"options,omitempty"`
	Driver   bool              `json:"driver,omitempty"` // has a PPD (printerCopies.PPD)
}

type printerCopies struct {
	Printers []printerCopy `json:"printers"`
	Packages []string      `json:"packages,omitempty"` // of drivers
	ppd      map[string][]byte
}

func printerCopiesPath(env *Env) string { return filepath.Join(env.Cfg.StateDir, "cups-printers.json") }
func printerPPDDir(env *Env) string     { return filepath.Join(env.Cfg.StateDir, "cups-ppd") }

// copiedPrinters: what each printer the mirror takes care of was set up from
// (this node's own file). On the primary they are its own printers: once it
// is the standby, those removed on the other server go here too.
func copiedPrintersPath(env *Env) string { return mirrorFile(env, "printers.json") }

func loadCopiedPrinters(env *Env) map[string]string {
	m := map[string]string{}
	if b, err := os.ReadFile(copiedPrintersPath(env)); err == nil {
		_ = json.Unmarshal(b, &m)
	}
	return m
}

func saveCopiedPrinters(env *Env, m map[string]string) error {
	b, _ := json.Marshal(m)
	if old, err := os.ReadFile(copiedPrintersPath(env)); err == nil && string(old) == string(b) {
		return nil
	}
	return env.FS.WriteFile(copiedPrintersPath(env), b, 0o600, fsx.Root)
}

// networkPrinter: one the other server reaches too.
func networkPrinter(uri string) bool {
	scheme, _, _ := strings.Cut(uri, ":")
	return validPrinterURI(uri) == nil && strings.ToLower(scheme) != "usb"
}

// parsePrintersConf reads CUPS's own list of printers.
func parsePrintersConf(conf string) []printerCopy {
	out := []printerCopy{}
	var p *printerCopy
	for _, l := range strings.Split(conf, "\n") {
		key, value, _ := strings.Cut(strings.TrimSpace(l), " ")
		value = strings.ReplaceAll(strings.TrimSpace(value), `\#`, "#")
		switch key {
		case "<Printer", "<DefaultPrinter":
			p = &printerCopy{Name: strings.TrimSuffix(value, ">"), Default: key == "<DefaultPrinter", Options: map[string]string{}}
			continue
		case "</Printer>", "</DefaultPrinter>":
			if p != nil {
				out = append(out, *p)
			}
			p = nil
		}
		if p == nil {
			continue
		}
		switch key {
		case "DeviceURI":
			p.URI = value
		case "Info":
			p.Info = value
		case "Location":
			p.Location = value
		case "Shared":
			p.Shared = strings.EqualFold(value, "yes")
		case "ErrorPolicy":
			p.OnError = value
		case "Option":
			if k, v, ok := strings.Cut(value, " "); ok && printerNameRe.MatchString(k) {
				p.Options[k] = v
			}
		}
	}
	return out
}

// exportPrinters puts the printers into the state directory for the snapshot,
// or takes them out of it when they are not to be copied.
func exportPrinters(ctx context.Context, env *Env) error {
	if !currentMirror(env).Printers {
		_ = os.RemoveAll(printerPPDDir(env))
		if err := os.Remove(printerCopiesPath(env)); err != nil && !errors.Is(err, os.ErrNotExist) {
			return err
		}
		return nil
	}
	all := printerCopies{Printers: []printerCopy{}}
	var conf []byte
	if cupsInstalled(env) {
		all.Packages = installedPrinterDrivers(ctx, env)
		var err error
		if conf, err = os.ReadFile(cupsPrintersConf); err != nil && !errors.Is(err, os.ErrNotExist) {
			return err
		}
	}
	if err := env.FS.MkdirAll(printerPPDDir(env), 0o700, fsx.Root); err != nil {
		return err
	}
	names := map[string]string{}
	for _, p := range parsePrintersConf(string(conf)) {
		if validPrinterName(p.Name) != nil || !networkPrinter(p.URI) {
			continue
		}
		ppd, err := os.ReadFile(filepath.Join(cupsPPDDir, p.Name+".ppd"))
		if err == nil {
			p.Driver = true
			to := filepath.Join(printerPPDDir(env), p.Name+".ppd")
			if old, err := os.ReadFile(to); err != nil || string(old) != string(ppd) {
				if err := env.FS.WriteFile(to, ppd, 0o600, fsx.Root); err != nil {
					return err
				}
			}
		} else if !errors.Is(err, os.ErrNotExist) {
			return err
		}
		names[p.Name] = ""
		all.Printers = append(all.Printers, p)
	}
	left, _ := os.ReadDir(printerPPDDir(env))
	for _, f := range left {
		if _, ok := names[strings.TrimSuffix(f.Name(), ".ppd")]; !ok {
			_ = os.Remove(filepath.Join(printerPPDDir(env), f.Name()))
		}
	}
	b, _ := json.MarshalIndent(all, "", "  ")
	if err := env.FS.WriteFile(printerCopiesPath(env), b, 0o600, fsx.Root); err != nil {
		return err
	}
	return saveCopiedPrinters(env, names)
}

// copiesFrom: the primary's printers out of the files of its snapshot; nil =
// it does not hand them out.
func copiesFrom(env *Env, files map[string][]byte) *printerCopies {
	var c printerCopies
	if json.Unmarshal(files[printerCopiesPath(env)], &c) != nil {
		return nil
	}
	c.ppd = map[string][]byte{}
	for p, b := range files {
		if filepath.Dir(p) == printerPPDDir(env) {
			c.ppd[strings.TrimSuffix(filepath.Base(p), ".ppd")] = b
		}
	}
	return &c
}

// copyPrinters sets up the primary's printers on this standby; only what has
// changed since the last time. What did not work is returned in words, and
// does not keep this server from taking over.
func copyPrinters(ctx context.Context, env *Env, from *printerCopies) (did, problems []string) {
	if st := currentMirror(env); st.Role == roleStandby && st.Printers != (from != nil) {
		// The choice goes along: after a takeover this server hands them out.
		_, _ = updateMirror(env, func(st *mirrorState) error { st.Printers = from != nil; return nil })
	}
	have := loadCopiedPrinters(env)
	if from == nil {
		if len(have) > 0 {
			_ = saveCopiedPrinters(env, map[string]string{}) // from now on this server's own
		}
		return nil, nil
	}
	if len(from.Printers) == 0 && len(have) == 0 {
		return nil, nil
	}
	fail := func(what string, err error) { problems = append(problems, what+": "+err.Error()) }
	err := withMutate(env, func() error {
		if !cupsInstalled(env) {
			if _, err := cupsInstall(ctx, env, json.RawMessage("{}")); err != nil {
				return err
			}
			did = append(did, "CUPS")
		}
		installed := installedPrinterDrivers(ctx, env)
		for _, pkg := range from.Packages {
			if slices.Contains(installed, pkg) || !slices.Contains(printerDriverPackages, pkg) {
				continue
			}
			if _, err := aptRun(ctx, env, "--no-install-recommends", "install", pkg); err != nil {
				fail(pkg, err)
			} else {
				did = append(did, pkg)
			}
		}
		out, err := cupsRun(ctx, env, 20*time.Second, "lpstat", "-v")
		if err != nil && !strings.Contains(err.Error(), "No destinations added") {
			return err
		}
		here := parseLpstatDevices(out)
		wanted := map[string]bool{}
		for _, p := range from.Printers {
			if validPrinterName(p.Name) != nil || !networkPrinter(p.URI) {
				continue
			}
			wanted[p.Name] = true
			uri, exists := here[p.Name]
			if exists && !networkPrinter(uri) {
				fail("printer "+p.Name, protocol.Conflict("this server has another one of that name"))
				continue
			}
			sum := p.sum(from.ppd[p.Name])
			if exists && have[p.Name] == sum {
				continue
			}
			if err := setUpPrinter(ctx, env, p, from.ppd[p.Name]); err != nil {
				fail("printer "+p.Name, err)
				continue
			}
			have[p.Name] = sum
			did = append(did, "printer "+p.Name)
		}
		for _, name := range sortedKeys(have) {
			if wanted[name] {
				continue
			}
			if uri, exists := here[name]; exists && networkPrinter(uri) {
				if _, err := cupsRun(ctx, env, 30*time.Second, "lpadmin", "-x", name); err != nil {
					fail("printer "+name, err)
					continue
				}
			}
			delete(have, name)
		}
		return saveCopiedPrinters(env, have)
	})
	if err != nil {
		fail("printers", err)
	}
	return did, problems
}

func (p printerCopy) sum(ppd []byte) string {
	b, _ := json.Marshal(p)
	s := sha256.Sum256(append(b, ppd...))
	return hex.EncodeToString(s[:])
}

func setUpPrinter(ctx context.Context, env *Env, p printerCopy, ppd []byte) error {
	args := []string{"-p", p.Name, "-E", "-v", p.URI, "-D", p.Info, "-L", p.Location}
	if p.Driver {
		if len(ppd) == 0 {
			return protocol.Conflict("its driver did not come from the primary")
		}
		// lpadmin reads the driver from a file, as the primary has it: the
		// printer itself is not asked and may be off.
		f, err := os.CreateTemp(mirrorDir(env), ".ppd-*")
		if err != nil {
			return err
		}
		defer os.Remove(f.Name())
		_, err = f.Write(ppd)
		if cerr := f.Close(); err == nil {
			err = cerr
		}
		if err != nil {
			return err
		}
		args = append(args, "-P", f.Name())
	} else {
		args = append(args, "-m", "raw")
	}
	if p.OnError != "" && printerNameRe.MatchString(p.OnError) {
		args = append(args, "-o", "printer-error-policy="+p.OnError)
	}
	for _, k := range sortedKeys(p.Options) {
		args = append(args, "-o", k+"-default="+p.Options[k])
	}
	if _, err := cupsRun(ctx, env, time.Minute, "lpadmin", args...); err != nil {
		return err
	}
	if p.Default {
		if _, err := cupsRun(ctx, env, 30*time.Second, "lpadmin", "-d", p.Name); err != nil {
			return err
		}
	}
	return applyPrinterAccess(ctx, env, p.Name, p.Shared, "")
}
