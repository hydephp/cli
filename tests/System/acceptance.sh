#!/bin/sh

# Runtime acceptance test for the HydeCLI native executable.
#
# This script is the authoritative proof that the artifact works on a machine with no
# PHP, no Composer and no vendor directory. It is written in POSIX shell and needs
# only `sh` and `curl`, so it can run inside a container where PHP was never
# installed and where the PHP test suite therefore cannot run at all.
#
# Usage: tests/System/acceptance.sh /path/to/hyde-linux-x86_64 <expected-cli-version>

set -eu

HYDE="${1:-}"
EXPECTED_VERSION="${2:-}"

usage() {
    echo "Usage: $0 /path/to/hyde-executable <expected-cli-version>" >&2
    exit 2
}

if [ -z "$HYDE" ] || [ ! -x "$HYDE" ]; then
    usage
fi

# The expected version is supplied by the caller, which reads it out of the checked-out
# `app/Application.php`. It is never read back out of the executable under test: an
# artifact built from the wrong sources would then assert itself as correct, which
# is the one thing this check exists to catch. Hence required, not defaulted.
if [ -z "$EXPECTED_VERSION" ]; then
    usage
fi

# Almost every check runs the executable from inside a directory it just made, so a
# relative path — `builds/hyde-linux-x86_64`, as it would be typed — has to be resolved
# before the first one of those changes directory out from under it.
case "$HYDE" in
    /*) ;;
    *) HYDE="$(cd "$(dirname "$HYDE")" && pwd)/$(basename "$HYDE")" ;;
esac

WORK="$(mktemp -d)"
FAILURES=0
CHECKS=0

cleanup() {
    if [ -n "${SERVER_PID:-}" ]; then
        kill "$SERVER_PID" 2>/dev/null || true
    fi

    rm -rf "$WORK"
}

trap cleanup EXIT INT TERM

pass() {
    CHECKS=$((CHECKS + 1))
    echo "  ok    $1"
}

fail() {
    CHECKS=$((CHECKS + 1))
    FAILURES=$((FAILURES + 1))
    echo "  FAIL  $1"
    if [ -n "${2:-}" ]; then
        echo "        $2"
    fi
}

assert_contains() {
    # assert_contains <description> <haystack> <needle>
    case "$2" in
        *"$3"*) pass "$1" ;;
        *) fail "$1" "expected to contain: $3" ;;
    esac
}

assert_file_contains() {
    if [ ! -f "$2" ]; then
        fail "$1" "missing file: $2"
        return
    fi

    assert_contains "$1" "$(cat "$2")" "$3"
}

assert_missing() {
    if [ -e "$2" ]; then
        fail "$1" "unexpectedly exists: $2"
    else
        pass "$1"
    fi
}

echo "==> Environment"

if command -v php >/dev/null 2>&1; then
    fail "no PHP is installed" "found $(command -v php)"
else
    pass "no PHP is installed"
fi

if command -v composer >/dev/null 2>&1; then
    fail "no Composer is installed" "found $(command -v composer)"
else
    pass "no Composer is installed"
fi

echo "==> The executable runs"

if OUTPUT="$("$HYDE" --no-ansi 2>&1)"; then
    assert_contains "the executable runs" "$OUTPUT" "USAGE:"
else
    fail "the executable runs" "$OUTPUT"
fi

VERSION_OUTPUT="$("$HYDE" --version --no-ansi 2>&1)"
assert_contains "hyde --version works" "$VERSION_OUTPUT" "HydePHP"

echo "==> The bundled PHP runtime"

# The point of these checks is that they run on a host with no PHP: the interpreter
# they exercise can only be the one inside the executable.

PHP_VERSION_OUTPUT="$("$HYDE" php -v 2>&1)"
assert_contains "hyde php -v reports a PHP version" "$PHP_VERSION_OUTPUT" "PHP 8."
assert_contains "the runtime is the static build" "$PHP_VERSION_OUTPUT" "static-php-cli"

PHP_EVAL_OUTPUT="$("$HYDE" php -r 'echo "evaluated ", 1 + 1;' 2>&1)"
assert_contains "hyde php -r evaluates code" "$PHP_EVAL_OUTPUT" "evaluated 2"

printf '<?php echo "script ran in ", basename(getcwd());' > "$WORK/probe.php"

PHP_SCRIPT_OUTPUT="$(cd "$WORK" && "$HYDE" php probe.php 2>&1)"
assert_contains "hyde php runs a script relative to the working directory" "$PHP_SCRIPT_OUTPUT" "script ran in $(basename "$WORK")"

"$HYDE" php -r 'exit(3);' >/dev/null 2>&1 && PHP_STATUS=0 || PHP_STATUS=$?
if [ "$PHP_STATUS" -eq 3 ]; then
    pass "hyde php propagates the exit status"
else
    fail "hyde php propagates the exit status" "expected 3, got $PHP_STATUS"
fi

# The extensions the bundled Composer cannot work without, asked of the runtime that is
# actually inside this artifact. Without zip, Composer falls back to an `unzip` binary
# this machine has no reason to have; without session, every Hyde project it resolves
# is unresolvable. A build that lost either would otherwise still pass every check
# above, and fail on the first real install a user attempted.
"$HYDE" php -r 'exit(extension_loaded("zip") && extension_loaded("session") ? 0 : 1);' >/dev/null 2>&1 && EXT_STATUS=0 || EXT_STATUS=$?
if [ "$EXT_STATUS" -eq 0 ]; then
    pass "the runtime carries the extensions Composer needs"
else
    fail "the runtime carries the extensions Composer needs" "$("$HYDE" php -r 'echo "zip: ", var_export(extension_loaded("zip"), true), ", session: ", var_export(extension_loaded("session"), true);' 2>&1)"
fi

echo "==> The bundled Composer"

COMPOSER_VERSION_OUTPUT="$("$HYDE" composer --version --no-ansi 2>&1)"
assert_contains "hyde composer runs the bundled Composer" "$COMPOSER_VERSION_OUTPUT" "Composer version"

# A manifest with nothing in it: enough to prove Composer runs and writes an install,
# without making this suite depend on the network or on any package staying published.
INSTALL="$WORK/install"
mkdir -p "$INSTALL"
printf '{"name":"acme/empty","require":{}}' > "$INSTALL/composer.json"

INSTALL_OUTPUT="$(cd "$INSTALL" && "$HYDE" composer install --no-interaction --no-ansi 2>&1)" && INSTALL_STATUS=0 || INSTALL_STATUS=$?

if [ "$INSTALL_STATUS" -eq 0 ]; then
    pass "hyde composer install succeeds"
else
    fail "hyde composer install succeeds" "$INSTALL_OUTPUT"
fi

if [ -f "$INSTALL/vendor/autoload.php" ]; then
    pass "hyde composer install writes an autoloader"
else
    fail "hyde composer install writes an autoloader"
fi

# The bundled Composer is versioned with the executable, and is checksum-verified on
# every run: an update to the extracted copy would be repaired away by the next command.
"$HYDE" composer self-update --no-ansi >/dev/null 2>&1 && SELF_UPDATE_STATUS=0 || SELF_UPDATE_STATUS=$?

if [ "$SELF_UPDATE_STATUS" -eq 0 ]; then
    fail "hyde composer self-update is refused" "it reported success"
else
    pass "hyde composer self-update is refused"
fi

assert_contains "the refusal says what to do instead" "$("$HYDE" composer self-update --no-ansi 2>&1 || true)" "hyde self-update"

echo "==> Portable project"

SITE="$WORK/site"
mkdir -p "$SITE/_pages"
printf -- "---\ntitle: Test Page\n---\n\n# Hello Portable World\n" > "$SITE/_pages/index.md"

INFO_OUTPUT="$(cd "$SITE" && "$HYDE" info --no-ansi 2>&1)"
assert_contains "info reports a portable project" "$INFO_OUTPUT" "Project type: Portable"
assert_contains "info reports an embedded framework" "$INFO_OUTPUT" "(embedded)"
assert_contains "info reports a bundled runtime" "$INFO_OUTPUT" "(bundled)"

BUILD_OUTPUT="$(cd "$SITE" && "$HYDE" build --no-ansi 2>&1)"
assert_contains "a portable project builds" "$BUILD_OUTPUT" "Your static site has been built!"
assert_file_contains "the built page has the expected content" "$SITE/_site/index.html" "Hello Portable World"

assert_missing "building creates no vendor directory" "$SITE/vendor"
assert_missing "building creates no composer manifest" "$SITE/composer.json"

ROUTES_OUTPUT="$(cd "$SITE" && "$HYDE" route:list --no-ansi 2>&1)"
assert_contains "route:list works" "$ROUTES_OUTPUT" "_pages/index.md"

MAKE_OUTPUT="$(cd "$SITE" && "$HYDE" make:page About --no-ansi --no-interaction 2>&1)"
assert_contains "make:page works" "$MAKE_OUTPUT" "About"

if [ -f "$SITE/_pages/about.md" ]; then
    pass "make:page wrote the file"
else
    fail "make:page wrote the file"
fi

echo "==> HydePHP v2"

# The version constant is a claim about the code; the checks after it are the evidence.

FRAMEWORK="$(printf '%s\n' "$INFO_OUTPUT" | sed -n 's/^Framework:[[:space:]]*//p')"
case "$FRAMEWORK" in
    2.*) pass "info reports a 2.x framework" ;;
    *) fail "info reports a 2.x framework" "got: ${FRAMEWORK:-<empty>}" ;;
esac

# The whole of `info` names several versions, so the CLI's own is read off its own
# labelled line and compared exactly. Searching the whole output would let the
# embedded framework's version satisfy an assertion about the executable's.
CLI_VERSION="$(printf '%s\n' "$INFO_OUTPUT" | sed -n 's/^Hyde CLI:[[:space:]]*//p')"
if [ "$CLI_VERSION" = "$EXPECTED_VERSION" ]; then
    pass "info reports CLI $EXPECTED_VERSION"
else
    fail "info reports CLI $EXPECTED_VERSION" "got: ${CLI_VERSION:-<empty>}"
fi

LIST_OUTPUT="$(cd "$SITE" && "$HYDE" list --no-ansi 2>&1)"

assert_contains "the list separates the CLI's own commands" "$LIST_OUTPUT" "HydeCLI"
assert_contains "the list separates the project's commands" "$LIST_OUTPUT" "Hyde project"

if printf '%s' "$LIST_OUTPUT" | grep -q 'rebuild'; then
    pass "the v2 rebuild command is present"
else
    fail "the v2 rebuild command is present"
fi

printf -- '# Probe\n\n```php title="app/Model.php"\necho 1;\n```\n' > "$SITE/_pages/v2-probe.md"
printf 'stray\n' > "$SITE/_site/stray.txt"

(cd "$SITE" && "$HYDE" build --no-ansi >/dev/null 2>&1) || true

if [ -f "$SITE/_site/v2-probe.html" ] && ! grep -q 'hyde-code-block-label' "$SITE/_site/v2-probe.html"; then
    pass "a code block is not given a v3 label"
else
    fail "a code block is not given a v3 label"
fi

if [ -f "$SITE/_site/stray.txt" ]; then
    pass "non-html output files are kept"
else
    fail "non-html output files are kept"
fi

rm -f "$SITE/_pages/v2-probe.md"

echo "==> Configuration"

printf 'name: "Configured Site Name"\n' > "$SITE/hyde.yml"
printf '{{ config("hyde.name", "not-set") }}\n' > "$SITE/_pages/site-name.blade.php"

(cd "$SITE" && "$HYDE" build --no-ansi >/dev/null 2>&1) || true
assert_file_contains "hyde.yml configuration is honoured" "$SITE/_site/site-name.html" "Configured Site Name"

echo "==> Creating a project"

NEW="$WORK/workspace"
mkdir -p "$NEW"

NEW_OUTPUT="$(cd "$NEW" && "$HYDE" new my-site --portable --no-ansi --no-interaction 2>&1)"
assert_contains "hyde new --portable succeeds" "$NEW_OUTPUT" "Created a portable Hyde site"
assert_missing "the new project has no composer manifest" "$NEW/my-site/composer.json"
assert_missing "the new project has no vendor directory" "$NEW/my-site/vendor"

NEW_BUILD="$(cd "$NEW/my-site" && "$HYDE" build --no-ansi 2>&1)"
assert_contains "the new project builds immediately" "$NEW_BUILD" "Your static site has been built!"

echo "==> hyde new --composer with no Composer on the host"

# The command no longer needs a Composer on the machine: it runs the one inside the
# executable. What that Composer then resolves depends on the network and on what is
# published, so this checks which Composer was used rather than what it installed.
COMPOSER_OUTPUT="$(cd "$NEW" && "$HYDE" new composer-site --composer --no-ansi --no-interaction 2>&1)" || true

assert_contains "hyde new --composer uses the bundled Composer" "$COMPOSER_OUTPUT" "Using the Composer bundled with this executable"

case "$COMPOSER_OUTPUT" in
    *"Creating a Composer project requires Composer."*)
        fail "hyde new --composer no longer needs a Composer on the host" ;;
    *)
        pass "hyde new --composer no longer needs a Composer on the host" ;;
esac

echo "==> Project detection"

UNRELATED="$WORK/unrelated"
mkdir -p "$UNRELATED/_pages"
printf '# Unrelated\n' > "$UNRELATED/_pages/index.md"
printf '{"name":"acme/thing","description":"mentions hyde/framework","require":{"monolog/monolog":"^3.0"}}' > "$UNRELATED/composer.json"

UNRELATED_OUTPUT="$(cd "$UNRELATED" && "$HYDE" info --no-ansi 2>&1)"
assert_contains "an unrelated manifest stays portable" "$UNRELATED_OUTPUT" "Project type: Portable"

BROKEN="$WORK/broken"
mkdir -p "$BROKEN/_pages"
printf '# Broken\n' > "$BROKEN/_pages/index.md"
printf '{"name":"acme/site","require":{"hyde/framework":"^2.0"}}' > "$BROKEN/composer.json"

BROKEN_OUTPUT="$(cd "$BROKEN" && "$HYDE" build --no-ansi 2>&1)" && BROKEN_STATUS=0 || BROKEN_STATUS=$?

if [ "$BROKEN_STATUS" -eq 0 ]; then
    fail "a Composer project with no vendor fails" "it reported success"
else
    pass "a Composer project with no vendor fails"
fi

assert_contains "the failure names hyde composer install" "$BROKEN_OUTPUT" "hyde composer install"
assert_missing "nothing was built" "$BROKEN/_site"

# The command that repairs that project has to be answerable *in* it. It is handled
# before the project is detected at all, so the state that stops `hyde build` does
# not stop the command that fixes it.
BROKEN_COMPOSER_OUTPUT="$(cd "$BROKEN" && "$HYDE" composer --version --no-ansi 2>&1)"
assert_contains "hyde composer answers inside a project with no vendor" "$BROKEN_COMPOSER_OUTPUT" "Composer version"

echo "==> Serving"

PORT=8${$}
PORT=$((8000 + (PORT % 1000)))

(cd "$SITE" && "$HYDE" serve --host=127.0.0.1 --port="$PORT" --no-ansi > "$WORK/serve.log" 2>&1) &
SERVER_PID=$!

READY=0
i=0
while [ "$i" -lt 60 ]; do
    if curl -fsS -m 2 "http://127.0.0.1:$PORT/" > "$WORK/response.html" 2>/dev/null; then
        READY=1
        break
    fi

    i=$((i + 1))
    sleep 1
done

if [ "$READY" -eq 1 ]; then
    pass "hyde serve answers an HTTP request"
    assert_file_contains "the served page has the expected content" "$WORK/response.html" "Hello Portable World"

    if curl -fsS -m 5 "http://127.0.0.1:$PORT/dashboard" > "$WORK/dashboard.html" 2>/dev/null; then
        assert_file_contains "the realtime compiler dashboard is served" "$WORK/dashboard.html" "Dashboard"
    else
        fail "the realtime compiler dashboard is served"
    fi
else
    fail "hyde serve answers an HTTP request" "$(cat "$WORK/serve.log" 2>/dev/null || true)"
fi

echo
echo "==> $((CHECKS - FAILURES))/$CHECKS checks passed"

if [ "$FAILURES" -gt 0 ]; then
    exit 1
fi
