package ops

import (
	"context"
	"encoding/json"
	"fmt"
	"io"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"

	"wspanel/agent/internal/fsx"
	"wspanel/agent/internal/protocol"
)

// Precompression: a .br and a .gz beside each text file of a release's
// public/, made once (at the best levels) instead of compressing it again on
// every request. The web tier sends them as they are (nginx gzip_static and
// brotli_static, Caddy's precompressed). The edge compresses only with zstd
// and gzip: Brotli is a Caddy plugin, and the edge is the upstream build.
//
// The files are made as the site user, in the deploy's sandbox, so they are
// the user's to edit or delete like the rest of the release. A list of what
// the panel made (precompressManifest, in the release, outside public/) tells
// them apart from a build step's own .br / .gz, which are never touched.

const precompressManifest = ".wspanel-precompressed"

// brotliBin: Debian's brotli, installed on first use.
const brotliBin = "/usr/bin/brotli"

// precompressScript: $1 public dir, $2 make|remove, $3 the manifest, $4 1 when
// brotli is there. A compressed copy that saves less than 5 % is dropped. A
// copy gets its source's mtime, so "older than the source" means stale (a file
// edited over SFTP since) and it is made again. The last line counts.
const precompressScript = `set -u
pub=$1 mode=$2 manifest=$3 br=$4
declare -A old=() new=()
if [ -f "$manifest" ]; then
	while IFS= read -r f; do
		case "$f" in ''|/*|*..*) continue ;; esac
		old["$f"]=1
	done < "$manifest"
fi
made=0 kept=0 removed=0 orig=0 packed=0
if [ "$mode" = make ]; then
	while IFS= read -r -d '' path; do
		rel=${path#"$pub"/}
		size=$(stat -c %s -- "$path") || continue
		best=$size
		for ext in gz br; do
			[ "$ext" = br ] && [ "$br" != 1 ] && continue
			t="$path.$ext"
			if [ -e "$t" ] || [ -L "$t" ]; then
				# A build step's own copy: never ours to replace.
				[ -z "${old[$rel.$ext]:-}" ] && continue
				if [ ! "$t" -ot "$path" ] && [ ! -L "$t" ]; then
					new["$rel.$ext"]=1
					kept=$((kept+1))
					s=$(stat -c %s -- "$t") && [ "$s" -lt "$best" ] && best=$s
					continue
				fi
			fi
			tmp="$t.wsp-tmp"
			rm -f -- "$tmp"
			if [ "$ext" = gz ]; then
				gzip -9 -n -c -- "$path" > "$tmp" || { rm -f -- "$tmp"; continue; }
			else
				q=11
				[ "$size" -gt 2097152 ] && q=9
				brotli -q "$q" -c -- "$path" > "$tmp" || { rm -f -- "$tmp"; continue; }
			fi
			s=$(stat -c %s -- "$tmp")
			if [ "$s" -ge $((size * 95 / 100)) ]; then
				rm -f -- "$tmp"
				[ -n "${old[$rel.$ext]:-}" ] && rm -f -- "$t"
				continue
			fi
			touch -r "$path" -- "$tmp" && mv -f -- "$tmp" "$t" || { rm -f -- "$tmp"; continue; }
			new["$rel.$ext"]=1
			made=$((made+1))
			[ "$s" -lt "$best" ] && best=$s
		done
		if [ "$best" -lt "$size" ]; then
			orig=$((orig+size))
			packed=$((packed+best))
		fi
	done < <(find "$pub" -xdev -type f -size +1k -size -16M \
		-not -path '*/.*' \
		\( -iname '*.css' -o -iname '*.js' -o -iname '*.mjs' -o -iname '*.cjs' -o -iname '*.json' -o -iname '*.map' \
		-o -iname '*.svg' -o -iname '*.html' -o -iname '*.htm' -o -iname '*.xml' -o -iname '*.txt' -o -iname '*.csv' \
		-o -iname '*.wasm' -o -iname '*.ico' -o -iname '*.ttf' -o -iname '*.otf' -o -iname '*.eot' -o -iname '*.webmanifest' \) -print0)
fi
# Ours from before that are no longer made (source gone or not worth it), or all of them.
for f in "${!old[@]}"; do
	[ -n "${new[$f]:-}" ] && continue
	if [ -f "$pub/$f" ] && [ ! -L "$pub/$f" ]; then
		rm -f -- "$pub/$f" && removed=$((removed+1))
	fi
done
if [ "${#new[@]}" -gt 0 ]; then
	printf '%s\n' "${!new[@]}" > "$manifest.wsp-tmp" && mv -f -- "$manifest.wsp-tmp" "$manifest"
else
	rm -f -- "$manifest"
fi
echo "WSP made=$made kept=$kept removed=$removed orig=$orig packed=$packed"
`

var precompressStatsRe = regexp.MustCompile(`WSP made=(\d+) kept=(\d+) removed=(\d+) orig=(\d+) packed=(\d+)`)

type precompressStats struct {
	Made    int   `json:"made"`    // copies written now
	Kept    int   `json:"kept"`    // still up to date
	Removed int   `json:"removed"` // stale or no longer wanted
	Orig    int64 `json:"orig"`    // bytes of the files that have a smaller copy
	Packed  int64 `json:"packed"`  // bytes of their smallest copies
	Brotli  bool  `json:"brotli"`
}

// ensureBrotli installs Debian's brotli on first use; without it only .gz
// copies are made (an apt failure is not the deploy's).
func ensureBrotli(ctx context.Context, env *Env, log io.Writer) bool {
	if fsx.Exists(brotliBin) {
		return true
	}
	if env.Cfg.DryRun {
		return false
	}
	fmt.Fprintf(log, "installing brotli (Debian package) for the .br copies\n")
	if _, err := env.Exec.RunIO(ctx, nil, nil, "apt-get", "install", "-y", "-q", "-o", "DPkg::Lock::Timeout=300", "--no-install-recommends", "brotli"); err != nil {
		fmt.Fprintf(log, "brotli could not be installed (%v): .gz copies only\n", err)
		return false
	}
	return fsx.Exists(brotliBin)
}

// precompressRelease makes (or, with remove, takes away) the panel's
// compressed copies in a release's public/, as the site user.
func precompressRelease(ctx context.Context, env *Env, l siteLayout, release string, remove bool, log io.Writer) (precompressStats, error) {
	dir := filepath.Join(l.Home, "releases", release)
	pub := filepath.Join(dir, "public")
	var st precompressStats
	if !fsx.Exists(pub) {
		return st, nil
	}
	mode := "make"
	if remove {
		mode = "remove"
	} else {
		st.Brotli = ensureBrotli(ctx, env, log)
	}
	br := "0"
	if st.Brotli {
		br = "1"
	}
	var out strings.Builder
	args := append(sandboxRunArgs(env, l, dir, nil), "/bin/bash", "-c", precompressScript, "wsp-precompress", pub, mode, filepath.Join(dir, precompressManifest), br)
	if _, err := env.Exec.RunIO(ctx, nil, io.MultiWriter(&out, log), "systemd-run", args...); err != nil {
		return st, fmt.Errorf("precompression failed: %w", err)
	}
	if m := precompressStatsRe.FindStringSubmatch(out.String()); m != nil {
		st.Made, _ = strconv.Atoi(m[1])
		st.Kept, _ = strconv.Atoi(m[2])
		st.Removed, _ = strconv.Atoi(m[3])
		st.Orig, _ = strconv.ParseInt(m[4], 10, 64)
		st.Packed, _ = strconv.ParseInt(m[5], 10, 64)
	}
	return st, nil
}

// sitePrecompress (async): the current release's copies made again (files
// edited since get new ones) or, with remove, taken away. Classic sites
// only: their static files come from the web tier, which sends the copies.
func sitePrecompress(ctx context.Context, env *Env, raw json.RawMessage) (any, error) {
	var p struct {
		Domain string `json:"domain"`
		Remove bool   `json:"remove,omitempty"`
	}
	if err := decode(raw, &p); err != nil {
		return nil, err
	}
	st, l, err := loadSite(env, p.Domain)
	if err != nil {
		return nil, err
	}
	if st.Mode != "classic" {
		return nil, protocol.Invalid("precompression: classic sites only (the others serve their static files themselves)")
	}
	release, err := claimSite(p.Domain) // not beside a deploy, which makes its own
	if err != nil {
		return nil, err
	}
	defer release()
	rel, err := currentRelease(l)
	if err != nil {
		return nil, err
	}
	stats, err := precompressRelease(ctx, env, l, rel, p.Remove, io.Discard)
	if err != nil {
		return nil, err
	}
	// The copies inherit public/'s default ACL; set again in case the
	// release predates it (the web tier must read them).
	if !p.Remove {
		if err := grantWebAccess(ctx, env, l, rel); err != nil {
			return nil, err
		}
	}
	return map[string]any{"domain": p.Domain, "release": rel, "removed_all": p.Remove, "stats": stats}, nil
}

// humanBytes: 1.2 MB, 340 kB, 12 B.
func humanBytes(n int64) string {
	switch {
	case n >= 1<<20:
		return fmt.Sprintf("%.1f MB", float64(n)/(1<<20))
	case n >= 1<<10:
		return fmt.Sprintf("%.0f kB", float64(n)/(1<<10))
	default:
		return fmt.Sprintf("%d B", n)
	}
}
