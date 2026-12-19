# Laravel Wrapped
[![tests](https://github.com/jtargosz/laravel-wrapped/actions/workflows/tests.yml/badge.svg)](https://github.com/jtargosz/laravel-wrapped/actions/workflows/tests.yml)
[![fresh skeletons](https://github.com/jtargosz/laravel-wrapped/actions/workflows/skeletons.yml/badge.svg)](https://github.com/jtargosz/laravel-wrapped/actions/workflows/skeletons.yml)
[![Latest version](https://img.shields.io/packagist/v/jtargosz/laravel-wrapped)](https://packagist.org/packages/jtargosz/laravel-wrapped)
[![Total downloads](https://img.shields.io/packagist/dt/jtargosz/laravel-wrapped)](https://packagist.org/packages/jtargosz/laravel-wrapped)
[![PHP](https://img.shields.io/packagist/php-v/jtargosz/laravel-wrapped)](https://packagist.org/packages/jtargosz/laravel-wrapped)
[![License](https://img.shields.io/packagist/l/jtargosz/laravel-wrapped)](LICENSE)

Your Laravel project's year in review: commits, rhythm, AI pair programming, Laravel upgrades and a security recap (advisories patched, leaked secrets, SQL injection fixed, sensitive data and quantum readiness). A story in the browser, share cards, console output, Markdown and a fix list for AI agents.

<p align="center"><img src="docs/images/demo.gif" alt="The Laravel Wrapped story of Acme Health, a fictional clinic: commits, Laravel 13, patched vulnerabilities, no secrets in Git, code risks fixed, quantum readiness and badges" width="720"></p>

Everything is read from your own machine: the Git history, the lock files, the code and, read-only, row counts of your database. No account, no SaaS, no API key.

## Install

```bash
composer require --dev jtargosz/laravel-wrapped
php artisan wrapped
```

Then open `/wrapped` in the browser. Laravel 10.48 to 13 on PHP 8.1 or newer.

To see every slide before running it on your project:

```bash
php artisan wrapped --demo
```

`--demo` shows the year of Acme Health, a fictional clinic, without reading Git, the database or the network.

## What is in the story

- **Activity**: commits, active days, the busiest month and hour, streaks, nights and weekends, lines added and deleted, the hotspot file, the project's birthday, commits with an AI agent as author or co-author, bots.
- **Code and dependencies**: what you built (migrations, models, Livewire, Filament, Inertia pages and more), tests, TODOs cleared, Laravel upgrades, major package upgrades, packages added and removed.
- **Security**: Composer advisories from Packagist and npm advisories from OSV.dev, with the time to patch and the ones patched before they were published; malicious npm packages; Laravel and PHP security support; secrets committed to Git (rules from gitleaks; values are never stored); code risks found and fixed (SQL injection, mass assignment, command injection, `unserialize()`, unescaped Blade).
- **Sensitive data and quantum readiness**: see below.

Every fact is **public** or **private**. Cards, Markdown and `--public` show public facts only, and a security fact is public only as good news ("0 secrets in 2,280 commits"). Open vulnerabilities, secrets, people and the places of risks stay private.

## Outputs

| Command | What you get |
|---|---|
| `php artisan wrapped` | The story in the terminal, public slides first, then the private ones |
| `php artisan wrapped --format=markdown` | The public summary, for a blog post, release notes or a client |
| `php artisan wrapped --format=agent` | The private fix list for an AI agent, most urgent first |
| `php artisan wrapped --format=json` | Everything as JSON ([schema](resources/schema/story-v1.schema.json)); add `--public` for public facts only |
| `php artisan wrapped --cards=docs/wrapped` | SVG share cards of the public slides and a README snippet |
| `/wrapped` | The story in the browser, with "Share card" (PNG) and "Copy summary" |

## For AI agents

With [Laravel Boost](https://github.com/laravel/boost), run `php artisan boost:install` and pick Laravel Wrapped: the agent gets a short guideline and the `laravel-wrapped` skill.

Without Boost, add this to your `AGENTS.md` (or `CLAUDE.md`, `.cursor/rules`, `.github/copilot-instructions.md`):

```markdown
## Year in review and security recap

This project uses jtargosz/laravel-wrapped.

- For a year in review, a recap, a security summary or "what should we fix", run
  `php artisan wrapped --format=agent` and follow the rules at the top of the report.
- Work through the fixes in the report's order. Ask before new major versions, cipher
  changes and data migrations. A person revokes and replaces leaked keys.
- Never rewrite Git history or force push, and never print secrets or database values.
- For anything published, use `php artisan wrapped --format=markdown` only.
```

A prompt to start with: "Show our 2026 wrapped and fix the resolutions."

Each fix in the agent report has the place, the reason, the steps, a check command and what needs the user's consent ("Ask first") or a person ("A person"). The report never contains a secret or a database value: secrets are named by rule, file and a 16-character fingerprint, the database by row counts.

## Sensitive data & quantum readiness

Wrapped lists columns whose names point to sensitive data (the special categories of GDPR Art. 9 such as health, genetic and biometric data, plus national identifiers and payment data), in English and Polish. For each one it checks the model: an `encrypted` cast, `$hidden`, mass assignment, and whether the code writes it to the log. With the database available it counts, on a read-only connection, how many rows of those columns are really encrypted.

For quantum readiness it takes stock of the cryptography by category, with the dates of [NIST IR 8547](https://csrc.nist.gov/pubs/ir/8547/final) (RSA and elliptic curves deprecated after 2030, disallowed after 2035): the cipher of `APP_KEY`, password hashing, signatures (Passport, JWT libraries, `openssl_sign()`), TLS of this machine (hybrid ML-KEM needs OpenSSL 3.5) and legacy ciphers. A "harvest now, decrypt later" matrix shows, per category of sensitive data, whether it would stay safe if it were recorded today and decrypted by a quantum computer later.

**This is an inventory based on names and code, not a GDPR, EHDS or HIPAA audit.** The slides say so too.

`--probe-tls=https://host` checks whether one host you name accepts hybrid post-quantum TLS (X25519MLKEM768). It needs `openssl` 3.5 or later on the PATH, and it connects to that host only.

## Data sources and privacy

What leaves your machine:

- package names and versions, to [Packagist](https://packagist.org/apidoc#list-security-advisories) and [OSV.dev](https://osv.dev/), to look up advisories (cached for 24 hours; `--offline` uses the saved answers and sends nothing);
- a TLS handshake to the host given with `--probe-tls`, and nothing else.

What stays:

- The snapshot is saved in `storage/app/wrapped/`, which gets its own `.gitignore`, so it is not committed by accident.
- The database is read with aggregate queries on table names (`COUNT`, `LIKE` on the prefix of encrypted values). No value of a column reaches PHP, the snapshot or a log. `--no-db` turns the database off; `--connection=name` picks another connection.
- Secret values are never stored: a finding has the rule, the file, the commit and a fingerprint.

## The page and its gate

`/wrapped` is allowed by the `viewWrapped` gate. Without a gate of your own, only the `local` environment may open it. To allow others, define the gate in a service provider:

```php
use Illuminate\Support\Facades\Gate;

Gate::define('viewWrapped', fn ($user) => $user?->is_admin);
```

The page has its own Content Security Policy with no inline scripts or styles, and builds one section per request, so it stays within `max_execution_time`. Set `WRAPPED_PAGE=false` to turn it off.

## When Git says "dubious ownership"

Git refuses a repository that belongs to another user, which happens in Docker, CI and shared servers. Wrapped then shows a note with the command; run it only for a folder you trust:

```bash
git config --global --add safe.directory /path/to/your/app
```

A shallow clone (common in CI) gives an incomplete history; fetch it with `git fetch --unshallow`.

## Options

| Option | |
|---|---|
| `--year=2025`, `--from=2026-01-01 --to=2026-06-30` | The period (default: this year, or last year until 15 January) |
| `--path=/path/to/repo` | Another repository, without running that app (the database parts are skipped) |
| `--only=secrets,code-security` | Build only these sections |
| `--fresh` | Read everything again instead of reusing the snapshot |
| `--offline` | Do not ask Packagist or OSV.dev |
| `--no-db`, `--connection=name` | The database |
| `--probe-tls=https://host` | Hybrid post-quantum TLS of one host |
| `--format=console\|json\|agent\|markdown` | The output |
| `--public` | Public facts only |
| `--hide=name,people,files,numbers` | Take out more |
| `--output=file` | Write the report to a file |
| `--cards=folder`, `--card-format=og\|square\|story\|all` | Share cards |
| `--demo` | The fictional clinic |

Publish the config with `php artisan vendor:publish --tag=wrapped-config` to set the project name, card branding, secret exclusions and fingerprints you checked, and Blade helpers your team made safe (`code.blade_safe_expressions`). A finding that is safe in a way a check cannot see is silenced on its line with `// wrapped-ignore <check>: <reason>`.

## Performance

Measured on 18 December 2026 with `--fresh` for 2026 so far, PHP 8.6 in Docker on Windows (WSL 2, 4 cores), with PHP's default 128 MB memory limit. The command raises a lower limit to 512 MB, as Composer does.

| Repository | Commits in 2026 | Full run | Slowest section |
|---|---|---|---|
| [firefly-iii/firefly-iii](https://github.com/firefly-iii/firefly-iii) | 2,225 | 34 s | code risks, 11.6 s |
| [pixelfed/pixelfed](https://github.com/pixelfed/pixelfed) | 3,922 | 27 s | code risks, 10.3 s |
| [BookStackApp/BookStack](https://github.com/BookStackApp/BookStack) | 363 | 8 s | code risks, 2.2 s |
| [filamentphp/demo](https://github.com/filamentphp/demo) | 98 | 4 s | code risks, 0.7 s |

The page builds one section per request, so a step takes as long as its section above. Open advisories matched `composer audit --locked` on all four.

## Credits

- Secret rules ported from [gitleaks](https://github.com/gitleaks/gitleaks) (MIT).
- Code checks from laravel-scorecard.
- Advisories from [Packagist](https://packagist.org/) and [OSV.dev](https://osv.dev/).
- [Inter](https://rsms.me/inter/) by Rasmus Andersson (SIL Open Font License 1.1), embedded in the cards.

## License

MIT. See [LICENSE](LICENSE), [CHANGELOG](CHANGELOG.md), [SECURITY](SECURITY.md) and [CONTRIBUTING](CONTRIBUTING.md).
