// Package ops is the whitelist: the finite set of operations the agent knows.
// There is no "run command" operation and there never will be.
package ops

import (
	"bytes"
	"context"
	"embed"
	"encoding/json"
	"fmt"
	"os/user"
	"strconv"
	"sync"
	"text/template"

	"wspanel/agent/internal/config"
	"wspanel/agent/internal/executor"
	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/protocol"
)

//go:embed templates/*.tmpl
var templateFS embed.FS

var templates = template.Must(template.New("").Option("missingkey=error").ParseFS(templateFS, "templates/*.tmpl"))

// Env is what every operation gets to work with.
type Env struct {
	Cfg        config.Config
	Exec       executor.Executor
	FS         *fsx.FS
	ConfigPath string // to persist config changes (engine.install)
	// Mutate is the server's lock for mutating operations. Long async jobs
	// (deploys) are not mutating as a whole and take it only for the short
	// privileged part. Nil in tests.
	Mutate *sync.Mutex
}

type Handler func(ctx context.Context, env *Env, params json.RawMessage) (any, error)

type Op struct {
	Name     string
	Mutating bool // mutating ops are serialized
	Handle   Handler
	Async    bool // runs as a background job; the request returns a job id
}

// asyncOps are long-running (dumps, restores): they answer with a job id and
// the panel polls job.status.
var asyncOps = map[string]bool{"storage.move": true, "storage.prepare": true, "storage.attach": true, "storage.detach": true, "storage.format_part": true, "storage.drop_part": true, "storage.grow": true, "db.backup": true, "db.restore": true, "db.instance_create": true, "db.instance_update": true, "engine.install": true, "deploy.run": true, "server.backup": true,
	"php.extension": true, "php.extensions": true, "site.php_extensions": true, "site.observe": true, "php.extension_scope": true, "rabbitmq.install": true, "rabbitmq.uninstall": true, "cups.install": true, "cups.uninstall": true, "cups.discover": true, "cups.printer_add": true, "cups.driver_install": true, "meilisearch.install": true, "meilisearch.uninstall": true, "typesense.install": true, "typesense.uninstall": true, "pgvector.install": true, "pgvector.uninstall": true, "site.meilisearch": true, "opensearch.install": true, "opensearch.uninstall": true, "transfer.pull_files": true, "import.pull_files": true, "import.pull_db": true, "import.pull_kv": true, "transfer.pull_db": true, "transfer.pull_kv": true, "php.install": true, "php.remove": true, "node.install": true, "node.remove": true, "python.install": true, "python.upgrade": true, "site.backup": true, "site.restore": true, "site.restore_test": true, "disk.file_delete": true,
	"offsite.upload": true, "offsite.fetch": true, "site.set_group": true, "mail.install": true, "mail.uninstall": true, "xhprof.install": true, "xhprof.uninstall": true, "dns.install": true, "dns.uninstall": true, "python.remove": true, "sys.upgrade": true, "pkg.install": true, "pkg.remove": true, "game.create": true, "game.update": true, "game.backup": true, "game.restore": true, "game.plugin_install": true, "game.mod_install": true, "game.modpack_install": true, "site.app_install": true, "site.pack": true, "site.copy_shared": true, "db.copy": true, "site.import": true, "mail.filters.set": true, "fw.geoblock": true, "sys.vulnerabilities": true, "site.mount": true, "redis.install": true, "redis.uninstall": true, "kv.install": true, "kv.uninstall": true, "mirror.promote": true, "mirror.switchover": true,
	"kv.analyze": true, "site.precompress": true, "kv.bulk": true, "kv.export": true, "kv.import": true, "kv.migrate": true}

// Registry returns the whitelist.
func Registry() map[string]Op {
	list := []struct {
		Name     string
		Mutating bool
		Handle   Handler
	}{
		{"agent.ping", false, ping},
		{"server.backup", false, serverBackup}, // async; reads, takes no lock
		{"server.backups", false, serverBackups},
		{"site.create", true, siteCreate},
		{"site.delete", true, siteDelete},
		{"site.mirror", true, siteMirrorSet},
		{"site.switch_mode", true, siteSwitchMode},
		{"site.set_version", true, siteSetVersion},
		{"site.health", false, siteHealth},
		{"site.enable", true, siteEnable},
		{"site.disable", true, siteDisable},
		{"site.restart", true, siteRestart},
		{"site.processes", false, siteProcesses},
		{"site.logs", false, siteLogs},
		{"site.mail", true, siteMail},
		{"mail.status", false, mailStatus},
		{"mail.relay", true, mailRelay},
		{"mail.dkim", true, mailDKIM},
		{"mail.log", false, mailLog},
		{"dns.install", true, dnsInstall},
		{"dns.uninstall", true, dnsUninstall},
		{"dns.zones", false, dnsZones},
		{"dns.zone_create", true, dnsZoneCreate},
		{"dns.zone_delete", true, dnsZoneDelete},
		{"dns.records", false, dnsRecords},
		{"dns.record_set", true, dnsRecordSet},
		{"dns.secondary", true, dnsSecondarySet},
		{"dns.dnssec", true, dnsDNSSEC},
		{"ssh.set", true, sshSet},
		{"db.list", false, dbList},
		{"db.create", true, dbCreate},
		{"db.drop", true, dbDrop},
		{"db.password", true, dbPassword},
		{"db.backup", false, dbBackup},
		{"db.backups", false, dbBackups},
		{"backup.runs", false, backupRuns},
		{"db.backup_delete", true, dbBackupDelete},
		{"db.restore", false, dbRestore}, // async; claims only the database it writes (dbclaim.go)
		{"db.schedule", true, dbSchedule},
		{"db.access", true, dbAccess},
		{"db.server_status", false, dbServerStatus},
		{"db.instances", false, dbInstances},
		{"db.instance_create", true, dbInstanceCreate},
		{"db.instance_update", true, dbInstanceUpdate},
		{"db.instance_action", true, dbInstanceAction},
		{"db.instance_delete", true, dbInstanceDelete},
		{"site.php", true, sitePHP},
		{"site.edge", true, siteEdge},
		{"site.precompress", false, sitePrecompress}, // async; claims the site like a deploy
		{"site.compression", false, siteCompression},
		{"site.hook", true, siteHook},
		{"site.files", true, siteFiles},
		{"site.backup", false, siteBackup}, // async; holds the site, not the global lock
		{"site.backups", false, siteBackups},
		{"site.backup_delete", true, siteBackupDelete},
		{"site.restore_test", false, siteRestoreTest}, // async; changes nothing of the site
		{"site.backup_schedule", true, siteBackupSchedule},
		{"site.restore", false, siteRestore}, // async; locks Mutate only to switch
		{"offsite.get", false, offsiteGet},
		{"offsite.set", true, offsiteSet},
		{"offsite.list", false, offsiteList},
		{"offsite.upload", false, offsiteUpload},
		{"offsite.fetch", false, offsiteFetch},
		{"php.status", false, phpStatus},
		{"php.extension", true, phpExtension},
		{"php.extensions", true, phpExtensions},
		{"site.php_extensions", true, sitePHPExtensions},
		{"site.isolation", true, siteIsolation},
		{"cups.install", true, cupsInstall},
		{"cups.uninstall", true, cupsUninstall},
		{"cups.status", false, cupsStatus},
		{"cups.printers", false, cupsPrinters},
		{"cups.discover", false, cupsDiscover},
		{"cups.drivers", false, cupsDrivers},
		{"cups.driver_install", true, cupsDriverInstall},
		{"cups.printer_add", true, cupsPrinterAdd},
		{"cups.printer_update", true, cupsPrinterUpdate},
		{"cups.printer_state", true, cupsPrinterState},
		{"cups.printer_remove", true, cupsPrinterRemove},
		{"cups.printer_test", true, cupsPrinterTest},
		{"cups.jobs", false, cupsJobs},
		{"cups.job", true, cupsJobAction},
		{"cups.sharing", true, cupsSharing},
		{"site.printing", true, sitePrinting},
		{"rabbitmq.install", true, rabbitInstall},
		{"rabbitmq.uninstall", true, rabbitUninstall},
		{"site.rabbitmq", true, siteRabbitMQ},
		{"site.rabbitmq_status", false, siteRabbitStatus},
		{"rabbitmq.status", false, rabbitStatus},
		{"meilisearch.install", true, meiliInstall},
		{"meilisearch.uninstall", true, meiliUninstall},
		{"meilisearch.status", false, meiliStatus},
		{"site.meilisearch", true, siteMeilisearch},
		{"site.meilisearch_status", false, siteMeiliStatus},
		{"typesense.install", true, typesenseInstall},
		{"pgvector.install", true, pgvectorInstall},
		{"pgvector.uninstall", true, pgvectorUninstall},
		{"pgvector.status", false, pgvectorStatus},
		{"db.pgvector", true, dbPgvector},
		{"typesense.uninstall", true, typesenseUninstall},
		{"typesense.status", false, typesenseStatus},
		{"site.typesense", true, siteTypesense},
		{"site.typesense_status", false, siteTypesenseStatus},
		{"import.key", true, importKeyOp},
		{"import.probe", true, importProbe},
		{"import.probe_site", false, importProbeSite},
		{"import.pull_files", false, importPullFiles}, // async; claims the site
		{"import.pull_db", false, importPullDB},       // async
		{"import.pull_kv", false, importPullKV},       // async
		{"import.fix_config", false, importFixConfig},
		{"import.forget", true, importForget},
		{"takeover.status", false, takeoverStatus},
		{"takeover.stop_old", true, takeoverStopOld},
		{"takeover.start_old", true, takeoverStartOld},
		{"takeover.switch", true, takeoverSwitch},
		{"takeover.rollback", true, takeoverRollback},
		{"takeover.finish", true, takeoverFinish},
		{"takeover.check", false, takeoverCheck},
		{"transfer.status", false, transferStatus},
		{"transfer.offer", true, transferOfferOp},
		{"transfer.revoke", true, transferRevoke},
		{"transfer.connect", true, transferConnect},
		{"transfer.disconnect", true, transferDisconnect},
		{"transfer.hello", false, transferHelloOp},
		{"transfer.sites", false, transferSites},
		{"transfer.export", false, transferExportOp},
		{"transfer.pull_files", false, transferPullFiles}, // async; claims the site
		{"transfer.pull_db", false, transferPullDB},       // async
		{"transfer.pull_kv", false, transferPullKV},       // async
		{"transfer.source_control", false, transferSourceControl},
		{"opensearch.install", true, opensearchInstall},
		{"opensearch.uninstall", true, opensearchUninstall},
		{"opensearch.status", false, opensearchStatus},
		{"site.opensearch", true, siteOpenSearch},
		{"site.opensearch_status", false, siteOpenSearchStatus},
		{"php.extension_scope", true, phpExtensionScope},
		{"php.site_extensions", false, phpSiteExtensions},
		{"mssql.test", false, mssqlTest},
		{"php.install", true, phpInstall},
		{"php.remove", true, phpRemove},
		{"node.install", true, nodeInstall},
		{"node.remove", true, nodeRemove},
		{"python.install", true, pythonInstall},
		{"python.upgrade", true, pythonUpgrade},
		{"python.remove", true, pythonRemove},
		{"site.python_app", true, sitePythonApp},
		{"db.root_password", true, dbRootPassword},
		{"db.remote", true, dbRemote},
		{"engine.install", true, engineInstall},
		{"ssl.status", false, sslStatus},
		{"ssl.check", false, sslCheck},
		{"ssl.root_ca", false, sslRootCA},
		{"site.tls", true, siteTLS},
		{"sys.resources", false, sysResources},
		{"sys.metrics", false, sysMetrics},
		{"sys.unit_memory", false, sysUnitMemory},
		{"sys.site_disk", false, sysSiteDisk},
		{"cron.list", false, cronList},
		{"cron.add", true, cronAdd},
		{"cron.edit", true, cronEdit},
		{"cron.remove", true, cronRemove},
		{"deploy.config", true, deployConfigure},
		{"deploy.key", true, deployKey},
		{"deploy.run", false, deployRun}, // async; locks Mutate only to activate
		{"deploy.log", false, deployLog},
		{"deploy.history", false, deployHistory},
		{"deploy.rollback", true, deployRollback},
		{"deploy.remote_ref", false, deployRemoteRef},
		{"panel.access", true, panelAccess},
		{"panel.public_address", true, panelPublicAddress},
		{"smb.browse", false, smbBrowse},
		{"disk.browse", false, diskBrowse},
		{"disk.files", false, diskFiles},
		{"disk.file_delete", false, diskFileDelete}, // async: a folder may hold millions of files
		{"disk.files_write", true, diskFilesWrite},
		{"env.get", false, envGet},
		{"env.set", true, envSet},
		{"env.vars", false, envVars},
		{"env.vars_set", true, envVarsSet},
		{"env.refs", false, envRefsGet},
		{"env.shared_list", false, envSharedList},
		{"env.shared_set", true, envSharedSet},
		{"env.shared_remove", true, envSharedRemove},
		{"site.composer_auth", false, composerAuthList},
		{"site.composer_auth_set", true, composerAuthSet},
		{"site.quick_commands", false, siteQuickCommands},
		{"site.exec", true, siteExec},
		{"site.exec_output", false, siteExecOutput},
		{"audit.tail", false, auditTail},
		{"site.opcache", true, siteOpcache},
		{"site.limits", true, siteLimits},
		{"site.set_group", true, siteSetGroup},
		{"client.create", true, clientCreate},
		{"client.delete", true, clientDelete},
		{"client.quota", true, clientQuota},
		{"site.directives", true, siteDirectives},
		{"mail.install", true, mailInstall},
		{"mail.uninstall", true, mailUninstall},
		{"mail.hosting", false, mailHostingStatus},
		{"mail.domain.set", true, mailDomainSet},
		{"mail.mailbox.set", true, mailMailboxSet},
		{"mail.mailbox.delete", true, mailMailboxDelete},
		{"mail.alias.set", true, mailAliasSet},
		{"mail.usage", false, mailUsage},
		{"mail.autoreply", true, mailAutoreply},
		{"mail.forward.set", true, mailForwardSet},
		{"mail.mailbox.external", true, mailMailboxExternal},
		{"mail.external.test", false, mailExternalTest},
		{"mail.fetch.status", false, mailFetchStatus},
		{"mail.limits.set", true, mailLimitsSet},
		{"mail.filters.set", true, mailFiltersSet},
		{"site.mounts", false, siteMountsList},
		{"site.mount", true, siteMountChange},
		{"mail.mailbox.password", true, mailMailboxPassword},
		{"mail.certs", true, mailCerts},
		{"mail.webmail.login", false, mailWebmailLogin},
		{"mail.queue", true, mailQueue},
		{"site.xhprof", true, siteXhprof},
		{"site.debug", false, siteDebug},
		{"site.errors", false, siteErrors},
		{"site.traffic_window", false, siteTrafficWindow},
		{"site.profiles", false, siteProfiles},
		{"site.traces", false, siteTraces},
		{"site.debug_set", true, siteDebugSet},
		{"site.observe", true, siteObserve},
		{"db.slowlog", false, dbSlowlogStatus},
		{"db.slowlog_set", true, dbSlowlogSet},
		{"db.slow_queries", false, dbSlowQueries},
		{"xhprof.install", true, xhprofInstall},
		{"xhprof.uninstall", true, xhprofUninstall},
		{"xhprof.status", false, xhprofStatus},
		{"site.traffic", true, siteTraffic},
		{"site.app_install", true, siteAppInstall},
		{"site.pack", true, sitePack},
		{"site.copy_shared", true, siteCopyShared},
		{"db.link", true, dbLinkCreate},
		{"db.unlink", true, dbLinkDelete},
		{"db.links", false, dbLinkList},
		{"db.copy", false, dbCopy}, // async; claims only the database it writes (dbclaim.go)
		{"site.import_scan", false, siteImportScan},
		{"site.import", true, siteImport},
		{"sys.updates", false, sysUpdates},
		{"sys.upgrade", true, sysUpgrade},
		{"sys.upgrade_log", false, sysUpgradeLog},
		{"sys.auto_updates", true, sysAutoUpdates},
		{"sys.auto_reboot", true, sysAutoReboot},
		{"sys.reboot", true, sysReboot},
		{"sys.settings", false, sysSettings},
		{"sys.hostname", true, sysHostname},
		{"sys.timezone", true, sysTimezone},
		{"sys.ntp", true, sysNTP},
		{"sys.swap", true, sysSwap},
		{"sys.disk_usage", false, sysDiskUsage},
		{"sys.disks", false, sysDisks},
		{"storage.status", false, storageStatus},
		{"storage.move", false, storageMove},              // async; holds the backups only to switch (backuproom.go)
		{"storage.prepare", false, storagePrepare},        // async; formats a whole disk, divided when asked to
		{"storage.attach", false, storageAttach},          // async; mounts a disk that holds data as it is
		{"storage.detach", false, storageDetach},          // async; unmounts a disk nothing needs, for good
		{"storage.format_part", false, storageFormatPart}, // async; one partition nothing uses
		{"storage.drop_part", false, storageDropPart},     // async; deletes one, for the one before it to grow
		{"storage.grow", false, storageGrow},              // async; a filesystem into the unused room behind it
		{"storage.rescan", false, storageRescan},
		{"sys.network", false, sysNetwork},
		{"sys.address", false, sysAddress},
		{"sys.set_address", true, sysSetAddress},
		{"sys.confirm_address", true, sysConfirmAddress},
		{"sys.processes", false, sysProcesses},
		{"sys.kill", true, sysKill},
		{"sys.updating", false, sysUpdating},
		{"sys.boot", false, sysBoot},
		{"sys.ssh_logins", false, sysSSHLogins},
		{"sys.ssh_sessions", false, sysSSHSessions},
		{"sys.ssh_end", true, sysSSHEnd},
		{"pkg.list", false, pkgList},
		{"pkg.search", false, pkgSearch},
		{"pkg.preview", false, pkgPreview},
		{"pkg.install", true, pkgInstall},
		{"pkg.remove", true, pkgRemove},
		{"pkg.hold", true, pkgHold},
		{"panel.upgrade", true, panelUpgrade},
		{"panel.upgrade_status", false, panelUpgradeStatus},
		{"games.catalog", false, gameCatalog},
		{"games.packages", false, gamePackages},
		{"games.package_install", true, gamePackageInstall},
		{"games.package_upload", true, gamePackageUpload},
		{"games.package_remove", true, gamePackageRemove},
		{"game.list", false, gameList},
		{"game.status", false, gameStatus},
		{"game.logs", false, gameLogs},
		{"game.crashes", false, gameCrashes},
		{"game.backups", false, gameBackups},
		{"game.create", false, gameCreate}, // async; locks Mutate only for the privileged steps
		{"game.options", false, gameOptions},
		{"game.set_options", true, gameSetOptions},
		{"game.ports", false, gamePorts},
		{"game.set_ports", true, gameSetPorts},
		{"game.action", true, gameAction},
		{"game.resources", false, gameResources},
		{"game.set_resources", true, gameSetResources},
		{"game.command", true, gameCommand},
		{"game.settings", true, gameSettings},
		{"game.update", false, gameUpdate}, // async; locks Mutate only for the privileged steps
		{"game.backup", true, gameBackup},
		{"game.restore", true, gameRestore},
		{"game.delete", true, gameDelete},
		{"game.files", true, gameFiles},
		{"game.sftp", true, gameSFTP},
		{"game.properties", false, gameProperties},
		{"game.set_properties", true, gameSetProperties},
		{"game.player_lists", false, gamePlayerLists},
		{"game.player_action", true, gamePlayerAction},
		{"game.plugin_search", false, gamePluginSearch},
		{"game.plugins", false, gamePlugins},
		{"game.plugin_install", true, gamePluginInstall},
		{"game.plugin_remove", true, gamePluginRemove},
		{"game.factorio_settings", false, gameFactorioSettings},
		{"game.factorio_set_settings", true, gameFactorioSetSettings},
		{"game.mod_search", false, gameModSearch},
		{"game.mods", false, gameMods},
		{"game.mod_install", true, gameModInstall},
		{"game.mod_remove", true, gameModRemove},
		{"game.modpack_search", false, gameModpackSearch},
		{"game.modpack_install", false, gameModpackInstall}, // async; locks Mutate only to stop and start
		{"fail2ban.status", false, fail2banStatus},
		{"fail2ban.unban", true, fail2banUnban},
		{"mail.spam.set", true, mailSpamSet},
		{"site.credentials", false, siteCredentials},
		{"valkey.set", true, valkeySet},
		{"valkey.status", false, valkeyStatus},
		{"valkey.flush", true, valkeyFlush},
		{"valkey.restart", true, valkeyRestart},
		// The key browser (kvbrowse.go, kvbulk.go): the site's own server only, no global lock.
		{"kv.info", false, kvInfo},
		{"kv.scan", false, kvScan},
		{"kv.key", false, kvKey},
		{"kv.edit", false, kvEdit},
		{"kv.exec", false, kvExec},
		{"kv.slowlog", false, kvSlowlog},
		{"kv.analyze", false, kvAnalyze}, // async
		{"kv.bulk", false, kvBulk},       // async
		{"kv.export", false, kvExport},   // async
		{"kv.import", false, kvImport},   // async
		{"kv.migrate", false, kvMigrate}, // async
		{"redis.install", true, redisInstall},
		{"redis.uninstall", true, redisUninstall},
		{"redis.status", false, redisStatus},
		{"kv.install", true, kvInstall},
		{"kv.uninstall", true, kvUninstall},
		{"kv.status", false, kvStatus},
		{"mirror.status", false, mirrorStatusOp},
		{"mirror.init", true, mirrorInit},
		{"mirror.pairing_code", true, mirrorPairingCode},
		{"mirror.join", true, mirrorJoin},
		{"mirror.settings", true, mirrorSettings},
		{"mirror.unpair", true, mirrorUnpair},
		{"mirror.promote", false, mirrorPromote},       // async; coordinates through the mirror's own state
		{"mirror.switchover", false, mirrorSwitchover}, // async, likewise
		{"mirror.unfence", true, mirrorUnfence},
		{"mirror.rejoin", true, mirrorRejoin},
		{"mirror.sync_now", false, mirrorSyncNow},
		{"mirror.windns_set", true, mirrorWinDNSSet},
		{"mirror.windns_trust", true, mirrorWinDNSTrust},
		{"mirror.windns_test", false, mirrorWinDNSTest},
		{"mirror.windns_remove", true, mirrorWinDNSRemove},
		{"mirror.vip_set", true, mirrorVIPSet},
		{"mirror.vip_remove", true, mirrorVIPRemove},
		{"mirror.interfaces", false, mirrorInterfaces},
		{"service.status", false, serviceStatus},
		{"service.start", true, serviceStart},
		{"service.stop", true, serviceStop},
		{"service.reload", true, serviceReload},
		{"service.restart", true, serviceRestart},
		{"service.reset", true, serviceReset},
		{"worker.create", true, workerCreate},
		{"worker.set", true, workerSet},
		{"worker.list", false, workerList},
		{"worker.delete", true, workerDelete},
		{"fw.list", false, fwList},
		{"fw.port", false, fwPort},
		{"fw.allow", true, fwAllow},
		{"fw.deny", true, fwDeny},
		{"fw.delete", true, fwDelete},
		{"fw.geoblock", true, fwGeoblock},
		{"shield.status", false, shieldStatus},
		{"sys.vulnerabilities", false, sysVulnerabilities},
		{"shield.set", true, shieldSet},
		{"shield.strict", true, shieldStrict},
		{"shield.unblock", true, shieldUnblock},
		{"sys.log", false, sysLog},
		{"config.validate", false, configValidate},
		{"sys.services", false, sysServices},
		{"sys.versions", false, sysVersions},
		{"runtime.inventory", false, runtimeInventory},
	}
	m := make(map[string]Op, len(list))
	for _, o := range list {
		if backupOps[o.Name] {
			o.Handle = usingBackups(o.Name, o.Handle)
		}
		m[o.Name] = Op{Name: o.Name, Mutating: o.Mutating, Handle: o.Handle, Async: asyncOps[o.Name]}
	}
	return m
}

// decode parses params strictly: unknown fields are rejected.
func decode(raw json.RawMessage, v any) error {
	if len(raw) == 0 {
		raw = []byte("{}")
	}
	dec := json.NewDecoder(bytes.NewReader(raw))
	dec.DisallowUnknownFields()
	if err := dec.Decode(v); err != nil {
		return protocol.Invalid("params: " + err.Error())
	}
	return nil
}

func render(name string, data any) ([]byte, error) {
	var buf bytes.Buffer
	if err := templates.ExecuteTemplate(&buf, name, data); err != nil {
		return nil, fmt.Errorf("render %s: %w", name, err)
	}
	return buf.Bytes(), nil
}

// lookupOwner resolves a user's uid/gid. In dry-run, unknown users map to -1.
func lookupOwner(env *Env, name string) (fsx.Owner, error) {
	u, err := user.Lookup(name)
	if err != nil {
		if env.Cfg.DryRun {
			return fsx.Owner{UID: -1, GID: -1}, nil
		}
		return fsx.Owner{}, err
	}
	uid, _ := strconv.Atoi(u.Uid)
	gid, _ := strconv.Atoi(u.Gid)
	return fsx.Owner{UID: uid, GID: gid}, nil
}

func ping(context.Context, *Env, json.RawMessage) (any, error) {
	return map[string]string{"pong": "ok"}, nil
}

// undo collects compensating actions run in reverse order when an op fails halfway.
type undo []func()

func (u *undo) add(f func()) { *u = append(*u, f) }
func (u undo) run() {
	for i := len(u) - 1; i >= 0; i-- {
		u[i]()
	}
}
