# SPDX-License-Identifier: AGPL-3.0-or-later
# The gate's PHP image: PHP 8.3 CLI (the oldest version the plugin supports), pcov for coverage, unzip, git and Composer.
# Built per job, removed after.
FROM docker.io/library/php:8.3-cli
RUN apt-get update \
 && apt-get install -y --no-install-recommends git unzip $PHPIZE_DEPS \
 && pecl install pcov \
 && docker-php-ext-enable pcov \
 && apt-get purge -y $PHPIZE_DEPS && apt-get autoremove -y && rm -rf /var/lib/apt/lists/* /tmp/pear
COPY --from=docker.io/library/composer:2 /usr/bin/composer /usr/bin/composer
