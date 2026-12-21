#!/usr/bin/env bash
# Usage: bench/run.sh <project copy> <infection.json5> <threads>
#
# Measures Infection and php-strain on a copy of a project, each RUNS times (default 3) in a fresh
# container of the bench image, prints the median wall time of each and compares the reports of
# the last runs with bench/compare.php. Every run must exit with 0, or the script stops before the
# medians. See bench/README.md.
#
# <infection.json5> is relative to the project copy; its tmpDir should point outside the project
# (e.g. /work/infection, a fresh tmpfs in every run). The copy is mounted read-only at /project with
# empty tmpfs over temp/ and log/, so neither tool nor the tests can change it.
#
# Environment:
#   INFECTION_PHAR  path to infection.phar (required)
#   BENCH_OUT       where logs and reports go (default: $TMPDIR/strain-bench)
#   BENCH_IMAGE     bench image name (default: strain-bench; built from bench/Dockerfile when missing)
#   BENCH_BASE      base image for that build (default: php:8.4-cli)
#   RUNS            runs per tool (default: 3)
#   TOOLS           "infection strain" (default) or just one of them
#   INFECTION_ARGS  extra Infection options (default: --with-uncovered, so both tools report the same mutants)
#   STRAIN_ARGS     extra php-strain options
#   PHP_ARGS        options for the PHP binary of both tools, e.g. "-d memory_limit=-1"
#   INFECTION_XDEBUG_MODE  XDEBUG_MODE for Infection (default: coverage, which makes Infection restart
#                   without Xdebug, so its mutant processes run without it; with off, Infection does not
#                   restart and Xdebug stays loaded everywhere). With PCOV and no Xdebug at all:
#                   BENCH_IMAGE=<image built with PCOV=1 XDEBUG=0>,
#                   INFECTION_ARGS="--with-uncovered --initial-tests-php-options='-d pcov.enabled=1'".
#                   See bench/README.md.
#
set -euo pipefail
export LC_ALL=C

if [ $# -ne 3 ]; then
    sed -n '2,4p' "$0" | sed 's/^# //' >&2
    exit 2
fi

repo="$(cd "$(dirname "$0")/.." && pwd)"
project="$(cd "$1" && pwd)"
config="$2"
threads="$3"
runs="${RUNS:-3}"
tools="${TOOLS:-infection strain}"
image="${BENCH_IMAGE:-strain-bench}"
out="${BENCH_OUT:-${TMPDIR:-/tmp}/strain-bench}"
infection_args="${INFECTION_ARGS---with-uncovered}"
strain_args="${STRAIN_ARGS:-}"
php_args="${PHP_ARGS:-}"
infection_xdebug_mode="${INFECTION_XDEBUG_MODE:-coverage}"
: "${INFECTION_PHAR:?set INFECTION_PHAR to the path of infection.phar}"
phar_dir="$(cd "$(dirname "$INFECTION_PHAR")" && pwd)"
phar_name="$(basename "$INFECTION_PHAR")"

case "$project" in "$repo"|"$repo"/*) echo "The project copy must not be inside php-strain." >&2; exit 2;; esac
mkdir -p "$out"
out="$(cd "$out" && pwd)"
tag="$(basename "$config" | sed 's/\.json5\{0,1\}$//')-t$threads"

if ! docker image inspect "$image" >/dev/null 2>&1; then
    docker build -t "$image" --build-arg BASE="${BENCH_BASE:-php:8.4-cli}" "$repo/bench"
fi

# Runs a shell command in a fresh container: the project read-only, scratch space on tmpfs.
in_container() {
    docker run --rm \
        -v "$project":/project:ro --tmpfs /project/temp --tmpfs /project/log --tmpfs /work \
        -v "$repo":/strain:ro -v "$phar_dir":/infection:ro -v "$out":/bench \
        -e XDEBUG_MODE=off -w /project "$image" bash -c "$1"
}

# Prints the wall time of the command in seconds, measured inside the container.
timed() {
    in_container "s=\$(date +%s%N); $1; code=\$?; e=\$(date +%s%N); echo \"exit=\$code\" >&2; echo \$(( (e - s) / 1000000 ))" \
        | awk '{ printf "%.3f\n", $1 / 1000 }'
}

median() {
    sort -n | awk '{ v[NR] = $1 } END { print (NR % 2) ? v[(NR + 1) / 2] : (v[NR / 2] + v[NR / 2 + 1]) / 2 }'
}

# Runs alternate between the tools, so a change in the machine's load hits both alike.
# Nothing of an earlier run may be compared: its reports, manifest copy and exit codes go first.
for tool in $tools; do
    : > "$out/$tag-$tool.times"
    rm -f "$out/$tag-$tool".json "$out/$tag-$tool"-*.log.status "$out/$tag-$tool"-manifest.json "$out/$tag-compare.txt"
done
failed=0
for i in $(seq 1 "$runs"); do
    for tool in $tools; do
        log="$out/$tag-$tool-$i.log"
        if [ "$tool" = infection ]; then
            cmd="XDEBUG_MODE=$infection_xdebug_mode php $php_args /infection/$phar_name --configuration=$config --threads=$threads --no-progress --no-interaction --logger-json=/bench/$tag-infection.json $infection_args > /bench/$tag-infection-$i.log 2>&1"
        else
            cmd="php $php_args /strain/bin/strain --configuration=$config --threads=$threads --tmp-dir=/work/strain --log-json=/bench/$tag-strain.json --no-progress $strain_args > /bench/$tag-strain-$i.log 2>&1; c=\$?; if [ -f /work/strain/cache/manifest.json ]; then cp /work/strain/cache/manifest.json /bench/$tag-strain-manifest.json; fi; (exit \$c)"
        fi
        seconds="$(timed "$cmd" 2>>"$log.status")"
        echo "$seconds" >> "$out/$tag-$tool.times"
        status="$(tail -1 "$log.status")"
        printf '%-9s run %d: %8.2f s (%s)\n' "$tool" "$i" "$seconds" "$status"
        [ "$status" = exit=0 ] || failed=1
    done
done
# A run that failed did not do the work the others did: its time must not enter a median.
if [ "$failed" -ne 0 ]; then
    echo "A run ended with a non-zero exit code (see the logs in $out); no median and no comparison." >&2
    exit 1
fi
for tool in $tools; do
    printf '%-9s median: %8.2f s\n' "$tool" "$(median < "$out/$tag-$tool.times")"
done

if [ -f "$out/$tag-infection.json" ] && [ -f "$out/$tag-strain.json" ]; then
    in_container "php /strain/bench/compare.php /bench/$tag-infection.json /bench/$tag-strain.json /bench/$tag-strain-manifest.json" \
        | tee "$out/$tag-compare.txt"
fi
