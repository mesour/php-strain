#!/usr/bin/env bash
# Usage: bench/public/verify.sh [--repeat] <work dir> <name>
#
# Runs Infection and php-strain once on a library prepared by prepare.sh, with 4 processes each (see VERIFY_THREADS),
# one after the other,
# and compares their reports with bench/compare.php. No times are reported: this is about the mutants' states.
# Every tool runs in a new container without network, on a copy of the library that is thrown away with it.
#
# --repeat, after a comparison: runs both tools again on the source files with mutants whose states differ, into
# <results>/repeat, and writes <results>/differences.tsv (differences.php), which tells the differences that repeat
# from those that do not.
#
# Environment:
#   TOOLS           "infection strain" (default) or one of them; with strain alone, Infection's stored report is used
#   VERIFY_TIMEOUT  seconds after which a tool is stopped (default 7200)
#   VERIFY_THREADS  processes of each tool (default 4). A mutant that loops can take the whole memory_limit of 512M, in
#                   every process at once: with more of them, raise VERIFY_MEMORY too
#   VERIFY_MEMORY   memory of a tool's container (default 3500m), so that a run cannot starve the other containers
#   VERIFY_STRAIN_ARGS  more php-strain options, e.g. --check-warm
#   VERIFY_FILTER   comma-separated paths, given to both tools as --filter (default: every source file)
#   VERIFY_OUT      where the results go (default <work dir>/results/<name>)
#
# Results: <tool>.json, <tool>.log and <tool>.exit of each tool, php-strain's manifest.json and fallback.json,
# commit.txt (php-strain's commit) and compare.txt, which exists only when both tools ended with 0 and wrote a report.
# Exit code: 0 compared, 1 a tool failed or was stopped, 2 wrong usage. Needs docker, git, jq.
set -euo pipefail

here="$(cd "$(dirname "$0")" && pwd)"
repo="$(cd "$here/../.." && pwd)"
image=strain-bench-public

repeat=0
if [ "${1:-}" = --repeat ]; then repeat=1; shift; fi
if [ $# -ne 2 ]; then sed -n '2p' "$0" | sed 's/^# //' >&2; exit 2; fi
work="$(cd "$1" && pwd)"
name=$2
library="$work/libraries/$name"
tools="${TOOLS:-infection strain}"
limit="${VERIFY_TIMEOUT:-7200}"
filter="${VERIFY_FILTER:-}"
threads="${VERIFY_THREADS:-4}"
out="${VERIFY_OUT:-$work/results/$name}"

for tool in $tools; do
    case "$tool" in infection|strain) ;; *) echo "Unknown tool: $tool" >&2; exit 2;; esac
done
if [ ! -f "$library/strain-bench.json5" ] || [ "$(tail -1 "$work/prepare/$name.txt" 2>/dev/null)" != ready ]; then
    echo "$name is not ready; see $work/prepare/$name.txt" >&2
    exit 2
fi
if [ -n "$(git -C "$repo" status --porcelain src bin composer.lock)" ]; then
    echo "php-strain has uncommitted changes in src, bin or composer.lock: the results would belong to no commit." >&2
    exit 2
fi
mkdir -p "$out"
out="$(cd "$out" && pwd)"

differences() {
    docker run --rm --network none -v "$repo":/strain:ro -v "$out":/out:ro "$image" php /strain/bench/public/differences.php "$@"
}
if [ "$repeat" = 1 ]; then
    files="$(differences --files /out/compare.txt)"
    second=()
    if [ -n "$files" ]; then
        TOOLS="infection strain" VERIFY_FILTER="$files" VERIFY_OUT="$out/repeat" "$here/verify.sh" "$work" "$name"
        second=(/out/repeat/compare.txt)
    fi
    differences /out/compare.txt ${second[@]+"${second[@]}"} > "$out/differences.tmp"
    mv "$out/differences.tmp" "$out/differences.tsv"
    echo "$name: $(($(wc -l < "$out/differences.tsv") - 1)) differences, stable: $(grep -c 'stable$' "$out/differences.tsv" || true), changed: $(grep -c 'changed$' "$out/differences.tsv" || true)"
    exit 0
fi

env=()
while IFS= read -r pair; do if [ -n "$pair" ]; then env+=(-e "$pair"); fi; done \
    < <(jq -r --arg name "$name" '.[] | select(.name == $name) | .env | to_entries[] | "\(.key)=\(.value)"' "$here/libraries.json")

container="strain-verify-$name-$$"
trap 'docker rm -f "$container" > /dev/null 2>&1 || true' EXIT
trap 'exit 1' INT TERM # at once: the containers run in the background, as bash waits for a foreground command first

# Infection's own process gets more memory (libphonenumber's report did not fit in 1536M); the processes that run tests
# keep the ini file's limit in both tools. /work is on disk: Infection's coverage of a large suite would fill the memory.
inner='mkdir /work && cp -a /library/. /project && cd /project || exit 1
filter=(); if [ -n "$FILTER" ]; then filter=("--filter=$FILTER"); fi
if [ "$TOOL" = infection ]; then
    timeout --kill-after=30 "$LIMIT" php -d memory_limit=3000M /infection.phar --configuration=strain-bench.json5 --threads=$THREADS --no-progress \
        --no-interaction --logger-json=/out/infection.json --with-uncovered \
        --initial-tests-php-options="-d pcov.enabled=1" "${filter[@]}" > /out/infection.log 2>&1
    code=$?
else
    timeout --kill-after=30 "$LIMIT" php /strain/bin/strain --configuration=strain-bench.json5 --threads=$THREADS \
        --tmp-dir=/work/strain --log-json=/out/strain.json --no-progress --show-fallback $STRAIN_ARGS "${filter[@]}" > /out/strain.log 2>&1
    code=$?
    cp /work/strain/cache/manifest.json /work/strain/fallback.json /out/ 2>/dev/null
fi
echo "$code" > "/out/$TOOL.exit"'

rm -f "$out/compare.txt" "$out/differences.tsv"
failed=0
for tool in $tools; do
    echo "$threads" > "$out/$tool.threads"
    rm -f "$out/$tool.json" "$out/$tool.log" "$out/$tool.exit"
    if [ "$tool" = strain ]; then
        rm -f "$out/manifest.json" "$out/fallback.json"
        git -C "$repo" rev-parse HEAD > "$out/commit.txt"
    fi
    docker run --rm --name "$container" --network none --memory "${VERIFY_MEMORY:-3500m}" --memory-swap "${VERIFY_MEMORY:-3500m}" ${env[@]+"${env[@]}"} \
        -e TOOL="$tool" -e LIMIT="$limit" -e FILTER="$filter" \
        -e THREADS="$threads" -e STRAIN_ARGS="${VERIFY_STRAIN_ARGS:-}" \
        -v "$library":/library:ro -v "$repo":/strain:ro -v "$work/infection.phar":/infection.phar:ro -v "$out":/out \
        "$image" bash -c "$inner" &
    wait $! || true
    code="$(cat "$out/$tool.exit" 2>/dev/null || echo none)"
    case "$code" in
        0) echo "$name $tool: finished";;
        124) echo "$name $tool: stopped after $limit s, see $out/$tool.log"; failed=1;;
        # After the limit, when it did not end by itself in 30 s more, or by the system, out of memory.
        137) echo "$name $tool: killed, see $out/$tool.log"; failed=1;;
        *) echo "$name $tool: failed with exit code $code, see $out/$tool.log"; failed=1;;
    esac
done
if [ "$failed" = 1 ]; then exit 1; fi

for tool in infection strain; do
    if [ "$(cat "$out/$tool.exit" 2>/dev/null)" != 0 ] || ! jq -e .stats "$out/$tool.json" > /dev/null 2>&1; then
        echo "$name: no complete report of $tool in $out, nothing is compared" >&2
        exit 1
    fi
done
docker run --rm --network none -v "$repo":/strain:ro -v "$out":/out "$image" \
    php -d memory_limit=-1 /strain/bench/compare.php /out/infection.json /out/strain.json /out/manifest.json \
    | sed 's#^  /project/#  #' > "$out/compare.tmp"
mv "$out/compare.tmp" "$out/compare.txt"
sed '/^Differences:/q' "$out/compare.txt"
