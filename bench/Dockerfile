# See README.md. Build it from the root of the repository.
FROM debian:trixie AS php
RUN apt-get update && apt-get install -y --no-install-recommends ca-certificates git build-essential autoconf pkg-config bison re2c unzip strace \
    libxml2-dev libssl-dev libonig-dev libsqlite3-dev zlib1g-dev libzstd-dev && rm -rf /var/lib/apt/lists/*
# php-src with realpath() and glob() for phar:// paths, or Laravel could not run from a PHAR: https://github.com/xl32/php-src/pull/2
ARG PHP_REPO=https://github.com/xl32/php-src PHP_BRANCH=phar-realpath-glob
RUN git clone -q --depth 1 -b $PHP_BRANCH $PHP_REPO /usr/src/php && cd /usr/src/php && ./buildconf --force >/dev/null \
 && CFLAGS=-O2 ./configure -q --prefix=/usr/local --enable-fpm --enable-mbstring --with-openssl --with-zlib --with-pdo-sqlite --disable-cgi --disable-phpdbg \
 && make -s -j"$(nproc)" >/dev/null 2>&1 && make -s install >/dev/null

FROM composer:2 AS app
ARG LARAVEL=13.*
RUN composer create-project -q --no-dev --no-install --no-scripts laravel/laravel /build/app "$LARAVEL" \
 && cd /build/app && composer install -q --no-dev --classmap-authoritative --ignore-platform-reqs

FROM php
COPY --from=app /build/app /build/app
COPY . /phxl
RUN cd /phxl && phpize && ./configure -q --enable-phxl && make -s && make -s install && echo extension=phxl > /usr/local/lib/php.ini
RUN cd /build/app && sh /phxl/bench/prepare.sh
CMD ["php", "/phxl/bench/bench.php"]
