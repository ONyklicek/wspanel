package ops

import (
	"context"
	"path/filepath"
	"slices"
	"strings"
)

// The deployed version in the site's env file (deployConfig.AppVersion). The
// file is shared by all releases, so whatever keeps or brings back another
// release puts that release's version back too. A Laravel release also has it
// in its own cached configuration.
const appVersionKey = "APP_VERSION"

// versionOf names what was deployed: the tag, otherwise the short commit (a
// branch says nothing about the version), otherwise the release.
func versionOf(ref, branch, commit, release string) string {
	if ref != "" && ref != branch && !fullCommitRe.MatchString(ref) && (commit == "" || !strings.HasPrefix(commit, ref)) {
		return ref
	}
	if len(commit) >= 7 {
		return commit[:7]
	}
	return release
}

// findVersion is versionOf for the fetched source: a branch other than the
// configured one is recognised by the clone being on it (a tag's is detached).
func (d *deployment) findVersion(ctx context.Context) string {
	ref := d.ref
	if ref != "" && d.artifact == "" {
		var head strings.Builder
		_, _ = d.env.Exec.RunIO(ctx, nil, &head, "setpriv", "--reuid="+d.l.User, "--regid="+primaryGroup(d.l.User), "--init-groups", "--reset-env", "--",
			"/usr/bin/git", "-c", "safe.directory="+d.dir(), "-C", d.dir(), "symbolic-ref", "--quiet", "--short", "HEAD")
		if strings.TrimSpace(head.String()) == ref {
			ref = ""
		}
	}
	return versionOf(ref, d.cfg.Branch, d.commit, d.release)
}

// releaseVersion is the version of a release deployed before; "" when the
// history does not have it.
func releaseVersion(env *Env, domain, branch, release string) string {
	h := loadHistory(env, domain)
	i := slices.IndexFunc(h, func(r deployRecord) bool { return r.ID == release })
	switch {
	case i < 0:
		return ""
	case h[i].Version != "":
		return h[i].Version
	}
	return versionOf(h[i].Ref, branch, h[i].Commit, h[i].ID)
}

// writeAppVersion puts the version into the site's env file (none: takes it
// out) and returns what puts the previous one back. The rest of the file is
// left as it is by then.
func writeAppVersion(ctx context.Context, env *Env, l siteLayout, version string) (restore func() error, err error) {
	nothing := func() error { return nil }
	path := envFilePath(l)
	if path == "" {
		return nothing, nil
	}
	content, err := readSiteFile(ctx, env, l, path)
	if err != nil {
		return nothing, err
	}
	before, had := parseDotenv(content)[appVersionKey]
	if had == (version != "") && before == version {
		return nothing, nil
	}
	out := removeEnvKeys(content, []string{appVersionKey})
	if version != "" {
		out = mergeEnvSection(content, []string{appVersionKey}, map[string]string{appVersionKey: version}, "Deployed version (written by WSPanel)")
	}
	if err := writeSiteFile(ctx, env, l, path, out); err != nil {
		return nothing, err
	}
	return func() error {
		_, err := writeAppVersion(context.WithoutCancel(ctx), env, l, before)
		return err
	}, nil
}

// setVersion gives the app the version being deployed.
func (d *deployment) setVersion(ctx context.Context) error {
	if !d.cfg.AppVersion {
		return nil
	}
	d.logf("\n==> %s=%s -> shared/%s\n", appVersionKey, d.version, filepath.Base(envFilePath(d.l)))
	var err error
	d.oldVersion, err = writeAppVersion(ctx, d.env, d.l, d.version)
	return err
}

// restoreVersion: the previous release stays (or is back) in service.
func (d *deployment) restoreVersion() {
	if d.oldVersion == nil {
		return
	}
	if err := d.oldVersion(); err != nil {
		d.logf("%s of the previous release: %v\n", appVersionKey, err)
	}
	d.oldVersion = nil
}
