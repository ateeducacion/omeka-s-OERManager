#!/bin/sh
# Checks a release ZIP made by `make package` (TASK-073): what production needs
# is inside, what it must not carry is not, and the bundled library loads.
# Extracts into a new temporary directory and leaves it there.
# Usage: tools/check-package.sh OERManager-1.0.0.zip 1.0.0
set -eu

zip=$1
version=$2
dir=$(mktemp -d)
unzip -q "$zip" -d "$dir"
root="$dir/OERManager"
fail=0

for path in Module.php LICENSE README.md config/module.ini config/module.config.php \
    src view asset language data/scripts/pdf-text.php vendor/autoload.php vendor/smalot/pdfparser; do
    [ -e "$root/$path" ] || { echo "MISSING: $path"; fail=1; }
done

# Development files. vendor/bin and phpunit mean Composer ran without --no-dev.
for path in test tools docs .github .agents .claude AGENTS.md CLAUDE.md Makefile docker-compose.yml \
    composer.lock vendor/bin vendor/phpunit vendor/squizlabs; do
    [ ! -e "$root/$path" ] || { echo "UNEXPECTED: $path"; ls -lA "$root/$path"; fail=1; }
done

grep -Eq "^version[[:space:]]*=[[:space:]]*\"$version\"" "$root/config/module.ini" \
    || { echo "WRONG VERSION in config/module.ini, expected $version"; fail=1; }

php -r 'require $argv[1]; exit(class_exists("Smalot\PdfParser\Parser") ? 0 : 1);' \
    "$root/vendor/autoload.php" || { echo "The bundled autoloader does not load pdfparser"; fail=1; }

[ "$fail" -eq 0 ] && echo "Package OK: $zip"
exit "$fail"
