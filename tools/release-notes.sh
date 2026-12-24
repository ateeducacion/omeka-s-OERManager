#!/bin/sh
# Prints the CHANGELOG section of a version; fails if it is missing or still «Unreleased».
# Usage: tools/release-notes.sh X.Y.Z
set -eu
version=${1:?version}
file=$(dirname "$0")/../CHANGELOG.md

# Compared as plain text, never as a pattern.
heading=$(awk -v start="## [$version] - " 'index($0, start) == 1 { print; exit }' "$file")
if ! printf '%s\n' "$heading" | grep -Eq ' - [0-9]{4}-[0-9]{2}-[0-9]{2}$'; then
    echo "CHANGELOG.md has no dated section for $version (found: ${heading:-none})" >&2
    exit 1
fi
awk -v heading="$heading" '
    $0 == heading { on = 1; next }
    on && /^## / { exit }
    on { print }
' "$file"
