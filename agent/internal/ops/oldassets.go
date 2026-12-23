package ops

import (
	"context"
	"path/filepath"
	"strconv"
)

// A visitor with a page open asks for the files that page named: the build
// before the last deploy. Hashed files of the previous release the new one
// does not have are therefore linked into it (hard links, no space of their
// own) and stay for a day after the deploy that replaced them.

const oldAssetsAge = 24 * 60 * 60 // seconds

// oldAssetsList (in the release, outside public/): "<unix time> <path>" of
// each file that came from an earlier build and since when.
const oldAssetsList = ".wspanel-old-assets"

// hashedAssetDirs: where a framework's build writes files whose name changes
// with their content. Nuxt's server knows only the files of its own build,
// so linking them would not make it serve them.
func hashedAssetDirs(framework string) []string {
	switch framework {
	case "laravel":
		return []string{"public/build/assets"}
	case "symfony":
		return []string{"public/assets", "public/build"}
	case "next":
		return []string{".next/static"}
	}
	return nil
}

const oldAssetsScript = `set -u
old=$1 new=$2 max=$3 list=$4; shift 4
now=$(date +%s); n=0
declare -A since
if [[ -f $old/$list && ! -L $old/$list ]]; then
  while read -r t f; do [[ $t =~ ^[0-9]+$ ]] && since[$f]=$t; done <"$old/$list"
fi
: >"$new/$list"
for d in "$@"; do
  [[ -d $old/$d && ! -L $old/$d && -d $new/$d && ! -L $new/$d ]] || continue
  while IFS= read -r -d '' f; do
    [[ -e $new/$f || $f == *$'\n'* ]] && continue
    t=${since[$f]:-$now}
    ((now - t < max)) || continue
    mkdir -p -- "$new/${f%/*}" && ln -- "$old/$f" "$new/$f" 2>/dev/null || continue
    printf '%s %s\n' "$t" "$f" >>"$new/$list"; n=$((n + 1))
  done < <(cd "$old" && find "$d" -type f -print0)
done
echo "$n files of earlier builds stay available for a day"
`

// keepOldAssets links the previous build's files into the release. A failure
// is logged: the release works without them.
func (d *deployment) keepOldAssets(ctx context.Context, previous string) {
	dirs := hashedAssetDirs(d.l.Framework)
	if len(dirs) == 0 || previous == "" || previous == "initial" || previous == d.release {
		return
	}
	d.logf("\n==> Files of the previous build\n")
	args := append(sandboxRunArgs(d.env, d.l, d.dir(), nil), "/bin/bash", "-c", oldAssetsScript, "wsp-old-assets",
		filepath.Join(d.l.Home, "releases", previous), d.dir(), strconv.Itoa(oldAssetsAge), oldAssetsList)
	if _, err := d.env.Exec.RunLog(ctx, d.log, "systemd-run", append(args, dirs...)...); err != nil {
		d.logf("keeping them failed: %v\n", err)
	}
}
