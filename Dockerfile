# syntax=docker/dockerfile:1.7
#
# app.photos.mv — production image
#
# One image serves all three roles; the command decides which:
#   web        (default) apache
#   worker     php bin/console queue:work
#   scheduler  the maintenance loop
#
# Build:  docker build -t photosmv:latest .
# Run:    docker compose up -d

# ─────────────────────────────────────────────────────────────── assets
FROM node:22-bookworm-slim AS assets

WORKDIR /build

# Only the manifest first, so a source-only change reuses the install layer.
COPY package.json package-lock.json* ./
RUN npm ci --no-audit --no-fund

COPY build-icons.mjs ./
COPY resources ./resources
COPY public ./public

RUN npm run build \
    && test -s public/assets/css/app.css \
    && test -s public/assets/js/app.js \
    && test -s resources/icons/lucide.php

# ─────────────────────────────────────────────────────────── php deps
FROM composer:2 AS vendor

WORKDIR /build

COPY composer.json composer.lock* ./

# The autoloader is generated after the app is copied in, so skip scripts here.
RUN composer install \
        --no-dev \
        --no-scripts \
        --no-autoloader \
        --prefer-dist \
        --no-interaction \
        --no-progress

COPY app ./app
COPY config ./config
COPY database ./database
COPY routes ./routes
COPY bin ./bin

RUN composer dump-autoload --no-dev --optimize --classmap-authoritative

# ─────────────────────────────────────────────────────────────── runtime
#
# Debian trixie, because it is the first Debian with ImageMagick 7. Bookworm
# and Ubuntu 24.04 still ship ImageMagick 6.9, which has no `magick` binary at
# all — and this app refuses to fall back to `convert` (on Windows that name
# belongs to the NTFS filesystem converter, so the guard is deliberate).
FROM php:8.3-apache-trixie AS runtime

ENV DEBIAN_FRONTEND=noninteractive \
    APP_ENV=production \
    APP_DEBUG=false \
    COMPOSER_ALLOW_SUPERUSER=1

# ---- system packages -------------------------------------------------------
# imagemagick  : derivatives, EXIF for HEIC/RAW
# ffmpeg       : video probing, poster frames, previews
# libmagickcore-*-extra pulls the delegate libraries (heif, raw, jxl, openjpeg)
RUN apt-get update && apt-get install -y --no-install-recommends \
        imagemagick \
        ffmpeg \
        libzip-dev \
        libpng-dev \
        libjpeg62-turbo-dev \
        libfreetype6-dev \
        libwebp-dev \
        libicu-dev \
        libonig-dev \
        default-mysql-client \
        ca-certificates \
        curl \
    # The -extra package carries the HEIC/RAW/JXL delegates. Its name embeds a
    # soname that Debian bumps between releases, so resolve it rather than
    # pinning: a wrong guess here would break the build for no good reason.
    # If it is genuinely absent the delegate assertion below still catches it.
    && EXTRA="$(apt-cache --names-only search '^libmagickcore-.*-extra$' | awk '{print $1}' | head -1)" \
    && if [ -n "$EXTRA" ]; then \
           echo "installing delegates: $EXTRA"; \
           apt-get install -y --no-install-recommends "$EXTRA"; \
       else \
           echo "WARNING: no libmagickcore -extra package found; delegates may be missing"; \
       fi \
    && rm -rf /var/lib/apt/lists/*

# ---- assert the media stack before anything else depends on it -------------
# A missing `magick`, or an ImageMagick without the HEIC/RAW delegates, breaks
# uploads at runtime in a way that is tedious to diagnose. Fail the build here
# instead, with a message that says exactly what is wrong.
RUN set -eu; \
    if ! command -v magick >/dev/null 2>&1; then \
        echo "FATAL: 'magick' not found — this base image shipped ImageMagick 6, not 7." >&2; \
        echo "       Use a base with ImageMagick 7, or build it from source." >&2; \
        exit 1; \
    fi; \
    delegates="$(magick -version | tr ' ' '\n' | tr -d ',')"; \
    for d in heic raw jpeg png webp tiff; do \
        echo "$delegates" | grep -qx "$d" || { \
            echo "FATAL: ImageMagick is missing the '$d' delegate." >&2; \
            magick -version >&2; \
            exit 1; \
        }; \
    done; \
    ffmpeg -version >/dev/null 2>&1 || { echo "FATAL: ffmpeg missing" >&2; exit 1; }; \
    echo "media stack OK: $(magick -version | head -1)"

# ---- php extensions --------------------------------------------------------
RUN docker-php-ext-configure gd --with-jpeg --with-freetype --with-webp \
    && docker-php-ext-install -j"$(nproc)" \
        pdo_mysql \
        gd \
        exif \
        zip \
        intl \
        opcache \
    && docker-php-source delete

# ---- apache ----------------------------------------------------------------
# rewrite  : the front controller
# headers  : security + cache headers from .htaccess
# remoteip : trust X-Forwarded-For from the load balancer only
RUN a2enmod rewrite headers remoteip expires \
    && a2dissite 000-default

COPY docker/apache-vhost.conf /etc/apache2/sites-available/photosmv.conf
RUN a2ensite photosmv

COPY docker/php.ini /usr/local/etc/php/conf.d/zz-photosmv.ini

# ---- application -----------------------------------------------------------
WORKDIR /var/www/html

COPY --chown=www-data:www-data app       ./app
COPY --chown=www-data:www-data bin       ./bin
COPY --chown=www-data:www-data config    ./config
COPY --chown=www-data:www-data database  ./database
COPY --chown=www-data:www-data routes    ./routes
COPY --chown=www-data:www-data public    ./public
COPY --chown=www-data:www-data resources ./resources
COPY --chown=www-data:www-data composer.json composer.lock* ./

COPY --from=vendor  --chown=www-data:www-data /build/vendor          ./vendor
COPY --from=assets  --chown=www-data:www-data /build/public/assets   ./public/assets
COPY --from=assets  --chown=www-data:www-data /build/resources/icons ./resources/icons

# Runtime directories. storage/public only matters for STORAGE_DRIVER=local,
# which needs a volume — see the note in docker-compose.yml.
RUN mkdir -p storage/logs storage/chunks storage/tmp storage/public \
    && chown -R www-data:www-data storage \
    && chmod -R 775 storage

COPY docker/entrypoint.sh /usr/local/bin/entrypoint
RUN chmod +x /usr/local/bin/entrypoint /var/www/html/bin/console

# Liveness only — deliberately does not touch the database, so a brief DB blip
# cannot make the orchestrator kill otherwise-healthy containers.
HEALTHCHECK --interval=30s --timeout=5s --start-period=40s --retries=3 \
    CMD curl -fsS http://127.0.0.1/healthz || exit 1

EXPOSE 80

ENTRYPOINT ["entrypoint"]
CMD ["web"]
