#!/usr/bin/env bash
# Runs every host gate of OERManager and prints one line per gate.
# The working tree is not modified: the package is built in a temporary copy.
#
# Usage: .agents/skills/verify/scripts/host-gates.sh [output directory]
# Exit 0 when no gate fails, 1 when one does. SKIP is not a pass: report it.
set -u

root=$(git rev-parse --show-toplevel) || exit 2
cd "$root" || exit 2
out=${1:-$(mktemp -d)}
mkdir -p "$out"
out=$(cd "$out" && pwd)

[ -x vendor/bin/phpunit ] && [ -x vendor/bin/phpcs ] || {
    echo "vendor/ is missing or incomplete: run composer install first" >&2
    exit 2
}

# gate NAME COMMAND...: output to NAME.log, exit code to NAME.code
gate() {
    name=$1
    shift
    "$@" > "$out/$name.log" 2>&1 < /dev/null
    echo $? > "$out/$name.code"
}
skip() {
    echo "$2" > "$out/$1.log"
    echo skip > "$out/$1.code"
}
composer_q() {
    COMPOSER_ALLOW_SUPERUSER=1 composer --no-interaction "$@"
}

# The files a commit would hold: tracked plus new, without the ignored ones.
package() {
    copy="$out/package"
    [ ! -e "$copy" ] || { echo "$copy already exists: use a new output directory"; return 1; }
    mkdir -p "$copy"
    git ls-files -co --exclude-standard -z | while IFS= read -r -d '' file; do
        [ -e "$file" ] || [ -L "$file" ] || continue
        printf '%s\0' "$file"
    done | tar --null -T - -cf - | tar -xf - -C "$copy" || return 1
    cd "$copy" || return 1
    composer_q install --prefer-dist --no-dev || return 1
    COMPOSER_ALLOW_SUPERUSER=1 make package VERSION=0.0.1 || return 1
    tools/check-package.sh OERManager-0.0.1.zip 0.0.1
}

coverage() {
    php -d pcov.directory=. -d pcov.exclude='~/(vendor|test)/~' vendor/bin/phpunit \
        -c test/phpunit.xml --coverage-clover "$out/coverage.xml" || return 1
    php test/check-coverage.php "$out/coverage.xml" 90
}

gate lint make lint &
gate test-js make test-js &
gate composer-validate composer_q validate --strict &
gate composer-audit composer_q audit --locked &
gate platform-reqs composer_q check-platform-reqs &
gate package package &

# One PHPUnit process: with coverage when pcov is loaded, without it otherwise.
if php -m | grep -qi '^pcov$'; then
    gate test-coverage coverage &
else
    gate test make test &
    skip coverage "pcov is not loaded: CI enforces the 90 % threshold"
fi

if command -v msgattrib > /dev/null; then
    gate untranslated make check-untranslated &
else
    skip untranslated "gettext is not installed (msgattrib)"
fi
if command -v actionlint > /dev/null; then
    gate actionlint actionlint &
else
    skip actionlint "actionlint is not installed"
fi
wait

fail=0
for code in "$out"/*.code; do
    name=$(basename "$code" .code)
    case $(cat "$code") in
        0) printf 'PASS  %s\n' "$name" ;;
        skip) printf 'SKIP  %s: %s\n' "$name" "$(cat "$out/$name.log")" ;;
        *) printf 'FAIL  %s: see %s\n' "$name" "$out/$name.log"; fail=1 ;;
    esac
done
printf 'PHP %s; logs in %s\n' "$(php -r 'echo PHP_VERSION;')" "$out"
exit $fail
