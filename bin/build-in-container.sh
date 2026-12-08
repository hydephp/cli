#!/usr/bin/env sh

#
# Build the Linux executable inside a container.
#
#   docker run --rm -v "$PWD":/src -w /src \
#       php:8.4-cli-alpine sh /src/bin/build-in-container.sh
#
# The mount points matter beyond taste: static-php-cli bakes absolute paths into the
# buildroot it caches under `.build-linux`, so building the same tree at a different
# path discards that cache and reconfigures PHP from scratch.
#

set -eux

apk add --no-cache bash git curl wget unzip xz build-base autoconf automake libtool \
    pkgconf bison re2c linux-headers cmake

curl -fsSL -o /usr/local/bin/composer https://getcomposer.org/composer-stable.phar
chmod +x /usr/local/bin/composer

cd /src

export SPC_WORK_DIR=/src/.build-linux
export COMPOSER_ALLOW_SUPERUSER=1

# Composer and git both refuse a tree owned by another user, which is what a bind mount
# from the host looks like from inside the container.
git config --global --add safe.directory '*'

bash bin/build-native.sh --build=dev
