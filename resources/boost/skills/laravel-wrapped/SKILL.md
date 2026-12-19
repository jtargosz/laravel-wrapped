---
name: laravel-wrapped
description: "Use for a Laravel project's year in review and security recap with jtargosz/laravel-wrapped (php artisan wrapped). Trigger when the user asks for a year in review, wrapped, a recap, what did we ship, an annual report, a security summary, did we leak keys, SQL injection risks, health data or GDPR inventory, encryption coverage, post-quantum or quantum readiness, or wants to fix what the report found."
license: MIT
metadata:
  author: jtargosz
---

# Laravel Wrapped

`php artisan wrapped` reads the Git history, the lock files, the code and (read-only, counts only) the database, and tells the story of the year: commits, rhythm, AI pair programming, Laravel upgrades, packages, tests, and a security recap.

## Pick the output

| The user wants | Run |
|---|---|
| What to fix, or "fix the resolutions" | `php artisan wrapped --format=agent` |
| A summary to publish (blog, release notes, a client) | `php artisan wrapped --format=markdown` |
| Data for a script or a chart | `php artisan wrapped --format=json` (private) |
| Only what is safe to share, as JSON | `php artisan wrapped --format=json --public` |
| Share images for a README | `php artisan wrapped --cards=docs/wrapped` |
| To see every slide without their project | `php artisan wrapped --demo` |
| A past year or a range | `--year=2025`, or `--from=2026-01-01 --to=2026-06-30` |

The story also plays in the browser at `/wrapped` (only in the `local` environment unless the app defines the `viewWrapped` gate).

## Fixing what the report found

1. Run `php artisan wrapped --format=agent`. Read the rules at the top and keep to them.
2. Work through the fixes in order; the most urgent come first (malicious packages, secrets, high and critical advisories, code risks, sensitive data, unsupported Laravel or PHP, other advisories, cryptography).
3. Each fix has the place, the reason, the steps and a check command. A fix marked "Ask first" needs the user's yes before you start: new major versions, cipher changes, column type changes, data migrations, anything on production.
4. A fix marked "A person" is not yours: tell the user what they must do (for example revoke a key at the provider) and go on.
5. Wrapped reads the last commit. Commit the fix (ask first if the user did not ask for commits), then run the check command. `composer audit --locked` and `npm audit` read the files as they are.
6. At the end, run `php artisan wrapped --format=agent` again and report what is left.

## Never

- Rewrite Git history or force push to remove a leaked key. Replacing the key is the fix.
- Print, log or commit a secret or a value from the database. Name findings by rule, file and fingerprint.
- Run a data migration or an encryption backfill on production, or edit a production `.env`.
- Add `// wrapped-ignore <check>: <reason>` to silence a finding unless the user agrees it is a false positive.
- Put the output of `--format=agent` or `--format=json` without `--public` anywhere public: it lists open vulnerabilities, secrets and people.
- Run `--probe-tls=https://host` on a host the user did not name.

## Writing a summary

Start from `php artisan wrapped --format=markdown`. Every fact in it is public; add nothing from the agent or JSON reports. The slides about sensitive data and cryptography say "Inventory based on names and code, not a GDPR, EHDS or HIPAA audit": keep that sentence when you use them.

## When it does not work

- "dubious ownership": the note gives the `git config --global --add safe.directory ...` command for the user to run.
- A shallow clone (CI): the activity is incomplete; run `git fetch --unshallow`.
- No network: `--offline` uses the advisories saved before.
- The database should not be read: `--no-db`.
- Another repository: `--path=/path/to/repository` (the database parts are skipped).
