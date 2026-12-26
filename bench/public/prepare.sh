#!/usr/bin/env bash
# Usage: bench/public/prepare.sh [--update-locks] <work dir> [name...]
#
# Prepares the libraries of libraries.json (default: all) for verify.sh, at most four at a time. In <work dir>, which
# must be outside of this repository:
#   infection.phar      Infection 0.35.16, checked against its SHA-256
#   libraries/<name>/   the pinned commit with its dependencies installed and strain-bench.json5 (config.php)
#   prepare/<name>.txt  what happened; the last line is "ready" or "out: <reason>"
# A library is ready when its suite passes, with no mutant, in a container without network. The dependencies come from
# the library's own composer.lock or from locks/<name>.lock; --update-locks resolves the latter anew and stores it.
# Exit code: 0 when every library has a result, 1 when one has none, 2 for wrong usage. Needs docker, git, jq, curl.
set -euo pipefail

here="$(cd "$(dirname "$0")" && pwd)"
repo="$(cd "$here/../.." && pwd)"
phar_url=https://github.com/infection/infection/releases/download/0.35.16/infection.phar
phar_sha=151ebb47ad0d5b74529c35cc774d370e33f94496e337ba05f7e166452fdaa649
image=strain-bench-public

update=0
if [ "${1:-}" = --update-locks ]; then update=1; shift; fi
if [ $# -lt 1 ]; then sed -n '2p' "$0" | sed 's/^# //' >&2; exit 2; fi
mkdir -p "$1"
work="$(cd "$1" && pwd)"
shift
case "$work" in "$repo"|"$repo"/*) echo "The work directory must not be inside php-strain." >&2; exit 2;; esac
all="$(jq -r '.[].name' "$here/libraries.json")"
names="${*:-$all}"
for name in $names; do
    if ! grep -qx -- "$name" <<< "$all"; then echo "Unknown library: $name" >&2; exit 2; fi
done
mkdir -p "$work/libraries" "$work/prepare"

docker build -q -t strain-bench-public-base "$here" > /dev/null
docker build -q -t "$image" --build-arg BASE=strain-bench-public-base --build-arg PCOV=1 --build-arg XDEBUG=0 "$repo/bench" > /dev/null

if [ ! -f "$work/infection.phar" ]; then curl -fsSL -o "$work/infection.phar" "$phar_url"; fi
if [ "$(shasum -a 256 "$work/infection.phar" | cut -d' ' -f1)" != "$phar_sha" ]; then
    rm "$work/infection.phar"
    echo "infection.phar does not have the expected SHA-256; it was deleted." >&2
    exit 1
fi

field() { jq -r --arg name "$1" ".[] | select(.name == \$name) | $2" "$here/libraries.json"; }

# Runs in a subshell of its own: the last line it prints is the library's result.
prepare() {
    local name=$1 dir="$work/libraries/$1" commit env=() code composer=install
    commit="$(field "$name" .commit)"
    if [ ! -d "$dir/.git" ]; then git clone -q --no-checkout "https://github.com/$(field "$name" .repository).git" "$dir"; fi
    git -C "$dir" -c advice.detachedHead=false checkout -q "$commit"
    [ "$(git -C "$dir" rev-parse HEAD)" = "$commit" ]

    if [ "$(field "$name" .lock)" = ours ]; then
        if [ "$update" = 1 ]; then composer=update; else cp "$here/locks/$name.lock" "$dir/composer.lock"; fi
    fi
    # No scripts: php-matcher's install four more tools.
    docker run --rm -v "$dir":/library -w /library "$image" composer "$composer" --no-interaction --no-progress --no-scripts
    if [ "$composer" = update ]; then cp "$dir/composer.lock" "$here/locks/$name.lock"; fi
    echo "Configuration derived from: $(docker run --rm -v "$dir":/library -v "$repo":/strain:ro "$image" php /strain/bench/public/config.php /library)"

    while IFS= read -r pair; do if [ -n "$pair" ]; then env+=(-e "$pair"); fi; done \
        < <(field "$name" '.env | to_entries[] | "\(.key)=\(.value)"')
    code=0
    docker run --rm --network none ${env[@]+"${env[@]}"} -v "$dir":/library:ro "$image" \
        sh -c 'cp -a /library/. /project && cd /project && php vendor/bin/phpunit --no-coverage --colors=never' || code=$?
    if [ "$code" = 0 ]; then echo ready; else echo "out: suite exits with $code"; fi
}

running=0
for name in $names; do
    rm -f "$work/prepare/$name.txt"
    # A subshell of its own, so that set -e holds in the function whatever calls it.
    (set -e; prepare "$name") > "$work/prepare/$name.txt" 2>&1 &
    running=$((running + 1))
    if [ "$running" = 4 ]; then wait; running=0; fi
done
wait

failed=0
for name in $names; do
    last="$(tail -1 "$work/prepare/$name.txt")"
    case "$last" in
        ready|out:*) ;;
        *) last="no result, see $work/prepare/$name.txt"; failed=1;;
    esac
    printf '%-15s %s\n' "$name" "$last"
done
exit "$failed"
