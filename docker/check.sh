#!/bin/sh
# Runs the local checks inside a container. Usage: sh docker/check.sh [full|db]
#   full  also runs Pint and PHPStan (use on the newest PHP only)
#   db    runs only the MySQL and PostgreSQL tests; start the databases first:
#         docker compose up -d --wait mysql pgsql
cd /app || exit 2
status=0

if [ "$1" = "db" ]; then
    export WRAPPED_TEST_MYSQL_HOST=mysql WRAPPED_TEST_MYSQL_DATABASE=wrapped \
        WRAPPED_TEST_MYSQL_USERNAME=wrapped WRAPPED_TEST_MYSQL_PASSWORD=wrapped
    export WRAPPED_TEST_PGSQL_HOST=pgsql WRAPPED_TEST_PGSQL_DATABASE=wrapped \
        WRAPPED_TEST_PGSQL_USERNAME=wrapped WRAPPED_TEST_PGSQL_PASSWORD=wrapped
    vendor/bin/phpunit --group db || status=1
    exit $status
fi

if [ "$1" = "full" ]; then
    vendor/bin/pint --test || status=1
fi

vendor/bin/phpunit || status=1

if [ "$1" = "full" ]; then
    vendor/bin/phpstan analyse --no-progress --memory-limit=-1 || status=1
fi

exit $status
