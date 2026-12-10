#!/bin/sh
set -eu

cd "$(dirname "$0")/.."

if [ "$#" -eq 0 ]; then
    set -- 8.0 8.1 8.2 8.3 8.4 8.5 8.6
fi

for php_version do
    for dependencies in highest $(if [ "$php_version" = 8.0 ]; then echo lowest; fi); do
        echo "PHP $php_version / $dependencies"
        docker run --rm -v "$PWD:/src:ro" -w /app \
            -e PHP_VERSION="$php_version" -e DEPENDENCIES="$dependencies" \
            "php:$php_version-cli-alpine" sh -eu -c '
                if ! php -m | grep -qx mbstring; then
                    apk add --no-cache oniguruma-dev >/dev/null
                    docker-php-ext-install -j2 mbstring >/dev/null
                fi

                cp -R /src/Exception /src/Generator /src/Model /src/RandomGenerator /src/Tests /app/
                cp /src/composer.json /src/phpunit.xml.dist /src/phpstan.neon.dist /app/
                curl --compressed -fsSL https://getcomposer.org/composer-stable.phar -o /tmp/composer.phar

                if [ "$DEPENDENCIES" = lowest ]; then
                    php /tmp/composer.phar update --prefer-dist --prefer-lowest --prefer-stable --no-interaction --no-progress
                else
                    php /tmp/composer.phar update --prefer-dist --no-interaction --no-progress
                fi

                php vendor/bin/phpunit
                if [ "$PHP_VERSION" != 8.0 ]; then
                    php vendor/bin/phpunit --fail-on-deprecation
                fi
                php vendor/bin/phpstan analyse --no-progress
            '
    done
done
