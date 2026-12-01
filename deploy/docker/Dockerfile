# KOJC EMS — production images (used by deploy/onsite and optionally the cloud).
# Build from the repository root:
#   docker build -f deploy/docker/Dockerfile --target app   -t kojc-ems-app .
#   docker build -f deploy/docker/Dockerfile --target nginx -t kojc-ems-nginx .

# ---------- PHP dependencies ----------
FROM composer:2 AS vendor
WORKDIR /src
COPY app/composer.json app/composer.lock ./
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --ignore-platform-reqs --no-interaction

# ---------- Admin/public web assets ----------
FROM node:22-bookworm-slim AS web
WORKDIR /src
COPY app/package.json app/package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY app/ ./
COPY --from=vendor /src/vendor ./vendor
ARG VITE_REVERB_APP_KEY=kojc-ems-key
ARG VITE_REVERB_HOST=ems.kojc.local
ARG VITE_REVERB_PORT=443
ARG VITE_REVERB_SCHEME=https
ENV VITE_REVERB_APP_KEY=$VITE_REVERB_APP_KEY VITE_REVERB_HOST=$VITE_REVERB_HOST VITE_REVERB_PORT=$VITE_REVERB_PORT VITE_REVERB_SCHEME=$VITE_REVERB_SCHEME
RUN npm run build

# ---------- Scanner PWA ----------
FROM node:22-bookworm-slim AS scanner
WORKDIR /src
COPY scanner/package.json scanner/package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY scanner/ ./
RUN npm run build

# ---------- PHP-FPM application ----------
FROM php:8.3-fpm-bookworm AS app
ADD --chmod=0755 https://github.com/mlocati/docker-php-extension-installer/releases/latest/download/install-php-extensions /usr/local/bin/
RUN install-php-extensions pdo_mysql redis intl zip gd bcmath pcntl exif opcache sockets \
 && apt-get update && apt-get install -y --no-install-recommends default-mysql-client && rm -rf /var/lib/apt/lists/*
COPY deploy/docker/php.ini /usr/local/etc/php/conf.d/zz-kojc.ini
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
WORKDIR /var/www/html
COPY --chown=www-data:www-data app/ ./
COPY --from=vendor --chown=www-data:www-data /src/vendor ./vendor
COPY --from=web --chown=www-data:www-data /src/public/build ./public/build
RUN rm -f public/hot .env \
 && mkdir -p storage/keys storage/app/private storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
 && composer dump-autoload --optimize --no-dev --classmap-authoritative \
 && chown -R www-data:www-data storage bootstrap/cache && chmod 700 storage/keys
COPY deploy/docker/entrypoint.sh /usr/local/bin/ems-entrypoint
RUN chmod +x /usr/local/bin/ems-entrypoint
ENTRYPOINT ["ems-entrypoint"]
CMD ["php-fpm"]

# ---------- nginx (static files + reverse proxy) ----------
FROM nginx:1.27-alpine AS nginx
COPY --from=app /var/www/html/public /var/www/html/public
COPY --from=scanner /src/dist /var/www/scanner
