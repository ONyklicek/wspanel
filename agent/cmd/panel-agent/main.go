// panel-agent is the only privileged component of WSPanel. It listens on a
// Unix socket and executes a fixed whitelist of operations for the panel.
package main

import (
	"bufio"
	"context"
	"encoding/hex"
	"encoding/json"
	"errors"
	"flag"
	"fmt"
	"log/slog"
	"net"
	"os"
	"os/signal"
	"runtime"
	"strings"
	"syscall"
	"time"

	"wspanel/agent/internal/audit"
	"wspanel/agent/internal/config"
	"wspanel/agent/internal/executor"
	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/ops"
	"wspanel/agent/internal/peercred"
	"wspanel/agent/internal/server"
)

func main() {
	cfgPath := flag.String("config", "/etc/panel-agent/agent.json", "config file")
	showVersion := flag.Bool("version", false, "print version and exit")
	probeBind := flag.String("probe-bind", "", "internal: try to bind addr, print bound/denied (socket-bind enforcement probe)")
	backup := flag.String("backup", "", "run a scheduled backup of engine/name and exit (used by backup timers)")
	keep := flag.Int("keep", 7, "with -backup: number of backups to keep")
	siteBackup := flag.String("site-backup", "", "run a scheduled backup of the site <domain> and exit (used by site backup timers)")
	mailFetch := flag.String("mail-fetch", "", "download the external mailboxes (\"all\") once and exit (used by the mail fetch timer)")
	fileopHome := flag.String("fileop", "", "internal: serve one file-manager request inside this site home (run as the site user)")
	mountBind := flag.String("mount-bind", "", "internal: bind the staged network disk <domain>/<name> into the site (its unit's ExecStartPost)")
	mountUnbind := flag.String("mount-unbind", "", "internal: remove the bind of the network disk <domain>/<name> (its unit's ExecStop)")
	backupManifest := flag.String("server-backup-manifest", "", "print what a server backup holds (recovery key in WSPANEL_RECOVERY_KEY) and exit")
	restoreState := flag.String("server-restore", "", "restore a server backup's state onto this server (wspanel-restore; the agent stopped)")
	restoreData := flag.String("server-restore-data", "", "after -server-restore: restore the sites, databases and mail of that server backup")
	pythonInstall := flag.String("python-install", "", "install these CPython versions (comma-separated, e.g. 3.13) with uv and exit (install.sh --python)")
	backupsDir := flag.String("backups", "", "with -server-restore-data: a copy of the old server's /var/backups/wspanel instead of the off-site storage")
	printKey := flag.Bool("recovery-key", false, "print the recovery key (signs off-site copies, encrypts server backups) and exit; root only")
	importKey := flag.Bool("import-recovery-key", false, "replace the recovery key with another server's, read from stdin, and exit; root only")
	mirrorPipe := flag.Bool("mirror-pipe", false, "internal: rsync's transport to the mirror's primary (rsync -e)")
	rsyncRelay := flag.Bool("rsync-relay", false, "internal: the remote shell of a site user's rsync pulling into its site (the agent opens the connection)")
	rsyncConfined := flag.String("rsync-confined", "", "internal: root's rsync over this folder, where no symlink is followed (a site's user may change it meanwhile)")
	mirrorPromote := flag.Bool("mirror-promote", false, "promote this standby to the mirror's primary now (when its panel is not reachable) and exit; root only")
	mirrorForce := flag.Bool("mirror-force", false, "with -mirror-promote: also when the primary runs another version the copy is not complete, or its web server still answers")
	mirrorStatus := flag.Bool("mirror-status", false, "print the mirror's state as JSON and exit")
	mirrorVIP := flag.String("mirror-vip", "", "set this node's floating IP (an IPv4 address in the LAN; \"off\" removes it) and exit; set the same address on both nodes")
	mirrorVIPIface := flag.String("mirror-vip-interface", "", "with -mirror-vip: the interface (default: the one whose network holds the address)")
	mirrorBootGate := flag.Bool("mirror-boot-gate", false, "internal: the edge's ExecStartPre at a boot: a mirror's primary keeps its sites off until the agent hears from the standby")
	firstSlots := flag.Bool("first-slots", false, "move the worker sites to the slot an agent before 1.29 knows and exit (wspanel-rollback; the agent stopped)")
	phpPin := flag.Bool("php-pin", false, "write the apt pin that keeps PHP newer than the newest set up (the agent's, or one of the versions given as arguments) off the server, print that version, and exit (install.sh)")
	setupStorage := flag.String("setup-storage", "", "before the first install: keep the data on the disk with room for it (auto, none, or a mount point) and exit (install.sh --storage)")
	tuneDB := flag.Bool("tune-db", false, "size the shared database servers' memory for this server's RAM, print the units to restart, and exit (install.sh)")
	keepLocalCerts := flag.Bool("keep-local-certs", false, "keep the sites with automatic certificates on the internal CA, print them, and exit (install.sh, before the edge's local_certs option goes)")
	flag.Parse()
	if *rsyncRelay {
		if err := ops.RunRsyncRelay(flag.Args()); err != nil {
			fmt.Fprintln(os.Stderr, err)
			os.Exit(1)
		}
		return
	}
	if *rsyncConfined != "" {
		fmt.Fprintln(os.Stderr, ops.RunRsyncConfined(*rsyncConfined, flag.Args())) // returns only when it failed
		os.Exit(1)
	}
	if *mirrorPipe {
		if err := ops.RunMirrorPipe(*cfgPath, flag.Args()); err != nil {
			fmt.Fprintln(os.Stderr, err)
			os.Exit(1)
		}
		return
	}
	if *mirrorBootGate {
		cfg, err := config.Load(*cfgPath)
		if err == nil {
			err = ops.MirrorBootGate(&ops.Env{Cfg: cfg, FS: &fsx.FS{DryRun: cfg.DryRun}})
		}
		if err != nil {
			fmt.Fprintln(os.Stderr, "mirror boot gate:", err)
			os.Exit(1)
		}
		return
	}
	if *mirrorPromote || *mirrorStatus || *mirrorVIP != "" {
		if err := runMirrorCLI(*cfgPath, mirrorCLI{promote: *mirrorPromote, force: *mirrorForce, vip: *mirrorVIP, vipIface: *mirrorVIPIface}); err != nil {
			fmt.Fprintln(os.Stderr, err)
			os.Exit(1)
		}
		return
	}
	if *phpPin {
		ceiling, err := ops.WritePHPPin(config.Defaults().PHPPin, flag.Args()...)
		if err != nil {
			fmt.Fprintln(os.Stderr, err)
			os.Exit(1)
		}
		fmt.Println(ceiling)
		os.Exit(0)
	}
	if *keepLocalCerts {
		cfg, err := config.Load(*cfgPath)
		if err == nil {
			var domains []string
			domains, err = ops.KeepLocalCerts(&ops.Env{Cfg: cfg, FS: &fsx.FS{DryRun: cfg.DryRun}})
			for _, d := range domains {
				fmt.Println(d)
			}
		}
		if err != nil {
			fmt.Fprintln(os.Stderr, err)
			os.Exit(1)
		}
		return
	}
	if *setupStorage != "" {
		cfg := config.Defaults()
		env := &ops.Env{Cfg: cfg, Exec: executor.NewReal(binaries(cfg), []string{"PATH=/usr/sbin:/usr/bin:/sbin:/bin", "LANG=C.UTF-8"}), FS: &fsx.FS{}, ConfigPath: *cfgPath}
		if err := ops.SetUpStorage(context.Background(), env, *setupStorage, os.Stdout); err != nil {
			fmt.Fprintln(os.Stderr, err)
			os.Exit(1)
		}
		return
	}
	if *tuneDB {
		cfg, err := config.Load(*cfgPath)
		if err == nil {
			var units []string
			units, err = ops.TuneSharedDBServers(&ops.Env{Cfg: cfg, FS: &fsx.FS{DryRun: cfg.DryRun}})
			for _, u := range units {
				fmt.Println(u)
			}
		}
		if err != nil {
			fmt.Fprintln(os.Stderr, err)
			os.Exit(1)
		}
		return
	}
	if *printKey || *importKey {
		if err := runRecoveryKey(*cfgPath, *importKey); err != nil {
			fmt.Fprintln(os.Stderr, err)
			os.Exit(1)
		}
		return
	}
	if *mountBind != "" || *mountUnbind != "" {
		cfg, err := config.Load(*cfgPath)
		if err == nil {
			ref := *mountBind + *mountUnbind
			domain, name, _ := strings.Cut(ref, "/")
			if *mountBind != "" {
				err = ops.BindSiteMount(cfg, domain, name)
			} else {
				err = ops.UnbindSiteMount(cfg, domain, name)
			}
		}
		if err != nil {
			fmt.Fprintln(os.Stderr, err)
			os.Exit(1)
		}
		return
	}
	if *backupManifest != "" || *restoreState != "" || *restoreData != "" {
		if err := runServerRestore(*cfgPath, *backupManifest, *restoreState, *restoreData, *backupsDir); err != nil {
			fmt.Fprintln(os.Stderr, err)
			os.Exit(1)
		}
		return
	}
	if *firstSlots {
		cfg, err := config.Load(*cfgPath)
		if err == nil {
			env := &ops.Env{Cfg: cfg, Exec: executor.NewReal(binaries(cfg), []string{"PATH=/usr/sbin:/usr/bin:/sbin:/bin", "LANG=C.UTF-8",
				"HOME=" + cfg.StateDir, "XDG_DATA_HOME=" + cfg.StateDir + "/xdg/data", "XDG_CONFIG_HOME=" + cfg.StateDir + "/xdg/config"}), FS: &fsx.FS{DryRun: cfg.DryRun}}
			err = ops.FirstSlots(context.Background(), env, os.Stdout)
		}
		if err != nil {
			fmt.Fprintln(os.Stderr, err)
			os.Exit(1)
		}
		return
	}
	if *pythonInstall != "" {
		if err := runPythonInstall(*cfgPath, *pythonInstall); err != nil {
			fmt.Fprintln(os.Stderr, err)
			os.Exit(1)
		}
		return
	}
	if *showVersion {
		fmt.Println(ops.Version)
		return
	}
	if *fileopHome != "" {
		// Started by the agent through setpriv as the site user; never as root.
		if os.Geteuid() == 0 {
			fmt.Fprintln(os.Stderr, "fileop must not run as root")
			os.Exit(2)
		}
		if err := ops.RunFileOp(*fileopHome); err != nil {
			fmt.Fprintln(os.Stderr, err)
			os.Exit(1)
		}
		return
	}
	if *probeBind != "" {
		// Only EACCES/EPERM count as "denied"; anything else (port in use, ...)
		// is reported as an error so the caller fails closed.
		ln, err := net.Listen("tcp", *probeBind)
		switch {
		case err == nil:
			ln.Close()
			fmt.Println("bound")
		case errors.Is(err, syscall.EACCES) || errors.Is(err, syscall.EPERM):
			fmt.Println("denied")
		default:
			fmt.Println("error: " + err.Error())
		}
		return
	}

	log := slog.New(slog.NewTextHandler(os.Stderr, nil))
	if *mailFetch != "" {
		if err := runMailFetchMode(*cfgPath, log); err != nil {
			log.Error("mail fetch failed", "err", err)
			os.Exit(1)
		}
		return
	}
	if *siteBackup != "" {
		if err := runSiteBackupMode(*cfgPath, *siteBackup, log); err != nil {
			log.Error("site backup failed", "err", err)
			os.Exit(1)
		}
		return
	}
	if *backup != "" {
		if err := runBackupMode(*cfgPath, *backup, *keep, log); err != nil {
			log.Error("backup failed", "err", err)
			os.Exit(1)
		}
		return
	}
	if err := run(*cfgPath, log); err != nil {
		log.Error("fatal", "err", err)
		os.Exit(1)
	}
}

func run(cfgPath string, log *slog.Logger) error {
	cfg, err := config.Load(cfgPath)
	if err != nil {
		return err
	}
	if !cfg.DryRun {
		if runtime.GOOS != "linux" || !peercred.Supported {
			return fmt.Errorf("real mode requires Linux; set dry_run for development")
		}
		if os.Geteuid() != 0 {
			return fmt.Errorf("must run as root")
		}
	}

	var exec executor.Executor
	if cfg.DryRun {
		exec = &executor.DryRun{Log: func(s string) { log.Info(s) }, Responder: dryResponder}
	} else {
		exec = executor.NewReal(binaries(cfg), []string{
			"PATH=/usr/sbin:/usr/bin:/sbin:/bin",
			"LANG=C.UTF-8",
			"DEBIAN_FRONTEND=noninteractive",
			// Caddy validation must not write into /root.
			"HOME=" + cfg.StateDir,
			"XDG_DATA_HOME=" + cfg.StateDir + "/xdg/data",
			"XDG_CONFIG_HOME=" + cfg.StateDir + "/xdg/config",
		})
	}

	a, err := audit.Open(cfg.AuditLog)
	if err != nil {
		return fmt.Errorf("audit log: %w", err)
	}
	defer a.Close()

	env := &ops.Env{Cfg: cfg, Exec: exec, FS: &fsx.FS{DryRun: cfg.DryRun}, ConfigPath: cfgPath}
	srv := server.New(env, a, log)
	ln, err := srv.Listen()
	if err != nil {
		return err
	}
	log.Info("panel-agent listening", "socket", cfg.Socket, "version", ops.Version, "dry_run", cfg.DryRun)

	ctx, stop := signal.NotifyContext(context.Background(), syscall.SIGINT, syscall.SIGTERM)
	defer stop()
	go ops.ConnectStorageOnStart(ctx, env, func(format string, args ...any) { log.Info(fmt.Sprintf(format, args...)) })
	go ops.DrainIdleSlots(ctx, env, func(format string, args ...any) { log.Info(fmt.Sprintf(format, args...)) })
	go ops.MigrateLegacyWorkers(ctx, env, func(format string, args ...any) { log.Info(fmt.Sprintf(format, args...)) })
	go ops.RenderMailOnStart(ctx, env, func(format string, args ...any) { log.Info(fmt.Sprintf(format, args...)) })
	// First of all: a mirror's primary that starts serves nothing until it
	// knows the standby did not take over meanwhile.
	ops.MirrorStartGate(ctx, env, func(format string, args ...any) { log.Info(fmt.Sprintf(format, args...)) })
	go ops.RenderEdgesOnStart(ctx, env, func(format string, args ...any) { log.Info(fmt.Sprintf(format, args...)) })
	go ops.SharedDBOverSocketOnStart(ctx, env, func(format string, args ...any) { log.Info(fmt.Sprintf(format, args...)) })
	go ops.EnvRefsOnStart(ctx, env, func(format string, args ...any) { log.Info(fmt.Sprintf(format, args...)) })
	go ops.RenderGameUnitsOnStart(ctx, env, func(format string, args ...any) { log.Info(fmt.Sprintf(format, args...)) })
	go ops.ApplySiteGuardOnStart(ctx, env, func(format string, args ...any) { log.Info(fmt.Sprintf(format, args...)) })
	go ops.RenderWorkerStopOnStart(ctx, env, func(format string, args ...any) { log.Info(fmt.Sprintf(format, args...)) })
	go ops.RenderWorkersFinishOnStart(ctx, env, func(format string, args ...any) { log.Info(fmt.Sprintf(format, args...)) })
	go ops.RenderFixedPortsOnStart(ctx, env, func(format string, args ...any) { log.Info(fmt.Sprintf(format, args...)) })
	go ops.RenderCleanStopOnStart(ctx, env, func(format string, args ...any) { log.Info(fmt.Sprintf(format, args...)) })
	go ops.MountSitesOnStart(ctx, env, func(format string, args ...any) { log.Info(fmt.Sprintf(format, args...)) })
	go ops.RenderCupsOnStart(ctx, env, func(format string, args ...any) { log.Info(fmt.Sprintf(format, args...)) })
	go ops.NetTrialOnStart(ctx, env, func(format string, args ...any) { log.Info(fmt.Sprintf(format, args...)) })
	go ops.MirrorRun(ctx, env, func(format string, args ...any) { log.Info(fmt.Sprintf(format, args...)) })
	go ops.ShieldRun(ctx, env, func(format string, args ...any) { log.Info(fmt.Sprintf(format, args...)) })
	go ops.TransferRun(ctx, env, func(format string, args ...any) { log.Info(fmt.Sprintf(format, args...)) })
	// At once, not after Serve: that waits for the running jobs, and systemd
	// may end the agent before they do.
	told := make(chan struct{})
	go func() {
		defer close(told)
		<-ctx.Done()
		ops.Goodbye(env)
	}()
	err = srv.Serve(ctx, ln)
	if ctx.Err() != nil {
		<-told
	}
	return err
}

// runBackupMode runs one scheduled backup (from a systemd timer) with the same
// executor allowlist as the daemon, and records it in the audit log.
func runBackupMode(cfgPath, spec string, keep int, log *slog.Logger) error {
	cfg, err := config.Load(cfgPath)
	if err != nil {
		return err
	}
	a, err := audit.Open(cfg.AuditLog)
	if err != nil {
		return err
	}
	defer a.Close()
	env := &ops.Env{Cfg: cfg, Exec: executor.NewReal(binaries(cfg), []string{"PATH=/usr/sbin:/usr/bin:/sbin:/bin", "LANG=C.UTF-8"}), FS: &fsx.FS{DryRun: cfg.DryRun}}
	start := time.Now()
	out, err := ops.RunScheduledBackup(context.Background(), env, spec, keep)
	params, _ := json.Marshal(map[string]any{"backup": spec, "keep": keep})
	entry := audit.Entry{Time: start.UTC(), Op: "db.backup.scheduled", Params: params, PeerUID: 0, OK: err == nil, DurationMS: time.Since(start).Milliseconds()}
	if err != nil {
		entry.Error = err.Error()
	}
	_ = a.Write(entry)
	log.Info("scheduled backup", "spec", spec, "result", out)
	return err
}

// runSiteBackupMode runs one scheduled whole-site backup (from its timer).
func runSiteBackupMode(cfgPath, domain string, log *slog.Logger) error {
	cfg, err := config.Load(cfgPath)
	if err != nil {
		return err
	}
	a, err := audit.Open(cfg.AuditLog)
	if err != nil {
		return err
	}
	defer a.Close()
	env := &ops.Env{Cfg: cfg, Exec: executor.NewReal(binaries(cfg), []string{"PATH=/usr/sbin:/usr/bin:/sbin:/bin", "LANG=C.UTF-8"}), FS: &fsx.FS{DryRun: cfg.DryRun}}
	start := time.Now()
	out, err := ops.RunScheduledSiteBackup(context.Background(), env, domain)
	params, _ := json.Marshal(map[string]any{"domain": domain})
	entry := audit.Entry{Time: start.UTC(), Op: "site.backup.scheduled", Params: params, PeerUID: 0, OK: err == nil, DurationMS: time.Since(start).Milliseconds()}
	if err != nil {
		entry.Error = err.Error()
	}
	_ = a.Write(entry)
	log.Info("scheduled site backup", "domain", domain, "result", out)
	return err
}

// runMailFetchMode downloads the external mailboxes once (the timer).
func runMailFetchMode(cfgPath string, log *slog.Logger) error {
	cfg, err := config.Load(cfgPath)
	if err != nil {
		return err
	}
	env := &ops.Env{Cfg: cfg, ConfigPath: cfgPath, Exec: executor.NewReal(binaries(cfg), []string{"PATH=/usr/sbin:/usr/bin:/sbin:/bin", "LANG=C.UTF-8"}), FS: &fsx.FS{DryRun: cfg.DryRun}}
	err = ops.RunMailFetch(context.Background(), env)
	if err != nil {
		// One provider down must not look like the whole timer failing for
		// ever: the status file says which; the unit only logs it.
		log.Warn("some mailboxes were not downloaded", "err", err)
	}
	return nil
}

// binaries is the executor allowlist: logical name -> absolute path.
func binaries(cfg config.Config) map[string]string {
	b := map[string]string{
		"systemctl":          "/usr/bin/systemctl",
		"uv":                 cfg.UVBin, // python.install (as root: uv itself, the interpreters into /opt/uv/python)
		"useradd":            "/usr/sbin/useradd",
		"userdel":            "/usr/sbin/userdel",
		"usermod":            "/usr/sbin/usermod",
		"gpasswd":            "/usr/bin/gpasswd",
		"mariadb-install-db": "/usr/bin/mariadb-install-db",
		"mongosh":            "/usr/bin/mongosh",
		"mongodump":          "/usr/bin/mongodump",
		"mongorestore":       "/usr/bin/mongorestore",
		"mongodb-setup":      "/usr/lib/wspanel/mongodb.sh",
		"mongodb-mirror":     "/usr/lib/wspanel/mongodb-mirror.sh", // seed (the standby's data folder)
		"mssql-odbc":         "/usr/lib/wspanel/mssql-odbc.sh",     // install | test (MSSQL drivers for PHP)
		"pg_createcluster":   "/usr/bin/pg_createcluster",
		"pg_dropcluster":     "/usr/bin/pg_dropcluster",
		"groupadd":           "/usr/sbin/groupadd",
		"groupdel":           "/usr/sbin/groupdel",
		"chown":              "/usr/bin/chown",   // a site moving between clients (-h, never follows links)
		"setfacl":            "/usr/bin/setfacl", // root: only the owning-group entry of a site home (no -R)
		"findmnt":            "/usr/bin/findmnt",
		"quotaon":            "/usr/sbin/quotaon", // -p only: is the group quota on
		"setquota":           "/usr/sbin/setquota",
		"chpasswd":           "/usr/sbin/chpasswd", // password on stdin only
		"postconf":           "/usr/sbin/postconf",
		"postmap":            "/usr/sbin/postmap",
		"postqueue":          "/usr/sbin/postqueue",
		"postsuper":          "/usr/sbin/postsuper",
		"postfix":            "/usr/sbin/postfix", // reload only
		"doveadm":            "/usr/bin/doveadm",  // quota get
		"mail-hosting":       "/usr/lib/wspanel/mail-hosting.sh",
		"xhprof":             "/usr/lib/wspanel/xhprof.sh",
		"dns-setup":          "/usr/lib/wspanel/dns.sh",         // install|remove
		"redis-setup":        "/usr/lib/wspanel/redis.sh",       // install|--remove
		"rabbitmq-setup":     "/usr/lib/wspanel/rabbitmq.sh",    // install|--remove
		"meilisearch-setup":  "/usr/lib/wspanel/meilisearch.sh", // install|--remove
		"meilisearch":        "/usr/local/bin/meilisearch",
		"typesense-setup":    "/usr/lib/wspanel/typesense.sh", // install|--remove
		"typesense-server":   "/usr/local/bin/typesense-server",
		"pgvector-setup":     "/usr/lib/wspanel/pgvector.sh",   // install|--remove
		"opensearch-setup":   "/usr/lib/wspanel/opensearch.sh", // install|--remove
		"curl":               "/usr/bin/curl",                  // health and stats of a site's own services on 127.0.0.1
		"rabbitmqctl":        "/usr/sbin/rabbitmqctl",
		"cups-setup":         "/usr/lib/wspanel/cups.sh", // install|--remove
		"lpadmin":            "/usr/sbin/lpadmin",
		"lpinfo":             "/usr/sbin/lpinfo",
		"lpstat":             "/usr/bin/lpstat",
		"lpoptions":          "/usr/bin/lpoptions",
		"lp":                 "/usr/bin/lp", // test page, hold/release of a job
		"cancel":             "/usr/bin/cancel",
		"cupsenable":         "/usr/sbin/cupsenable",
		"cupsdisable":        "/usr/sbin/cupsdisable",
		"cupsaccept":         "/usr/sbin/cupsaccept",
		"cupsreject":         "/usr/sbin/cupsreject",
		"valkey-setup":       "/usr/lib/wspanel/valkey.sh", // install|--remove
		"redis-server":       "/usr/bin/redis-server",      // --version only
		"rsync":              "/usr/bin/rsync",             // the mirror: --server --sender (checked) and the standby's pull
		"panel-agent":        cfg.AgentBinary,              // -rsync-confined only
		"ssh":                "/usr/bin/ssh",               // the mirror: Windows DNS (pinned host key, one fixed account)
		"import-shell":       "/bin/bash",                  // import from this server itself (install --takeover): the same fixed commands the SSH import sends
		"ssh-keygen":         "/usr/bin/ssh-keygen",
		"mirror-hook":        "/usr/bin/env",               // root's own scripts in /etc/wspanel/mirror/hooks (root-owned, checked)
		"clamav":             "/usr/lib/wspanel/clamav.sh", // enable|disable
		"nft":                "/usr/sbin/nft",              // -f <the agent's own ruleset> only
		"saslpasswd2":        "/usr/sbin/saslpasswd2",      // password on stdin (-p)
		"setpriv":            "/usr/bin/setpriv",           // runs fixed binaries as a site user
		"systemd-analyze":    "/usr/bin/systemd-analyze",
		"systemd-tmpfiles":   "/usr/bin/systemd-tmpfiles",
		"systemd-run":        "/usr/bin/systemd-run",
		"mariadb":            "/usr/bin/mariadb",
		"mariadb-dump":       "/usr/bin/mariadb-dump",
		"pg_restore":         "/usr/bin/pg_restore", // a restore on the shared cluster, as the database's temporary login (never the superuser)
		"sqlite3":            "/usr/bin/sqlite3",    // consistent copies of the panel's and PowerDNS's databases
		"apt-get":            "/usr/bin/apt-get",
		"unattended-upgrade": "/usr/bin/unattended-upgrade",
		"fail2ban-client":    "/usr/bin/fail2ban-client",
		"smbclient":          "/usr/bin/smbclient",
		"gpg":                "/usr/bin/gpg",         // dearmor WSPanel's key only (the game catalog)
		"gpgv":               "/usr/bin/gpgv",        // the game catalog's signature
		"rclone":             "/usr/bin/rclone",      // obscure only (a mount's password, on stdin)
		"ssh-keyscan":        "/usr/bin/ssh-keyscan", // an SFTP disk's host key, when it is added
		"journalctl":         "/usr/bin/journalctl",
		"loginctl":           "/usr/bin/loginctl",
		"dpkg-query":         "/usr/bin/dpkg-query",
		"phpenmod":           "/usr/sbin/phpenmod", // an extension on/off for a whole PHP version
		"phpdismod":          "/usr/sbin/phpdismod",
		"apt-cache":          "/usr/bin/apt-cache",
		"apt-mark":           "/usr/bin/apt-mark",    // hold/unhold, showmanual/showhold
		"hostnamectl":        "/usr/bin/hostnamectl", // set-hostname
		"timedatectl":        "/usr/bin/timedatectl", // show, list-timezones, set-timezone, set-ntp
		"networkctl":         "/usr/bin/networkctl",
		"ifdown":             "/usr/sbin/ifdown",
		"nmcli":              "/usr/bin/nmcli",     // the server's own address
		"fallocate":          "/usr/bin/fallocate", // the swap file only
		"dd":                 "/usr/bin/dd",        // the swap file where fallocate cannot
		"mkswap":             "/usr/sbin/mkswap",
		"swapon":             "/usr/sbin/swapon",
		"swapoff":            "/usr/sbin/swapoff",
		"du":                 "/usr/bin/du",         // disk usage by directory (-x, never follows links)
		"smartctl":           "/usr/sbin/smartctl",  // disk health, read only (-i -H -A)
		"mkfs.ext4":          "/usr/sbin/mkfs.ext4", // storage.prepare only: a disk found empty, or given up
		"mkfs.xfs":           "/usr/sbin/mkfs.xfs",
		"mkfs.exfat":         "/usr/sbin/mkfs.exfat",
		"blkid":              "/usr/sbin/blkid",  // the UUID mkfs.exfat gave
		"wipefs":             "/usr/sbin/wipefs", // -n; -a only for what storage.prepare has just made, and a partition given up
		"udevadm":            "/usr/bin/udevadm", // settle, trigger of the disks just formatted
		"sfdisk":             "/usr/sbin/sfdisk", // --json, --dump; -N only to grow a partition (storage.grow); a new table (storage.prepare)
		"partx":              "/usr/bin/partx",   // --update after that; --delete of the one deleted (storage.drop_part)
		"lvs":                "/usr/sbin/lvs",
		"vgs":                "/usr/sbin/vgs",
		"pvs":                "/usr/sbin/pvs",
		"pvresize":           "/usr/sbin/pvresize", // storage.grow
		"lvextend":           "/usr/sbin/lvextend", // storage.grow
		"ip":                 "/usr/sbin/ip",       // -j addr/route show; addr add/del of the mirror's floating IP only
		"ufw":                cfg.UFWBinary,
		"frankenphp":         cfg.FrankenPHPBin,
		"fnm":                "/usr/local/bin/fnm", // install of a Node major (--fnm-dir /opt/fnm install <major>)
	}
	// Every version the panel can install, so a version added at runtime
	// (php.install) is usable without restarting the agent.
	// Newer ones sury publishes later too (php.install offers them): every
	// minor of PHP 8 and 9.
	for _, v := range append(append([]string{}, cfg.PHPVersions...), ops.InstallablePHP...) {
		b["php-fpm"+v] = config.ForVersion(cfg.FPMBinary, v)
	}
	for major, last := range map[int]int{8: 19, 9: 9} {
		for minor := 0; minor <= last; minor++ {
			v := fmt.Sprintf("%d.%d", major, minor)
			b["php-fpm"+v] = config.ForVersion(cfg.FPMBinary, v)
		}
	}
	return b
}

// dryResponder fakes plausible output so the panel UI works on a dev machine.
func dryResponder(c executor.Call) (executor.Result, error) {
	switch c.Name {
	case "systemctl":
		if len(c.Args) > 0 && c.Args[0] == "show" {
			out := ""
			for _, a := range c.Args {
				if a == "--" || a[0] == '-' || a == "show" {
					continue
				}
				out += "Id=" + a + "\nLoadState=loaded\nActiveState=active\nSubState=running\nUnitFileState=enabled\n\n"
			}
			return executor.Result{Stdout: out}, nil
		}
	case "ufw":
		if len(c.Args) > 0 && c.Args[0] == "status" {
			return executor.Result{Stdout: "Status: active\n\nTo                         Action      From\n--                         ------      ----\n22/tcp                     ALLOW       Anywhere\n80/tcp                     ALLOW       Anywhere\n443                        ALLOW       Anywhere\n22/tcp (v6)                ALLOW       Anywhere (v6)\n"}, nil
		}
	case "frankenphp":
		if len(c.Args) > 0 && c.Args[0] == "version" {
			return executor.Result{Stdout: "FrankenPHP v1.13.5 PHP 8.5.12 Caddy v2.11.9 (dry-run)"}, nil
		}
	}
	return executor.Result{}, nil
}

// runServerRestore: the steps of wspanel-restore. The recovery key comes in
// WSPANEL_RECOVERY_KEY (64 hex digits), never on the command line.
// runPythonInstall: install.sh's --python, through the same op the panel uses.
func runPythonInstall(cfgPath, versions string) error {
	cfg, err := config.Load(cfgPath)
	if err != nil {
		return err
	}
	env := &ops.Env{Cfg: cfg, Exec: executor.NewReal(binaries(cfg), []string{"PATH=/usr/sbin:/usr/bin:/sbin:/bin", "LANG=C.UTF-8"}), FS: &fsx.FS{DryRun: cfg.DryRun}}
	for _, v := range strings.Split(versions, ",") {
		raw, _ := json.Marshal(map[string]string{"version": strings.TrimSpace(v)})
		out, err := ops.Registry()["python.install"].Handle(context.Background(), env, raw)
		if err != nil {
			return fmt.Errorf("Python %s: %w", v, err)
		}
		if m, ok := out.(map[string]any); ok && m["changed"] == true {
			fmt.Println("installed Python " + v)
		} else {
			fmt.Println("Python " + v + " is installed already")
		}
	}
	return nil
}

func runServerRestore(cfgPath, manifestOf, statePath, dataPath, backupsDir string) error {
	key, err := hex.DecodeString(strings.TrimSpace(os.Getenv("WSPANEL_RECOVERY_KEY")))
	if err != nil || len(key) != 32 {
		return errors.New("WSPANEL_RECOVERY_KEY must be the recovery key (64 hex digits, Zálohy mimo server → Klíč pro obnovu)")
	}
	if manifestOf != "" {
		man, err := ops.ReadServerBackupManifest(manifestOf, key)
		if err != nil {
			return err
		}
		if os.Getenv("WSPANEL_MANIFEST_FORMAT") == "shell" {
			// For the installer: one value per line, no JSON parser needed.
			fmt.Printf("VERSION=%s\nCREATED=%s\nHOST=%s\nSITES=%d\nMAIL=%d\nDATABASES=%d\n", man.Version, man.Created.Format(time.RFC3339), man.Host,
				len(man.Sites), len(man.MailDomains), len(man.Databases))
			for _, f := range man.Flags {
				fmt.Println("FLAG=" + f)
			}
			return nil
		}
		return json.NewEncoder(os.Stdout).Encode(man)
	}
	cfg, err := config.Load(cfgPath)
	if err != nil {
		return err
	}
	env := &ops.Env{Cfg: cfg, Exec: executor.NewReal(binaries(cfg), []string{"PATH=/usr/sbin:/usr/bin:/sbin:/bin", "LANG=C.UTF-8"}), FS: &fsx.FS{DryRun: cfg.DryRun}}
	ctx := context.Background()
	report := func(rep ops.RestoreReport) error {
		for _, r := range rep.Restored {
			fmt.Println("restored: " + r)
		}
		for _, p := range rep.Problems {
			fmt.Println("PROBLEM:  " + p)
		}
		return nil
	}
	if statePath != "" {
		_, rep, err := ops.RestoreServerState(ctx, env, statePath, key)
		_ = report(rep)
		return err
	}
	man, err := ops.ReadServerBackupManifest(dataPath, key)
	if err != nil {
		return err
	}
	src, err := ops.OpenBackupSource(ctx, env, backupsDir)
	if err != nil {
		return err
	}
	defer src.Close()
	rep := ops.RestoreServerData(ctx, env, man, src, func(f string, a ...any) { fmt.Printf("==> "+f+"\n", a...) })
	return report(rep)
}

// runRecoveryKey prints or imports the recovery key. Only root gets it: the
// panel asks for it nowhere (see ops.RecoveryKey).
func runRecoveryKey(cfgPath string, importing bool) error {
	if os.Geteuid() != 0 {
		return errors.New("the recovery key is root's: run this as root")
	}
	cfg, err := config.Load(cfgPath)
	if err != nil {
		return err
	}
	env := &ops.Env{Cfg: cfg, FS: &fsx.FS{DryRun: cfg.DryRun}}
	if !importing {
		k, err := ops.RecoveryKey(env)
		if err != nil {
			return err
		}
		fmt.Println(k)
		return nil
	}
	line, err := bufio.NewReader(os.Stdin).ReadString('\n')
	if err != nil && line == "" {
		return errors.New("no key on stdin")
	}
	if err := ops.ImportRecoveryKey(env, line); err != nil {
		return err
	}
	fmt.Println("recovery key imported: backups of that server verify and decrypt here")
	return nil
}

// mirrorCLI: what -mirror-* asked for.
type mirrorCLI struct {
	promote, force bool
	vip, vipIface  string // "off": remove the floating IP
}

// runMirrorCLI: the mirror from root's shell, for when no panel answers.
// Everything goes through the running agent (it owns the mirror's loop).
func runMirrorCLI(cfgPath string, want mirrorCLI) error {
	cfg, err := config.Load(cfgPath)
	if err != nil {
		return err
	}
	call := func(op string, params map[string]any) (map[string]any, error) {
		conn, err := net.Dial("unix", cfg.Socket)
		if err != nil {
			return nil, fmt.Errorf("the agent is not running: %w", err)
		}
		defer conn.Close()
		b, _ := json.Marshal(map[string]any{"op": op, "params": params})
		if _, err := conn.Write(append(b, '\n')); err != nil {
			return nil, err
		}
		line, err := bufio.NewReader(conn).ReadBytes('\n')
		if err != nil {
			return nil, err
		}
		var res struct {
			OK     bool           `json:"ok"`
			Output map[string]any `json:"output"`
			Error  *struct {
				Message string `json:"message"`
			} `json:"error"`
		}
		if err := json.Unmarshal(line, &res); err != nil {
			return nil, err
		}
		if !res.OK {
			msg := "failed"
			if res.Error != nil {
				msg = res.Error.Message
			}
			return nil, errors.New(msg)
		}
		return res.Output, nil
	}
	if want.vip != "" {
		if want.vip == "off" {
			out, err := call("mirror.vip_remove", nil)
			if err != nil {
				return err
			}
			if out["changed"] == true {
				fmt.Println("the floating IP is removed: this node let go of it (remove it on the other node too)")
			} else {
				fmt.Println("this node has no floating IP")
			}
			return nil
		}
		params := map[string]any{"address": want.vip}
		if want.vipIface != "" {
			params["interface"] = want.vipIface
		}
		out, err := call("mirror.vip_set", params)
		if err != nil {
			return err
		}
		if v, ok := out["vip"].(map[string]any); ok {
			held := "the primary takes it"
			if v["held"] == true {
				held = "this node holds it now"
			}
			fmt.Printf("floating IP %v on %v (%s); set the same address on the other node\n", v["address"], v["interface"], held)
		}
		return nil
	}
	st, err := call("mirror.status", nil)
	if err != nil {
		return err
	}
	if !want.promote {
		b, _ := json.MarshalIndent(st, "", "  ")
		fmt.Println(string(b))
		return nil
	}
	id, _ := st["node_id"].(string)
	params := map[string]any{"confirm": id}
	if want.force {
		params["allow_version_mismatch"], params["allow_unseeded"], params["allow_primary_up"] = true, true, true
	}
	out, err := call("mirror.promote", params)
	if err != nil {
		return err
	}
	job, _ := out["job_id"].(string)
	fmt.Println("promoting this node (job " + job + ")…")
	for {
		time.Sleep(2 * time.Second)
		s, err := call("job.status", map[string]any{"id": job})
		if err != nil {
			return err
		}
		switch s["status"] {
		case "done":
			b, _ := json.MarshalIndent(s["output"], "", "  ")
			fmt.Println("this node is the primary now:\n" + string(b))
			return nil
		case "failed":
			return fmt.Errorf("promotion failed: %v", s["error"])
		}
	}
}
