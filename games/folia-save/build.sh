#!/bin/sh
# Builds WSPanelSave.jar, which the agent carries, against a Folia server.
# Needs a JDK (21 or newer) and an unpacked Folia:
#   java -Dpaperclip.patchonly=true -jar folia.jar   (in an empty directory)
#   games/folia-save/build.sh <that directory>
# The same sources and JDK give the same jar, byte for byte.
set -eu
folia=$(cd "$1" && pwd)
cd "$(dirname "$0")"
out=$(mktemp -d)
trap 'rm -rf "$out"' EXIT
cp=$(find "$folia/versions" "$folia/libraries" -name '*.jar' | paste -sd: -)
javac --release 17 -nowarn -proc:none -cp "$cp" -d "$out" $(find src -name '*.java')
cp plugin.yml "$out/"
printf 'paperweight-mappings-namespace: mojang\n' > "$out.mf"
jar --create --file "${2:-../../agent/internal/ops/files/WSPanelSave.jar}" --manifest "$out.mf" --date 2026-01-01T00:00:00Z -C "$out" .
rm -f "$out.mf"
