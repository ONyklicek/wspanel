package ops

import (
	"context"
	"encoding/json"
	"fmt"
	"os"
	"path/filepath"
	"strconv"
	"strings"
	"syscall"
	"time"

	"wspanel/agent/internal/config"
	"wspanel/agent/internal/fsx"
)

// A classic site's switch to a new release, without a reload of PHP-FPM.
//
// A reload waits for the running requests of every site on the PHP version
// (up to process_control_timeout, then kills them) and takes no new ones
// meanwhile: one slow request of any site held all the others for seconds.
// Here only the site's own processes are told to go: each finishes the
// request it has, however long, and exits; the master, never touched, starts
// new ones for the new requests.

// retireScript marks the site's compiled files in the shared OPcache as gone
// (compiled again on their next use), except those of the release it is told
// to keep. OPcache counts them as wasted and frees them itself when it runs
// full. It runs in the site's own pool, as the site.
const retireScript = `<?php
ini_set('memory_limit', '-1');
$n = 0;
if (function_exists('opcache_get_status') && ($s = @opcache_get_status(true))) {
    foreach (array_keys($s['scripts'] ?? []) as $f) {
        if (str_starts_with($f, $_SERVER['WSP_HOME']) && ($_SERVER['WSP_KEEP'] === '' || !str_starts_with($f, $_SERVER['WSP_KEEP']))) {
            $n += (int) opcache_invalidate($f, true);
        }
    }
}
echo 'retired ', $n;
`

// renewFPM makes the site's PHP processes start afresh. keep: a release
// whose compiled files are current ("" = none). An
// error: the processes could not be told. A variable for the tests.
var renewFPM = func(ctx context.Context, env *Env, l siteLayout, keep string, logf func(string, ...any)) error {
	if env.Cfg.DryRun {
		return nil
	}
	if n, err := retireOpcache(ctx, env, l, keep); err != nil {
		logf("OPcache of the site was not cleared: %v\n", err)
	} else {
		logf("OPcache: %s compiled files of earlier code retired\n", n)
	}
	n, err := retireFPMChildren(ctx, env, l)
	if err != nil {
		logf("PHP processes of the site: %v\n", err)
		return err
	}
	logf("PHP-FPM: %d processes finish their request and make room for new ones (no reload, no other site is touched)\n", n)
	return nil
}

// refreshFPM makes the site's PHP pick up its release: its own processes
// anew, or a reload of PHP-FPM when they cannot be told, above all because
// the pool does not run yet (a site restored onto a new server: its pool file
// is there, PHP-FPM has not read it).
func refreshFPM(ctx context.Context, env *Env, l siteLayout, keep string, logf func(string, ...any)) {
	if renewFPM(ctx, env, l, keep, logf) == nil {
		return
	}
	if err := validateFPM(ctx, env, l.PHPVersion); err != nil {
		logf("PHP-FPM is not reloaded: %v\n", err)
		return
	}
	units := []string{config.ForVersion(env.Cfg.FPMUnit, l.PHPVersion)}
	if l.OwnFPM {
		units = append(units, ownUnit(l.User))
	}
	for _, u := range units {
		if _, err := env.Exec.Run(ctx, "systemctl", "reload-or-restart", u); err != nil {
			logf("reload %s: %v\n", u, err)
			continue
		}
		logf("reloaded %s\n", u)
	}
}

func retireOpcache(ctx context.Context, env *Env, l siteLayout, keep string) (string, error) {
	path := filepath.Join(l.Home, "tmp", "wsp-retire-"+randomHex(8)+".php")
	if err := writeSiteFile(ctx, env, l, path, retireScript); err != nil {
		return "", err
	}
	defer func() { _ = asUser(context.WithoutCancel(ctx), env, l.User, "/usr/bin/rm", "-f", "--", path) }()
	if keep != "" {
		keep = filepath.Join(l.Home, "releases", keep) + "/"
	}
	ctx, cancel := context.WithTimeout(ctx, 15*time.Second)
	defer cancel()
	status, body, err := fcgiDo(ctx, l.WebSocketFPM, map[string]string{
		"SCRIPT_FILENAME": path, "SCRIPT_NAME": "/" + filepath.Base(path), "REQUEST_METHOD": "GET",
		"SERVER_PROTOCOL": "HTTP/1.1", "GATEWAY_INTERFACE": "CGI/1.1", "WSP_HOME": l.Home + "/", "WSP_KEEP": keep,
	})
	if err != nil {
		return "", err
	}
	n, ok := strings.CutPrefix(string(body), "retired ")
	if _, err := strconv.Atoi(n); !ok || err != nil {
		return "", fmt.Errorf("HTTP %d", status)
	}
	return n, nil
}

// retireFPMChildren sends the pool's processes SIGQUIT, FPM's own "finish
// and exit". The pool names them; only a process of the site's user is
// signalled.
func retireFPMChildren(ctx context.Context, env *Env, l siteLayout) (int, error) {
	owner, err := lookupOwner(env, l.User)
	if err != nil {
		return 0, err
	}
	sock := l.StatusSocket
	if l.OwnFPM {
		sock = filepath.Join(env.Cfg.FPMStatusDir, l.User+"-own.sock")
	}
	body, err := fcgiGet(ctx, sock, map[string]string{
		"SCRIPT_NAME": "/wsp-fpm-status", "SCRIPT_FILENAME": "/wsp-fpm-status", "REQUEST_URI": "/wsp-fpm-status?json&full",
		"QUERY_STRING": "json&full", "REQUEST_METHOD": "GET", "SERVER_PROTOCOL": "HTTP/1.1", "GATEWAY_INTERFACE": "CGI/1.1",
	})
	if err != nil {
		return 0, err
	}
	var st struct {
		Processes []struct {
			PID int `json:"pid"`
		} `json:"processes"`
	}
	if err := json.Unmarshal(body, &st); err != nil {
		return 0, fmt.Errorf("fpm status: %w", err)
	}
	n := 0
	for _, p := range st.Processes {
		fi, err := os.Stat(filepath.Join("/proc", strconv.Itoa(p.PID)))
		if p.PID <= 1 || err != nil {
			continue
		}
		if s, ok := fi.Sys().(*syscall.Stat_t); !ok || int(s.Uid) != owner.UID {
			continue
		}
		if syscall.Kill(p.PID, syscall.SIGQUIT) == nil {
			n++
		}
	}
	return n, nil
}

// tryClassic asks the new release for its front page before any visitor can:
// the request goes to the site's pool with the release's own path, while
// `current` still points at the old one. A release without a front
// controller (static files) has nothing to try.
// (A variable for the tests.)
var tryClassic = func(ctx context.Context, d *deployment) (bool, string) {
	l := d.l
	root := filepath.Join(d.dir(), "public")
	script := filepath.Join(root, "index.php")
	if d.env.Cfg.DryRun || !fsx.Exists(script) {
		return true, ""
	}
	d.logf("\n==> Trying the new release (visitors still get the old one)\n")
	why := ""
	for i := range 3 {
		if i > 0 {
			select {
			case <-ctx.Done():
				return false, ctx.Err().Error()
			case <-time.After(time.Second):
			}
		}
		rctx, cancel := context.WithTimeout(ctx, 20*time.Second)
		status, _, err := fcgiDo(rctx, l.WebSocketFPM, map[string]string{
			"SCRIPT_FILENAME": script, "DOCUMENT_ROOT": root, "SCRIPT_NAME": "/index.php", "DOCUMENT_URI": "/index.php",
			"PHP_SELF": "/index.php", "REQUEST_URI": "/", "QUERY_STRING": "", "REQUEST_METHOD": "GET", "REQUEST_SCHEME": "https",
			"SERVER_PROTOCOL": "HTTP/1.1", "GATEWAY_INTERFACE": "CGI/1.1", "SERVER_NAME": l.Domain, "SERVER_PORT": "443", "HTTPS": "on",
			"REMOTE_ADDR": "127.0.0.1", "REMOTE_PORT": "0", "CONTENT_LENGTH": "", "CONTENT_TYPE": "",
			"HTTP_HOST": l.Domain, "HTTP_X_FORWARDED_PROTO": "https", "HTTP_USER_AGENT": "wspanel-health", "HTTP_ACCEPT": "*/*",
		})
		cancel()
		switch {
		case err != nil:
			why = err.Error()
		case status >= 500:
			why = "HTTP " + strconv.Itoa(status)
		default:
			d.logf("HTTP %d\n", status)
			return true, ""
		}
		d.logf("%s\n", why)
	}
	return false, why
}
