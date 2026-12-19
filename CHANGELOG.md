# Changelog

All notable changes to this package are listed here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the package uses [Semantic Versioning](https://semver.org/).

## [Unreleased]

## [0.1.1] - 2026-12-19

### Added

- A demo GIF in the README and share cards of four open-source Laravel apps.
- Badges for the tests, fresh skeletons, Packagist version, downloads, PHP version and license.

### Fixed

- The console snapshot test on Windows, where PHP writes CRLF line endings.

## [0.1.0] - 2026-12-18

The first release.

### Added

- `php artisan wrapped`: the year in review of a Laravel project from its Git history, lock files, code and database. Options for the period (`--year`, `--from`, `--to`), another repository (`--path`), single sections (`--only`), `--fresh`, `--offline`, `--no-db`, `--connection` and `--probe-tls`.
- Activity: commits, active days, rhythm heatmap, streaks, nights and weekends, lines added and deleted, hotspots, project birthday, AI agents as authors or co-authors, bots.
- Codebase and dependencies: what was built (migrations, models, Livewire, Filament and more), tests, TODOs, Laravel upgrades, major package upgrades, packages added and removed.
- Security recap: Composer advisories from Packagist and npm advisories from OSV.dev with time to patch, malicious npm packages, Laravel and PHP security support, leaked secrets (rules from gitleaks, values never stored), code risks copied from laravel-scorecard (SQL injection, mass assignment, command injection, unserialize, unescaped Blade) with "found and fixed" per period.
- Sensitive data and quantum readiness: an inventory of sensitive fields by name, encryption in models and in the database (row counts only, on a read-only connection), logging leaks, cryptography by category with NIST IR 8547 dates, and a "harvest now, decrypt later" matrix.
- Outputs: the story at `/wrapped` (behind the `viewWrapped` gate, strict CSP), console, JSON (`resources/schema/story-v1.schema.json`), Markdown (`--format=markdown`, public facts only), a fix list for AI agents (`--format=agent`) and SVG share cards (`--cards`).
- Every fact is public or private: cards, Markdown and `--public` show public facts only; `--hide` takes out names, people, files or numbers.
- Laravel Boost guideline and the `laravel-wrapped` skill.
- `--demo`: the year of a fictional clinic, without Git, database or network.

[Unreleased]: https://github.com/jtargosz/laravel-wrapped/compare/v0.1.1...HEAD
[0.1.1]: https://github.com/jtargosz/laravel-wrapped/compare/v0.1.0...v0.1.1
[0.1.0]: https://github.com/jtargosz/laravel-wrapped/releases/tag/v0.1.0
