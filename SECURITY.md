# Security policy

## Reporting a vulnerability

Please report vulnerabilities privately through GitHub: open the repository's **Security** tab and choose **Report a vulnerability**. Do not open a public issue.

You will get an answer within 7 days. Fixes are released for the latest minor version.

Examples of what counts as a vulnerability in this package:

- a secret value, a database value or another private fact reaching the snapshot, a log, the page, a card, the Markdown or `--public` output;
- the `/wrapped` page opening without the `viewWrapped` gate, or text from a repository running as HTML or script on it;
- a write to the database through the read-only connection;
- data sent anywhere other than Packagist, OSV.dev or a host given with `--probe-tls`.

## What the package reads and sends

- It reads the Git history, the files of the repository and, unless `--no-db` is given, row counts of sensitive columns over a read-only database connection. Values of columns are never read into PHP.
- It sends package names and versions to Packagist and OSV.dev to look up advisories. `--offline` turns this off.
- `--probe-tls=https://host` connects to that host only.
- Snapshots are saved in `storage/app/wrapped`, which gets its own `.gitignore`.

## Findings in other projects

If Wrapped finds a leaked key or a malicious package in someone else's repository, tell its maintainers privately. Do not publish the finding.
