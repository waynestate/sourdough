# The smoke gate image for scripts/smoke-shape.sh: php 8.6, composer 2 and
# node 22 in one place, so a shape can be baked and checked identically
# everywhere. Tags are pinned; bump them deliberately.
FROM php:8.6.0-cli-trixie@sha256:9bc69093cdff73d2dcf12bc34f4c308b8496a27dc3e6a4d0c332877289c6bf13

# git lets Composer fall back to source installs; ca-certificates and curl
# are needed by Composer itself; unzip lets Composer open dist archives,
# since the php base image ships without the zip extension. mbstring is built
# because the php 8.6 base image ships without it and Composer's platform
# check for Laravel and PHPUnit needs it.
RUN apt-get update \
    && apt-get install -y --no-install-recommends ca-certificates curl git unzip libonig-dev \
    && docker-php-ext-install -j"$(nproc)" mbstring \
    && rm -rf /var/lib/apt/lists/*

# Composer 2, the same pin the CI files use.
COPY --from=composer:2.11.1@sha256:8de2184c6de224f4689e8f80ed5f5edaf0030b6b8b7839a22a2bcb6722ac87d0 /usr/bin/composer /usr/local/bin/composer

# Node 22 straight from the official multiarch image: the binary plus the npm
# module it drives, then the same shims the node image ships.
COPY --from=node:22.23.5-trixie@sha256:c103d7b5aa3bf627c8b98db941d52556f04e0b5d9352b3d7b6391245d26620f8 /usr/local/bin/node /usr/local/bin/node
COPY --from=node:22.23.5-trixie@sha256:c103d7b5aa3bf627c8b98db941d52556f04e0b5d9352b3d7b6391245d26620f8 /usr/local/lib/node_modules/npm /usr/local/lib/node_modules/npm
RUN ln -s ../lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
    && ln -s ../lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx

# The container runs as root; tell Composer so instead of fighting it.
ENV COMPOSER_ALLOW_SUPERUSER=1
