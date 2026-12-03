#!/bin/bash

if [ ! -s composer.lock ]; then
    echo "composer.lock is missing or empty." >&2
    exit 1
fi

rm -rf composer.phar
wget https://github.com/composer/composer/releases/latest/download/composer.phar -O composer.phar || exit 1
php composer.phar install -vvv || exit 1

php artisan v2board:install

if [ -f "/etc/init.d/bt" ]; then
  chown -R www $(pwd);
fi
