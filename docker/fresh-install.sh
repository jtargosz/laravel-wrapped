#!/bin/sh
# Installs the package into a fresh Laravel skeleton the way a user does
# (composer require --dev), then checks the command, the JSON and the page.
# Everything happens in /tmp inside the container. From the package root:
#   docker compose run --rm -T php81 sh docker/fresh-install.sh 10
#   docker compose run --rm -T php86 sh docker/fresh-install.sh 13
set -eu

major="${1:?Laravel major version, e.g. 10}"
package=/tmp/package
app=/tmp/fresh-l$major

step() { printf '\n== %s\n' "$1"; }

step "Copy the package without vendor/ and build/"
rm -rf "$package" "$app"
mkdir -p "$package"
tar -C /app --exclude=./vendor --exclude=./build --exclude=./.phpunit.cache -cf - . | tar -C "$package" -xf -

step "Create Laravel $major"
# Composer 2.9+ blocks versions with advisories, which is every Laravel 10
# today. A real L10 app has its lock file already, so only the skeleton
# is created with the block off; the require below uses the default policy.
composer config --global policy.advisories.block false
composer create-project --no-interaction --no-progress --prefer-dist "laravel/laravel:^$major.0" "$app" >/dev/null 2>&1
composer config --global --unset policy.advisories.block
cd "$app"
php artisan --version

step "composer require --dev jtargosz/laravel-wrapped"
composer config repositories.wrapped "{\"type\": \"path\", \"url\": \"$package\"}"
composer require --dev --no-interaction --no-progress "jtargosz/laravel-wrapped:@dev" 2>&1 | tail -n 3

git init -q
git add -A
git -c user.name=Fresh -c user.email=fresh@example.com commit -qm "Fresh Laravel $major"

step "php artisan wrapped --offline"
php artisan wrapped --offline

step "JSON is valid and public"
php artisan wrapped --offline --format=json --public > /tmp/public.json
php -r '$s = json_decode(file_get_contents("/tmp/public.json"), true, 512, JSON_THROW_ON_ERROR); if ($s["public"] !== true) { exit(1); } echo count($s["slides"]), " public slides\n";'

step "Markdown and agent report"
php artisan wrapped --offline --format=markdown | head -n 3
php artisan wrapped --offline --format=agent | grep -E '^## ' || true

step "GET /wrapped"
php artisan serve --host=127.0.0.1 --port=8123 > /tmp/serve.log 2>&1 &
server=$!
trap 'kill $server 2>/dev/null || true' EXIT
php -r '
for ($i = 0; $i < 50; $i++) {
    $body = @file_get_contents("http://127.0.0.1:8123/wrapped");
    if ($body !== false) {
        $status = $http_response_header[0] ?? "";
        echo $status, ", ", strlen($body), " bytes\n";
        exit(str_contains($status, " 200") && str_contains($body, "Laravel Wrapped") ? 0 : 1);
    }
    usleep(200000);
}
echo "The server did not answer\n";
exit(1);
'

step "OK: Laravel $major"
