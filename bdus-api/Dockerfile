FROM php:8.4.27-apache

# System dependencies for PHP extensions
RUN apt-get update && apt-get install -y \
    libsqlite3-dev \
    libonig-dev \
    libpng-dev \
    libjpeg-dev \
    libwebp-dev \
    libfreetype6-dev \
    libpq-dev \
    libzip-dev \
    libicu-dev \
    postgresql-client \
    default-mysql-client \
    unzip \
    git \
    librsvg2-bin \
    fonts-crosextra-carlito \
    fonts-dejavu-core \
    && rm -rf /var/lib/apt/lists/*

# Enable mod_rewrite for .htaccess routing
RUN a2enmod rewrite

# PHP extensions: PDO + SQLite, mbstring, intl (Unicode normalisation for accent-insensitive
# search on SQLite, SQL\Fold), GD (image thumbnailing/conversion,
# --with-webp needed for the optional webp conversion in Image\Resizer)
RUN docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install pdo pdo_sqlite pdo_pgsql pdo_mysql mbstring gd zip intl

# Allow .htaccess overrides
RUN sed -i '/<Directory \/var\/www\/>/,/<\/Directory>/ s/AllowOverride None/AllowOverride All/' \
    /etc/apache2/apache2.conf

# Only public/ is the document root; projects/<app>/geodata/ is added back by an Alias
COPY docker/apache-site.conf /etc/apache2/sites-available/000-default.conf

# Upload limits usable for real photos/orthophotos (base image ships PHP's 2M default)
COPY docker/php-uploads.ini /usr/local/etc/php/conf.d/zz-bradypus.ini

# Composer (copied from official image — no version pinning needed)
COPY --from=composer:latest /usr/bin/composer /usr/bin/composer

WORKDIR /var/www/html

# Install PHP dependencies at build time (production: no dev deps), so a fresh
# container starts Apache immediately instead of running composer on first boot.
# Split in two: the download layer is cached until composer.json/lock change;
# the optimized classmap is dumped after the source is in place. In dev the
# source volume shadows all of this and docker-entrypoint.sh installs instead.
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-autoloader --no-interaction --no-progress

# Copy source (used in production; overridden by volume mount in dev)
COPY --chown=www-data:www-data . /var/www/html

# docker/ only holds build-time config (already applied above); keep it out of the webroot
RUN rm -rf /var/www/html/docker

RUN composer dump-autoload --no-dev --optimize --no-interaction \
    && chown -R www-data:www-data vendor

# Ensure projects directory exists and is writable
RUN mkdir -p projects && chown www-data:www-data projects

# Entrypoint handles permissions + optional composer install + starts Apache
COPY docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh
RUN chmod +x /usr/local/bin/docker-entrypoint.sh

# Backup/restore helpers — invoked by overriding --entrypoint against the
# projects_data volume, not part of normal container startup. See the
# scripts themselves for usage.
COPY docker-backup.sh /usr/local/bin/docker-backup.sh
COPY docker-restore.sh /usr/local/bin/docker-restore.sh
RUN chmod +x /usr/local/bin/docker-backup.sh /usr/local/bin/docker-restore.sh

EXPOSE 80

ENTRYPOINT ["docker-entrypoint.sh"]
