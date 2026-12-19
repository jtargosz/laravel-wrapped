# Contributing

Thank you for helping. Bug reports, false positives and small, focused pull requests are all welcome.

## Setup

The checks run in Docker, so you do not need PHP locally:

```bash
docker compose run --rm -T php86 sh docker/check.sh full   # Pint, PHPUnit, PHPStan on PHP 8.6
docker compose run --rm -T php81 sh docker/check.sh        # PHPUnit on PHP 8.1 (Laravel 10)
docker compose up -d --wait mysql pgsql
docker compose run --rm -T php86 sh docker/check.sh db     # MySQL 8.4 and PostgreSQL 17
docker compose run --rm -T php81 sh docker/fresh-install.sh 10   # composer require in a new Laravel 10 app
docker compose run --rm -T php86 sh docker/fresh-install.sh 13
```

With PHP installed: `composer install`, then `composer test`, `composer lint` and `composer analyse`.

## Rules for changes

- PHP 8.1 syntax and Laravel 10.48 to 13: no readonly classes, DNF types, typed constants, `#[\Override]`, `json_validate` or `Illuminate\Support\Number`.
- Tests never use the network: Packagist and OSV.dev answers are recorded in `tests/Fixtures`, and `Http::preventStrayRequests()` is on.
- Never commit a real secret, not even an expired one. Tests build fake keys at runtime with `tests/Support/FakeSecrets.php`.
- A fact is public or private. Anything about open vulnerabilities, secrets, people, file places of risks or sensitive fields is private, and a test should show it does not reach cards, Markdown or `--public`.
- The dictionaries in `resources/data` have a `verified_at` date and negative tests. When you change one, update the date and add a case that must not match.
- Texts are in `lang/en`. Keep them short and plain.
- After changing a section's data, write the demo again with `php tests/Fixtures/demo/make-snapshot.php` and check that the tests pass.

## Reporting a false positive

Use the "False positive" issue form. Describe the code or column name, not the secret: never paste a key, a token or data from a database into an issue.
