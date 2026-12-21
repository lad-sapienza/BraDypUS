# One image with one container: Nginx + PHP-FPM, API and (optionally) interface.
# Published as ghcr.io/lad-sapienza/bradypus (see bdus-docs/dev/single-server-plan.md).
# Build from the repository root:
#   docker build -f docker/single/Dockerfile -t ghcr.io/lad-sapienza/bradypus:latest .

FROM node:24-alpine AS app-builder
WORKDIR /app
COPY bdus-app/package*.json ./
RUN npm ci
COPY bdus-app/ ./
ARG VITE_API_BASE=
ENV VITE_API_BASE=${VITE_API_BASE}
RUN npm run build

FROM php:8.4.27-fpm
RUN apt-get update && apt-get install -y \
    nginx \
    libsqlite3-dev libonig-dev libpng-dev libjpeg-dev libwebp-dev libfreetype6-dev \
    libpq-dev libzip-dev libicu-dev \
    postgresql-client default-mysql-client unzip git \
    librsvg2-bin fonts-crosextra-carlito fonts-dejavu-core \
    && rm -rf /var/lib/apt/lists/*

RUN docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install pdo pdo_sqlite pdo_pgsql pdo_mysql mbstring gd zip intl

COPY bdus-api/docker/php-uploads.ini /usr/local/etc/php/conf.d/zz-bradypus.ini
COPY --from=composer:latest /usr/bin/composer /usr/bin/composer

# Same code path as today; only /var/www/app (the interface) is a document root.
WORKDIR /var/www/html
COPY bdus-api/composer.json bdus-api/composer.lock ./
RUN composer install --no-dev --no-autoloader --no-interaction --no-progress
COPY --chown=www-data:www-data bdus-api/ /var/www/html
RUN rm -rf /var/www/html/docker
RUN composer dump-autoload --no-dev --optimize --no-interaction \
    && chown -R www-data:www-data vendor
RUN mkdir -p projects && chown www-data:www-data projects

COPY --from=app-builder /app/dist /var/www/app

COPY docker/single/nginx.conf docker/single/api.conf docker/single/headers.conf docker/single/mode-app.conf docker/single/mode-api.conf /etc/nginx/bdus/
COPY docker/single/pool.conf /usr/local/etc/php-fpm.d/zz-bradypus.conf
COPY docker/single/entrypoint.sh /usr/local/bin/docker-entrypoint.sh
COPY bdus-api/docker-backup.sh bdus-api/docker-restore.sh /usr/local/bin/
RUN chmod +x /usr/local/bin/docker-*.sh

ENV BRADYPUS_SERVE_APP=1
# the base image stops with SIGQUIT (meant for php-fpm alone)
STOPSIGNAL SIGTERM
EXPOSE 80
ENTRYPOINT ["docker-entrypoint.sh"]
CMD []
