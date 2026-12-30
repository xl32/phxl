FROM php:8.5-fpm AS base
RUN apt-get update && apt-get install -y --no-install-recommends libzstd-dev unzip && rm -rf /var/lib/apt/lists/*
ADD https://github.com/xl32/phxl.git /usr/src/phxl
RUN cd /usr/src/phxl && phpize && ./configure --enable-phxl && make -j"$(nproc)" && make install && docker-php-ext-enable phxl
# Add the extensions of your application here. The build and the final image must have the same ones,
# or PHP will not accept the opcode files.

FROM base AS build
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /build/app
COPY . .
RUN composer install --no-dev --classmap-authoritative --no-interaction
RUN php /usr/src/phxl/phxl-pack.php . /srv/app.phxl \
 && echo "<?php require __DIR__ . '/app.phxl';" > /srv/artisan \
 && php /usr/src/phxl/opcache-build.php /srv/opcache /srv/app.phxl \
 && php /usr/src/phxl/opcache-build.php --fpm=php-fpm /srv/opcache /srv/app.phxl
# the web server needs the assets, but never the PHP files
RUN cp -r public /assets && find /assets -name '*.php' -delete

FROM nginx:1-alpine AS web
COPY docker/nginx.conf /etc/nginx/conf.d/default.conf
COPY --from=build /assets /srv/public

FROM base AS app
COPY docker/php.ini /usr/local/etc/php/conf.d/app.ini
COPY docker/php-cli.ini /usr/local/etc/php/php-cli.ini
COPY docker/fpm.conf /usr/local/etc/php-fpm.d/zz-phxl.conf
COPY docker/start.sh /usr/local/bin/start
COPY --from=build /srv /srv
RUN mkdir /data && chown www-data: /data
ENV LARAVEL_STORAGE_PATH=/data/storage \
    APP_CONFIG_CACHE=/data/config.php APP_ROUTES_CACHE=/data/routes.php APP_EVENTS_CACHE=/data/events.php
WORKDIR /srv
USER www-data
ENTRYPOINT ["sh", "/usr/local/bin/start"]
CMD ["php-fpm"]
