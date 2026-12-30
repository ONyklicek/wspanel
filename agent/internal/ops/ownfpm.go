package ops

import (
	"context"
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"
	"time"

	"wspanel/agent/internal/config"
	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/protocol"
)

// A site's own PHP-FPM (a systemd unit): the site's pool, rendered from the
// same template under the same user, in a PHP-FPM master of its own, the way
// hosting panels isolate an account. It runs:
//
//   - for good when the site is isolated: its own OPcache and processes,
//     memory, CPU and process limits of its own (systemd), nothing shared
//     with the version's other sites;
//   - while the site debugs with Xdebug, whose mode is taken when PHP starts
//     and so cannot be one pool's: the instance's ini turns it on.
//
// The web tier sends the site's requests to the instance while it runs; the
// site's pool in the version's PHP-FPM stays (ondemand: no process without a
// request), so going back is only a switch of the web tier.

type isolationConfig struct {
	MemoryMB   int `json:"memory_mb,omitempty"`   // MemoryMax; 0 = none
	CPUPercent int `json:"cpu_percent,omitempty"` // CPUQuota (100 = one core); 0 = none
}

func ownUnit(user string) string { return "wspanel-php-" + user + ".service" }

func ownSocket(cfg config.Config, version, user string) string {
	return filepath.Join(cfg.FPMSocketDir, "php"+version+"-"+user+"-own.sock")
}

// ownStatusSocket: where the instance answers about its processes; before
// PHP 8.0 that is the socket of the site's requests.
func ownStatusSocket(env *Env, l siteLayout) string {
	if l.PHPBefore8() {
		return ownSocket(env.Cfg, l.PHPVersion, l.User)
	}
	return filepath.Join(env.Cfg.FPMStatusDir, l.User+"-own.sock")
}

func ownDir(env *Env, user string) string { return filepath.Join(env.Cfg.XdebugDir, user) }

// ownPool renders the site's pool for its instance: its own sockets.
func ownPool(env *Env, l siteLayout) ([]byte, string, error) {
	pl := l
	pl.Socket = ownSocket(env.Cfg, l.PHPVersion, l.User)
	pl.StatusSocket = ownStatusSocket(env, l)
	pool, err := render("fpm-pool.conf.tmpl", pl)
	return pool, pl.Socket, err
}

// startOwnFPM writes the instance (pool, FPM config, ini, unit) and
// (re)starts it; it returns once the instance answers on its socket.
func startOwnFPM(ctx context.Context, env *Env, l siteLayout) error {
	dir := ownDir(env, l.User)
	if err := env.FS.MkdirAll(filepath.Join(dir, "conf.d"), 0o755, fsx.Root); err != nil {
		return err
	}
	pool, sock, err := ownPool(env, l)
	if err != nil {
		return err
	}
	fpmConf := fmt.Sprintf("; Managed by WSPanel agent: the own PHP-FPM of %s.\n[global]\npid = %s\nerror_log = syslog\nsyslog.ident = php-fpm-%s\n"+
		"daemonize = no\nprocess_control_timeout = 10s\nrlimit_files = 65536\ninclude = %s\n",
		l.Domain, filepath.Join(env.Cfg.FPMStatusDir, l.User+"-own.pid"), l.User, filepath.Join(dir, "pool.conf"))
	ini := fmt.Sprintf("; Managed by WSPanel agent: the PHP settings of %s's own PHP-FPM.\n", l.Domain)
	if l.Xdebug {
		ini += fmt.Sprintf("; Xdebug on for this site only, started by its trigger.\nxdebug.mode = debug\nxdebug.start_with_request = trigger\n"+
			"xdebug.trigger_value = %s\nxdebug.client_host = unix://%s\nxdebug.connect_timeout_ms = 300\nxdebug.log_level = 0\n", l.XdebugTrigger, l.XdebugSocket)
	}
	limits := ""
	if l.OwnMemoryMB > 0 {
		limits += fmt.Sprintf("MemoryMax=%dM\nMemorySwapMax=0\n", l.OwnMemoryMB)
	}
	if l.OwnCPUPercent > 0 {
		limits += fmt.Sprintf("CPUQuota=%d%%\n", l.OwnCPUPercent)
	}
	etc := filepath.Dir(filepath.Dir(config.ForVersion(env.Cfg.FPMPoolDir, l.PHPVersion)))
	unit := fmt.Sprintf("# Managed by WSPanel agent: the own PHP-FPM of %s.\n[Unit]\nDescription=PHP-FPM of %s\nAfter=network.target\nStartLimitIntervalSec=0\n\n"+
		"[Service]\nType=notify\n"+
		// The version's ini and modules, then this instance's: its settings win.
		"Environment=PHP_INI_SCAN_DIR=%s:%s\nExecStart=%s --nodaemonize --fpm-config %s\nExecReload=/bin/kill -USR2 $MAINPID\n"+
		"Restart=on-failure\nRestartSec=2\nTasksMax=%d\n%s\n[Install]\nWantedBy=multi-user.target\n",
		l.Domain, l.Domain, filepath.Join(etc, "fpm", "conf.d"), filepath.Join(dir, "conf.d"),
		config.ForVersion(env.Cfg.FPMBinary, l.PHPVersion), filepath.Join(dir, "php-fpm.conf"), 4*l.FPMChildren+16, limits)
	for path, body := range map[string][]byte{
		filepath.Join(dir, "pool.conf"):                    pool,
		filepath.Join(dir, "php-fpm.conf"):                 []byte(fpmConf),
		filepath.Join(dir, "conf.d", "99-zz-wspanel.ini"):  []byte(ini),
		filepath.Join(env.Cfg.SystemdDir, ownUnit(l.User)): []byte(unit),
	} {
		if err := env.FS.WriteFile(path, body, 0o644, fsx.Root); err != nil {
			return err
		}
	}
	_ = os.Remove(filepath.Join(dir, "conf.d", "99-zz-wspanel-xdebug.ini")) // the earlier name
	if _, err := env.Exec.Run(ctx, "systemctl", "daemon-reload"); err != nil {
		return err
	}
	if _, err := env.Exec.Run(ctx, "systemctl", "enable", ownUnit(l.User)); err != nil {
		return err
	}
	// Restart: new limits, a new trigger or Xdebug on/off take effect.
	if _, err := env.Exec.Run(ctx, "systemctl", "restart", ownUnit(l.User)); err != nil {
		return fmt.Errorf("the own PHP-FPM of %s did not start: %w", l.Domain, err)
	}
	if env.Cfg.DryRun {
		return nil
	}
	for i := 0; i < 50; i++ {
		if fi, err := os.Stat(sock); err == nil && fi.Mode()&os.ModeSocket != 0 {
			return nil
		}
		time.Sleep(100 * time.Millisecond)
	}
	return fmt.Errorf("the own PHP-FPM of %s does not answer on %s", l.Domain, sock)
}

// syncOwnPool: after the site's pool changed (PHP settings, OPcache,
// extensions…), its instance gets the same pool, reloaded gracefully.
func syncOwnPool(ctx context.Context, env *Env, l siteLayout) error {
	if !l.OwnFPM {
		return nil
	}
	path := filepath.Join(ownDir(env, l.User), "pool.conf")
	if !fsx.Exists(path) {
		return startOwnFPM(ctx, env, l)
	}
	pool, _, err := ownPool(env, l)
	if err != nil {
		return err
	}
	if old, err := os.ReadFile(path); err == nil && string(old) == string(pool) {
		return nil
	}
	if err := env.FS.WriteFile(path, pool, 0o644, fsx.Root); err != nil {
		return err
	}
	_, err = env.Exec.Run(ctx, "systemctl", "reload", ownUnit(l.User))
	return err
}

// stopOwnFPM stops and removes a site's instance (nothing when none).
func stopOwnFPM(ctx context.Context, env *Env, user string) error {
	unitFile := filepath.Join(env.Cfg.SystemdDir, ownUnit(user))
	// The unit of an earlier build (Xdebug only) is taken away too.
	old := filepath.Join(env.Cfg.SystemdDir, "wspanel-xdebug-"+user+".service")
	if fsx.Exists(old) {
		_, _ = env.Exec.Run(ctx, "systemctl", "disable", "--now", "wspanel-xdebug-"+user+".service")
		_ = os.Remove(old)
	}
	if !fsx.Exists(unitFile) && !fsx.Exists(ownDir(env, user)) {
		return nil
	}
	_, _ = env.Exec.Run(ctx, "systemctl", "disable", "--now", ownUnit(user))
	_ = os.Remove(unitFile)
	if err := os.RemoveAll(ownDir(env, user)); err != nil {
		return err
	}
	_, err := env.Exec.Run(ctx, "systemctl", "daemon-reload")
	return err
}

// applyOwnFPM brings the web tier and the instance in line with the site:
// the instance starts before the web tier sends to it; the web tier goes
// back to the version's PHP-FPM before the instance stops.
func applyOwnFPM(ctx context.Context, env *Env, l siteLayout) error {
	var rb undo
	if l.OwnFPM {
		if err := startOwnFPM(ctx, env, l); err != nil {
			_ = stopOwnFPM(context.WithoutCancel(ctx), env, l.User)
			return err
		}
		return writeCaddyBlock(ctx, env, "web-site.caddy.tmpl", l, l.WebFile, env.Cfg.WebUnit, validateWeb, &rb)
	}
	if err := writeCaddyBlock(ctx, env, "web-site.caddy.tmpl", l, l.WebFile, env.Cfg.WebUnit, validateWeb, &rb); err != nil {
		return err
	}
	return stopOwnFPM(ctx, env, l.User)
}

// siteIsolation (site.isolation): a classic site runs in its own PHP-FPM
// for good, with the limits its client's package gives.
func siteIsolation(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Domain     string `json:"domain"`
		Isolated   bool   `json:"isolated"`
		MemoryMB   int    `json:"memory_mb"`
		CPUPercent int    `json:"cpu_percent"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	if p.MemoryMB < 0 || (p.MemoryMB > 0 && p.MemoryMB < 64) || p.MemoryMB > 1<<20 || p.CPUPercent < 0 || p.CPUPercent > 6400 {
		return nil, protocol.Invalid("memory_mb: 0 or 64+, cpu_percent: 0-6400")
	}
	release, err := claimSite(p.Domain)
	if err != nil {
		return nil, err
	}
	defer release()
	st, _, err := loadSite(env, p.Domain)
	if err != nil {
		return nil, err
	}
	if st.Mode != "classic" {
		return nil, protocol.Invalid("isolation: only classic (PHP-FPM) sites")
	}
	if p.Isolated {
		st.Isolation = &isolationConfig{MemoryMB: p.MemoryMB, CPUPercent: p.CPUPercent}
	} else {
		st.Isolation = nil
	}
	if err := saveSiteState(env, st); err != nil {
		return nil, err
	}
	l, err := layout(env.Cfg, st)
	if err != nil {
		return nil, err
	}
	if err := applyOwnFPM(ctx, env, l); err != nil {
		return nil, err
	}
	return map[string]any{"domain": p.Domain, "isolated": p.Isolated, "memory_mb": p.MemoryMB, "cpu_percent": p.CPUPercent}, nil
}
