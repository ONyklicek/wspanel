package ops

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"fmt"
	"os"
	"path/filepath"

	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/protocol"
)

// PHP past its end of life, for sites that cannot move yet. sury still builds
// it, but not everything here runs on it: PHP-FPM before 8.0 knows no separate
// status socket, what profiling and tracing put before a site's code needs
// PHP 8.0, and Debian's Composer needs 8.1.

// The official Composer, which runs from PHP 7.2 on (getcomposer.org).
const oldComposerVersion = "2.11.4"

var oldComposerSHA256 = "564e8ef1c09f08d3e3244b652e61379ee5153a8ea014debce0490ac9f81ec8de"

const debianComposer = "/usr/bin/composer"

// PHPBefore8 is for the pool's template too.
func (l siteLayout) PHPBefore8() bool {
	return l.Mode == "classic" && l.PHPVersion != "" && phpCompare(l.PHPVersion, "8.0") < 0
}

func needsOldComposer(version string) bool {
	return version != "" && phpCompare(version, "8.1") < 0
}

// composerFor: the Composer the site's PHP can run.
func composerFor(env *Env, l siteLayout) string {
	if l.Mode == "classic" && needsOldComposer(l.PHPVersion) {
		return env.Cfg.OldComposer
	}
	return debianComposer
}

// ensureComposer brings it when it is not there yet: with the PHP version, and
// before a deploy on a server restored from a backup.
func ensureComposer(ctx context.Context, env *Env, version string) error {
	if !needsOldComposer(version) || env.Cfg.DryRun {
		return nil
	}
	if b, err := os.ReadFile(env.Cfg.OldComposer); err == nil {
		if sum := sha256.Sum256(b); hex.EncodeToString(sum[:]) == oldComposerSHA256 {
			return nil
		}
	}
	path, err := downloadVerified(ctx, "https://getcomposer.org/download/"+oldComposerVersion+"/composer.phar", oldComposerSHA256, 20<<20)
	if err != nil {
		return fmt.Errorf("Composer %s: %w", oldComposerVersion, err)
	}
	defer os.Remove(path)
	b, err := os.ReadFile(path)
	if err != nil {
		return err
	}
	if err := env.FS.MkdirAll(filepath.Dir(env.Cfg.OldComposer), 0o755, fsx.Root); err != nil {
		return err
	}
	return env.FS.WriteFile(env.Cfg.OldComposer, b, 0o644, fsx.Root)
}

// notBeforePHP8 refuses what puts code of the panel before the site's.
func notBeforePHP8(l siteLayout, what string) error {
	if l.PHPBefore8() {
		return protocol.Conflict(what + " needs PHP 8.0 or newer, the site runs on PHP " + l.PHPVersion)
	}
	return nil
}
