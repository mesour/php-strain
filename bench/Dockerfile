# Benchmark environment: one image runs both Infection and php-strain over a copy of the measured project.
#
# BASE must be a PHP CLI image that has every extension the project's tests need; Xdebug (for
# Infection's coverage run) and pcntl (for php-strain) are added when missing. For a project with
# its own PHP image, pass that image: nothing in it is changed, this image only builds on top of it.
#
#   docker build -t strain-bench --build-arg BASE=<project php image> bench
#
# For Infection with PCOV and no Xdebug anywhere (the setup most favourable to Infection):
#
#   docker build -t strain-bench-pcov --build-arg BASE=<project php image> --build-arg PCOV=1 --build-arg XDEBUG=0 bench
#
# PCOV=1 adds PCOV (when missing) and keeps it disabled (`pcov.enabled=0`), so it collects nothing except
# where Infection enables it for its initial run (`--initial-tests-php-options="-d pcov.enabled=1"`).
# XDEBUG=0 leaves Xdebug out: the ini files of this image that load it are removed.
ARG BASE=php:8.4-cli
FROM ${BASE}
ARG PCOV=0
ARG XDEBUG=1

RUN set -eux; \
    if ! php -m | grep -qix pcntl; then docker-php-ext-install pcntl; fi; \
    php -m | grep -qix posix; \
    if [ "$XDEBUG" = 1 ]; then \
        if ! php -m | grep -qix xdebug; then pecl install xdebug && docker-php-ext-enable xdebug; fi; \
    else \
        for ini in $(grep -l -E '^[[:space:]]*zend_extension[[:space:]]*=.*xdebug' "$PHP_INI_DIR"/conf.d/*.ini || true); do rm "$ini"; done; \
        if php -m | grep -qix xdebug; then exit 1; fi; \
    fi; \
    if [ "$PCOV" = 1 ]; then \
        if ! php -m | grep -qix pcov; then pecl install pcov && docker-php-ext-enable pcov; fi; \
        echo 'pcov.enabled=0' > "$PHP_INI_DIR/conf.d/zzz-strain-bench-pcov.ini"; \
    fi

# Xdebug, when loaded, stays idle; Infection's coverage run turns it on with XDEBUG_MODE=coverage.
# A base image set up for step debugging would otherwise try to connect to a debugger on every start.
RUN printf 'xdebug.mode=off\nxdebug.start_with_request=default\n' > "$PHP_INI_DIR/conf.d/zzz-strain-bench.ini"

ENTRYPOINT []
WORKDIR /project
