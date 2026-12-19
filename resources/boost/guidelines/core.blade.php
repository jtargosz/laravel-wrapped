## Laravel Wrapped

- `jtargosz/laravel-wrapped` sums up this project's year from Git, the lock files, the code and the database: activity, Laravel upgrades and a security recap (advisories, leaked secrets, code risks, sensitive data, post-quantum readiness).
- For a year in review, a recap, a security summary or "what should we fix", run `php artisan wrapped --format=agent`, follow the rules at the top of the report and work through the fixes in its order.
- For text the user will publish (blog post, release notes, a client), use `php artisan wrapped --format=markdown`: it holds only public facts. The output of `--format=agent` and `--format=json` is private.
- Wrapped reads committed code. After a fix is committed, run the check command given with the fix.

@verbatim
```bash
php artisan wrapped --format=agent         # fixes, most urgent first
php artisan wrapped --format=markdown      # public summary
php artisan wrapped --only=code-security   # check one part again
php artisan wrapped --offline --no-db      # without network or database
php artisan wrapped --demo                 # a fictional clinic, to see every slide
```
@endverbatim
