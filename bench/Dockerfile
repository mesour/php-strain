# Benchmark environment: one image runs both Infection and php-strain over a copy of the measured project.
#
# BASE must be a PHP CLI image that has every extension the project's tests need; Xdebug (for
# Infection's coverage run) and pcntl (for php-strain) are added when missing. For a project with
# its own PHP image, pass that image: nothing in it is changed, this image only builds on top of it.
#
#   docker build -t strain-bench --build-arg BASE=<project php image> bench
#
# PCOV=1 adds PCOV, disabled by default, for Infection's coverage run with PCOV instead of Xdebug
# (`--initial-tests-php-options="-d pcov.enabled=1"`).
ARG BASE=php:8.4-cli
FROM ${BASE}
ARG PCOV=0

RUN set -eux; \
    if ! php -m | grep -qix pcntl; then docker-php-ext-install pcntl; fi; \
    if ! php -m | grep -qix xdebug; then pecl install xdebug && docker-php-ext-enable xdebug; fi; \
    php -m | grep -qix posix; \
    if [ "$PCOV" = 1 ] && ! php -m | grep -qix pcov; then \
        pecl install pcov && docker-php-ext-enable pcov && echo 'pcov.enabled=0' > "$PHP_INI_DIR/conf.d/zzz-strain-bench-pcov.ini"; \
    fi

# Xdebug stays loaded but idle; Infection's coverage run turns it on with XDEBUG_MODE=coverage.
# A base image set up for step debugging would otherwise try to connect to a debugger on every start.
RUN printf 'xdebug.mode=off\nxdebug.start_with_request=default\n' > "$PHP_INI_DIR/conf.d/zzz-strain-bench.ini"

ENTRYPOINT []
WORKDIR /project
