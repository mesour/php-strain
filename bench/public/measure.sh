#!/usr/bin/env bash
# Usage: bench/public/measure.sh <work dir> <name> <threads>
#
# Measures Infection and php-strain on a library prepared by prepare.sh: RUNS runs of each (default 3), alternating, each
# in a new container without network, on a copy of the library. Per run: wall time of the tool, and CPU time and peak
# memory of the whole container (cgroup cpu.stat and memory.peak, which counts the page cache too), for both alike.
#
# Other containers are left alone. Before a run the script waits until they take less than QUIET percent of a core in all
# (default 150), at most MAX_WAIT seconds (default 300), and writes down what they took on average during the run.
#
# Environment: RUNS, QUIET, MAX_WAIT, VERIFY_MEMORY (memory of a container, default 3500m), MEASURE_OUT (default
# <work dir>/measure/<name>-<threads>).
# Results: runs.tsv (tool, run, exit code, wall s, CPU s, peak MiB, CPU % of other containers), the logs, commit.txt.
# Exit code: 0, 1 when a run failed (then no medians are printed), 2 wrong usage. Needs docker, git, jq.
set -euo pipefail
export LC_ALL=C

here="$(cd "$(dirname "$0")" && pwd)"
repo="$(cd "$here/../.." && pwd)"
image=strain-bench-public
if [ $# -ne 3 ]; then sed -n '2p' "$0" | sed 's/^# //' >&2; exit 2; fi
work="$(cd "$1" && pwd)"
name=$2
threads=$3
library="$work/libraries/$name"
out="${MEASURE_OUT:-$work/measure/$name-$threads}"
if [ ! -f "$library/strain-bench.json5" ]; then echo "$name is not prepared" >&2; exit 2; fi
if [ -n "$(git -C "$repo" status --porcelain src bin composer.lock)" ]; then
    echo "php-strain has uncommitted changes in src, bin or composer.lock: the results would belong to no commit." >&2
    exit 2
fi
mkdir -p "$out"
out="$(cd "$out" && pwd)"
git -C "$repo" rev-parse HEAD > "$out/commit.txt"

env=()
while IFS= read -r pair; do if [ -n "$pair" ]; then env+=(-e "$pair"); fi; done \
    < <(jq -r --arg name "$name" '.[] | select(.name == $name) | .env | to_entries[] | "\(.key)=\(.value)"' "$here/libraries.json")

container="strain-measure-$$"
trap 'docker rm -f "$container" > /dev/null 2>&1 || true' EXIT
trap 'exit 1' INT TERM

# CPU percent of a core the other containers take now, all together.
others() {
    docker stats --no-stream --format '{{.Name}} {{.CPUPerc}}' 2>/dev/null \
        | awk -v own="$container" '$1 != own { sub("%", "", $2); sum += $2 } END { printf "%d\n", sum }'
}

inner='mkdir /work && cp -a /library/. /project && cd /project || exit 1
cpu() { awk "/^usage_usec/ { print \$2 }" /sys/fs/cgroup/cpu.stat; }
c=$(cpu); s=$(date +%s%N)
if [ "$TOOL" = infection ]; then
    php -d memory_limit=3000M /infection.phar --configuration=strain-bench.json5 --threads=$THREADS --no-progress --no-interaction \
        --logger-json=/work/report.json --with-uncovered --initial-tests-php-options="-d pcov.enabled=1" > /out/$TOOL-$RUN.log 2>&1
else
    php /strain/bin/strain --configuration=strain-bench.json5 --threads=$THREADS --tmp-dir=/work/strain \
        --log-json=/work/report.json --no-progress > /out/$TOOL-$RUN.log 2>&1
fi
code=$?
e=$(date +%s%N); d=$(cpu)
echo "$code $(( (e - s) / 1000000 )) $(( (d - c) / 1000 )) $(( $(cat /sys/fs/cgroup/memory.peak) / 1048576 ))"'

printf 'tool\trun\texit\twall\tcpu\tpeak\tothers\n' > "$out/runs.tsv"
failed=0
for run in $(seq 1 "${RUNS:-3}"); do
    # The order changes every time, so that neither tool always runs in the wake of the other.
    if [ $((run % 2)) = 1 ]; then order="infection strain"; else order="strain infection"; fi
    for tool in $order; do
        waited=0
        while [ "$(others)" -ge "${QUIET:-150}" ] && [ "$waited" -lt "${MAX_WAIT:-300}" ]; do sleep 10; waited=$((waited + 12)); done
        docker run --rm --name "$container" --network none --memory "${VERIFY_MEMORY:-3500m}" --memory-swap "${VERIFY_MEMORY:-3500m}" \
            ${env[@]+"${env[@]}"} -e TOOL="$tool" -e RUN="$run" -e THREADS="$threads" \
            -v "$library":/library:ro -v "$repo":/strain:ro -v "$work/infection.phar":/infection.phar:ro -v "$out":/out \
            "$image" bash -c "$inner" > "$out/last.txt" &
        pid=$!
        samples=0
        sum=0
        while kill -0 "$pid" 2>/dev/null; do
            sum=$((sum + $(others)))
            samples=$((samples + 1))
            sleep 5 &
            wait $! || true
        done
        wait "$pid" || true
        read -r code wall cpu peak < "$out/last.txt" || { code=none; wall=0; cpu=0; peak=0; }
        [ "$code" = 0 ] || failed=1
        awk -v t="$tool" -v r="$run" -v c="$code" -v w="$wall" -v u="$cpu" -v p="$peak" -v o=$((sum / (samples > 0 ? samples : 1))) \
            'BEGIN { printf "%s\t%s\t%s\t%.1f\t%.1f\t%d\t%d\n", t, r, c, w / 1000, u / 1000, p, o }' | tee -a "$out/runs.tsv"
        # Without this run there are no medians, so the remaining runs would be of no use.
        if [ "$failed" = 1 ]; then break 2; fi
    done
done
if [ "$failed" = 1 ]; then echo "$name, $threads processes: a run failed, see the logs in $out; no medians" >&2; exit 1; fi

median() { awk -F'\t' -v t="$1" -v c="$2" '$1 == t { print $c }' "$out/runs.tsv" | sort -n | awk '{ v[NR] = $1 } END { print (NR % 2) ? v[(NR + 1) / 2] : (v[NR / 2] + v[NR / 2 + 1]) / 2 }'; }
for tool in infection strain; do
    echo "$name, $threads processes, $tool: wall $(median $tool 4) s, CPU $(median $tool 5) s, peak $(median $tool 6) MiB"
done
