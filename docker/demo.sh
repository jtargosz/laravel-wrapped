#!/bin/sh
# Builds a demo repository in /tmp and runs Wrapped on it.
# Usage: docker compose run --rm -T php86 sh docker/demo.sh [extra wrapped options]
cd /app || exit 2

demo=/tmp/wrapped-demo/acme-shop
php docker/demo-repo.php "$demo" > /dev/null || exit 2

echo "\$ php vendor/bin/testbench wrapped --path=$demo $*"
php vendor/bin/testbench wrapped --path="$demo" "$@"
echo "exit code $?"

echo
echo "\$ php vendor/bin/testbench wrapped --path=$demo --format=json --public --output=/tmp/wrapped-demo/public.json $*"
php vendor/bin/testbench wrapped --path="$demo" --format=json --public --output=/tmp/wrapped-demo/public.json "$@"
php docker/validate-json.php /tmp/wrapped-demo/public.json
if grep -q -e 'Ada Lovelace' -e 'Bob Builder' -e 'acme-shop' /tmp/wrapped-demo/public.json; then
    echo "LEAK: the public JSON contains a person or a local path"
else
    echo "The public JSON has no people and no local paths."
fi

empty=/tmp/wrapped-demo/no-repo
mkdir -p "$empty"
echo
echo "\$ php vendor/bin/testbench wrapped --path=$empty"
php vendor/bin/testbench wrapped --path="$empty"
echo "exit code $?"
