FROM php:8.4-cli

RUN apt-get update \
 && apt-get install -y --no-install-recommends git unzip libsqlite3-dev libicu-dev libzip-dev libonig-dev \
 && docker-php-ext-install pdo_sqlite bcmath intl zip mbstring pcntl \
 && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

# Run as the host user so files created in the bind mount are not root-owned.
ARG UID=1000
ARG GID=1000
RUN groupadd -g ${GID} app 2>/dev/null || true \
 && useradd -m -u ${UID} -g ${GID} app 2>/dev/null || true
ENV COMPOSER_HOME=/home/app/.composer
USER ${UID}:${GID}
WORKDIR /var/www/html
