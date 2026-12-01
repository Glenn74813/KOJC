# KOJC EMS — local development image (PHP 8.3 CLI + Composer + Node 22)
# Used for running artisan, composer, npm, tests and the dev server.
FROM node:22-bookworm-slim AS node

FROM php:8.3-cli-bookworm

# Helper that installs PHP extensions with their system dependencies.
ADD --chmod=0755 https://github.com/mlocati/docker-php-extension-installer/releases/latest/download/install-php-extensions /usr/local/bin/

RUN install-php-extensions pdo_mysql redis intl zip gd bcmath pcntl exif opcache sockets \
 && apt-get update && apt-get install -y --no-install-recommends git unzip default-mysql-client \
 && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer
COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -s /usr/local/lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
 && ln -s /usr/local/lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx

COPY php.ini /usr/local/etc/php/conf.d/zz-kojc.ini

# Run as the host user so files created in the container are owned by you.
ARG UID=1000
ARG GID=1000
RUN groupadd -g ${GID} dev 2>/dev/null || true \
 && useradd -m -u ${UID} -g ${GID} -s /bin/bash dev
USER dev
ENV COMPOSER_HOME=/home/dev/.composer npm_config_cache=/home/dev/.npm

WORKDIR /var/www
