# Validation on public libraries

Compares the state php-strain and Infection give every mutant, on public libraries pinned in `libraries.json`, and
measures the time, CPU and memory both need. The results are in `docs/benchmarks/2026-12-public-libraries.md`.

## Running it

Needs docker, git, jq and curl. `<work>` is a directory outside of this repository; it takes several gigabytes.

    bench/public/prepare.sh <work>                     # clones and installs the libraries, runs their suites once
    bench/public/verify.sh <work> <name>               # runs both tools on one library and compares them
    bench/public/verify.sh --repeat <work> <name>      # runs both again on the files with different states

Run one library at a time and nothing else beside it: a loaded machine makes mutants time out. After a change in
php-strain, `TOOLS=strain bench/public/verify.sh <work> <name>` compares a new run with Infection's stored report.
php-strain must have no uncommitted change in `src`, `bin` or `composer.lock`. The other options are in the headers of
the two scripts.

## Measuring

    bench/public/measure.sh <work> <name> <threads>    # three alternating runs of each tool, prints the medians

It writes `runs.tsv` (one line per run, with the load of other containers) and the logs to
`<work>/measure/<name>-<threads>/`. Stop other containers first: load changes the ratio between the tools, not only the
times. Infection needs up to 3500 MB per run on the large libraries; when the Docker machine runs out of memory, the
kernel may kill it, or a process of another container. A failed run (exit code 137 when killed) ends the measurement.

## Output

In `<work>/results/<name>/`, and for the second run in its `repeat/`:

- `infection.json`, `strain.json` – the reports; `<tool>.log` and `<tool>.exit` – what the tool printed and its exit code
- `manifest.json`, `fallback.json` – php-strain's mutants and the tests of its fallback run
- `commit.txt` – the commit of php-strain
- `compare.txt` – the output of `bench/compare.php`; missing when a tool failed
- `differences.tsv` – every difference, and whether it repeated (`stable`), did not (`changed`), or concerns a mutant of
  one tool only (`-`)

## Adding a library

1. Add it to `libraries.json`: name, GitHub repository, tag, the tag's commit, `lock` (`own` when the library commits a
   `composer.lock`, otherwise `ours`) and the environment its tests need. Without an
   Infection configuration of its own it runs with the default mutators.
2. With `ours`, run `prepare.sh --update-locks <work> <name>`, which stores `locks/<name>.lock`.
3. `<work>/prepare/<name>.txt` ends with `ready`, or with `out:` and the reason. A library whose suite fails without
   network is out.
