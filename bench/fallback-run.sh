#!/usr/bin/env bash
# Usage: bench/fallback-run.sh <project copy> <infection.json5> <threads> <out dir> <mode> [php-strain options...]
#
# One php-strain run in a fresh container of the bench image, with its CPU time and memory; see bench/README.md
# ("Measuring the fallback run"). Modes:
#   strain  php bin/strain as bench/run.sh starts it (PHP_ARGS, default "-d memory_limit=-1"), under bench/rusage.php.
#   steps   the three steps bin/strain starts, with its arguments and settings, each under bench/rusage.php:
#             php -d opcache.enable_cli=0 bin/strain-compile <cache> <sources.txt> <settings.json>
#             php -d opcache.enable_cli=0 bin/strain-worker record /project <phpunit.xml> <cache> --jobs=N
#                 --fallback-record=test|class [--fallback-all] [--fallback=PATTERN]...
#             php -d opcache.enable_cli=0 bin/strain-worker mutate /project <phpunit.xml> <cache> --jobs=N
#                 --timeout=S --no-progress --report-fd=9   (standard streams on /dev/null, the report in <out>/mutate.report)
#           Only record takes the fallback options; other options are ignored in this mode.
#   phases  php bench/phases.php <infection.json5> N /work/strain (no fallback options: phases.php does not pass them).
# Before the first and after every step, one line in <out dir>/cgroup.txt: the step, nanoseconds, the container
# cgroup's cpu.stat fields, memory.peak, memory.current and the last PID of the container (field 5 of /proc/loadavg).
# The cache's manifest.json, recording.json, results.json and fallback-mutants.json (and fallback.json in mode strain)
# are copied to <out dir>, which is emptied first. Prints nothing; the exit code is the run's.
#
# Environment: BENCH_IMAGE (default strain-bench), PHP_ARGS (mode strain), BENCH_NAME (container name, optional).
set -uo pipefail

if [ $# -lt 5 ]; then
    sed -n '2p' "$0" | sed 's/^# //' >&2
    exit 2
fi
repo="$(cd "$(dirname "$0")/.." && pwd)"
project="$(cd "$1" && pwd)"
config=$2
threads=$3
out=$4
mode=$5
shift 5
args="$*"
case "$mode" in strain|steps|phases) ;; *) echo "Unknown mode: $mode" >&2; exit 2;; esac
case "$project" in "$repo"|"$repo"/*) echo "The project copy must not be inside php-strain." >&2; exit 2;; esac
rm -rf "$out"
mkdir -p "$out"
out="$(cd "$out" && pwd)"

git -C "$repo" rev-parse HEAD > "$out/commit.txt"
echo "mode=$mode threads=$threads args=$args" > "$out/args.txt"
date -u +%FT%TZ > "$out/started.txt"
uptime > "$out/load-start.txt"

inner='set -u; T=/work/strain; C=$T/cache; G=/sys/fs/cgroup
snap() { echo "$1 $(date +%s%N) $(awk "{printf \"%s=%s \", \$1, \$2}" $G/cpu.stat) peak=$(cat $G/memory.peak) current=$(cat $G/memory.current) lastpid=$(cut -d" " -f5 /proc/loadavg)" >> /out/cgroup.txt; }
snap start
P="php -d opcache.enable_cli=0"
case "$MODE" in
strain)
  php /strain/bench/rusage.php /out/rusage-strain.json php $PHP_ARGS /strain/bin/strain --configuration=$CONFIG --threads=$THREADS --tmp-dir=$T --log-json=/out/strain.json --no-progress $ARGS > /out/strain.out 2> /out/strain.err; c=$?
  snap end; cp $T/fallback.json /out/ 2>/dev/null;;
steps)
  F=""; R=test
  for a in $ARGS; do case $a in --fallback-record=*) R=${a#*=};; --fallback-all) F="$F --fallback-all";; --fallback=*) F="$F $a";; esac; done
  read -r xml to < <(php -r "require \"/strain/vendor/autoload.php\";
    \$c = Strain\\Config\\InfectionConfig::load(getcwd(), getcwd() . \"/\" . \$argv[1]); @mkdir(\$argv[2] . \"/cache\", 0777, true);
    file_put_contents(\$argv[2] . \"/sources.txt\", implode(\"\\n\", \$c->sourceFiles) . \"\\n\");
    file_put_contents(\$argv[2] . \"/settings.json\", json_encode(\$c->mutators, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_FORCE_OBJECT));
    echo \$c->phpunitXml, \" \", \$c->timeout, \"\\n\";" "$CONFIG" $T)
  echo "phpunit=$xml timeout=$to" > /out/steps.txt
  php /strain/bench/rusage.php /out/rusage-compile.json $P /strain/bin/strain-compile $C $T/sources.txt $T/settings.json > /out/compile.out 2> /out/compile.err; c=$?; snap compile
  if [ $c = 0 ]; then php /strain/bench/rusage.php /out/rusage-record.json $P /strain/bin/strain-worker record /project $xml $C --jobs=$THREADS --fallback-record=$R $F > /out/record.out 2> /out/record.err; c=$?; snap record; fi
  if [ $c = 0 ]; then php /strain/bench/rusage.php /out/rusage-mutate.json $P /strain/bin/strain-worker mutate /project $xml $C --jobs=$THREADS --timeout=$to --no-progress --report-fd=9 < /dev/null > /dev/null 2> /dev/null 9> /out/mutate.report; c=$?; snap mutate; fi;;
phases)
  php /strain/bench/rusage.php /out/rusage-phases.json php -d memory_limit=-1 /strain/bench/phases.php $CONFIG $THREADS $T > /out/phases.txt 2> /out/phases.err; c=$?; snap end;;
esac
cp $C/manifest.json $C/recording.json $C/results.json $C/fallback-mutants.json /out/ 2>/dev/null
echo "exit=$c" > /out/exit.txt; exit $c'

docker run --rm ${BENCH_NAME:+--name "$BENCH_NAME"} \
    -v "$project":/project:ro --tmpfs /project/temp --tmpfs /project/log --tmpfs /work \
    -v "$repo":/strain:ro -v "$out":/out \
    -e XDEBUG_MODE=off -e MODE="$mode" -e THREADS="$threads" -e CONFIG="$config" -e "ARGS=$args" \
    -e "PHP_ARGS=${PHP_ARGS:--d memory_limit=-1}" \
    -w /project "${BENCH_IMAGE:-strain-bench}" bash -c "$inner"
code=$?
date -u +%FT%TZ > "$out/finished.txt"
uptime > "$out/load-end.txt"
exit $code
