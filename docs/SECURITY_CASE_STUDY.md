# AgriTrack security case study

AgriTrack started as a database-systems course project. A security review of the working app found a remote code execution bug, privilege problems at sign-up and weak session and token handling. This page records the threat model, what was found, how each issue was fixed and tested, and what is still open. It covers the code in this repository; the live deployment is not described here.

## System and trust boundaries

```mermaid
flowchart LR
    B[Browser: farmer, buyer or business] -- HTTPS --> C[Caddy: TLS, bot filter]
    C -- "HTTP on the private Docker network" --> P[PHP 8 app]
    P --> D[(MariaDB)]
    P --> U[/uploads/: images only, no script execution/]
    P -. "optional" .-> G[Google OAuth]
    P -. "optional" .-> M[SMTP / Africa's Talking SMS]
```

- Everything from the browser is untrusted, including hidden form fields, IDs in URLs and uploaded files.
- Caddy is the only published service in production; the app and the database are reachable only on the Docker network.
- Google and the mail and SMS providers are trusted only for what they assert (a verified Google email, delivery).

## Threat model

| Asset | Threat | Main controls |
|---|---|---|
| Server | Uploaded file executed as code | Extension taken from the sniffed MIME type, random file name, `uploads/.htaccess` disables PHP |
| Accounts | Password guessing, credential stuffing | Per-account (5 / 15 min) and per-IP (20 / 15 min) failure limits, `password_hash` with rehash on login |
| Accounts | Takeover through password reset or Google sign-in | 256-bit single-use reset tokens stored as SHA-256, 1-hour expiry set by the database; unverified Google emails refused |
| Sessions | Fixation, theft, cross-site requests | `session_regenerate_id` on login, HttpOnly and SameSite=Lax cookies, Secure on HTTPS, CSRF token on every form including logout |
| Other users' data | Reading or changing another farmer's crops or another buyer's inquiries | Ownership in the `WHERE` clause of every query (`id = ? AND user_id = ?`), participant check on inquiry threads |
| Roles | Self-assigning a privileged role | The server accepts only `farmer` or `buyer` at registration and OAuth sign-up; `require_role()` on every role-specific page |
| Data integrity | SQL injection | PDO prepared statements everywhere; no string-built SQL with user input |
| Pages | Stored or reflected XSS | `e()` (htmlspecialchars) on every echoed value |

## OWASP Top 10 (2021) mapping

| Category | In AgriTrack | Status |
|---|---|---|
| A01 Broken Access Control | Ownership checks in SQL, `require_role()`, inquiry participant check (`App\Inquiries`) | Controlled; thread access is tested (`DatabaseTest::testOnlyTheTwoPartiesCanReadAThread`, `TokenInquiriesMigratorTest`); crop ownership is enforced in SQL but has no test yet |
| A02 Cryptographic Failures | `password_hash`, SHA-256 token hashes, HTTPS through Caddy | Controlled; HSTS is not sent yet |
| A03 Injection | Prepared statements; `e()` output encoding | Controlled; Semgrep `echoed-request` hits reviewed: integers cast with `(int)` or escaped |
| A04 Insecure Design | Upload design, token lifecycle, rate limits per account and per IP | Controlled; see the findings below |
| A05 Security Misconfiguration | Security headers, script execution off in uploads, database not published | Partly; no Content-Security-Policy yet |
| A06 Vulnerable and Outdated Components | Composer lock file, Dependabot not configured | Open: add `composer audit` to CI |
| A07 Identification and Authentication Failures | Rate limits, session regeneration, verified email required, unverified Google emails refused | Controlled |
| A08 Software and Data Integrity Failures | Versioned migrations; CI actions use version tags | Partly; pin actions to commit SHAs |
| A09 Security Logging and Monitoring Failures | `activity_log` with the client address | Controlled after the proxy fix below |
| A10 Server-Side Request Forgery | No feature fetches URLs supplied by users | Not applicable |

## Findings and fixes

### 1. Unrestricted file upload led to remote code execution (critical, fixed)

Uploads kept the client's file extension after a MIME check, so a valid GIF named `shell.php` was stored as `.php` under the web root and Apache ran it. All four upload paths now go through `App\Upload`, which derives the extension from the detected MIME type and generates a random name; `uploads/.htaccess` disables script execution as a second layer. Tests: `tests/Unit/UploadTest.php`, `DemoUploadsTest.php`. Commit `3e67be8`.

### 2. Role chosen by the client at sign-up (high, fixed)

Registration and Google sign-up handled the role incorrectly. The server now accepts only `farmer` or `buyer` from the form, whatever else is posted. Commit `33f3e93`.

### 3. Plaintext reset and verification tokens (medium, fixed)

Tokens were stored in plain text and expiry was written by PHP's clock. Migration 006 stores only SHA-256 hashes, the database sets and checks expiry, a new request retires older links and a successful reset retires all of them in one transaction. Tests: `TokenInquiriesMigratorTest.php`. Commit `70154c4`.

### 4. Session and login hardening (medium, fixed)

Per-IP-only limits let an attacker rotate addresses against one account. Limits now count per account and per IP, logout needs a POST with a CSRF token, cookies are HttpOnly and SameSite, and unverified Google emails are refused. Tests: `CsrfAndHelpersTest.php`. Commit `865e6b1`.

### 5. Every visitor shared one IP address behind Caddy (medium, fixed in this change)

In production PHP sees Caddy's address as `REMOTE_ADDR` for every request. The per-IP login limit therefore became one limit for the whole site: 20 failed logins from anyone in 15 minutes blocked every login, and the activity log recorded the proxy's address for every user. `App\ClientIp` now reads `X-Forwarded-For` only when the request came from a trusted proxy (`TRUSTED_PROXIES`), walking from the right so a client cannot inject its own address, and `X-Forwarded-Proto` gets the same check. Tests: `tests/Unit/ClientIpTest.php` (11 cases, written first and failing before the class existed).

## Still open

- No Content-Security-Policy: inline scripts and CDN assets need to be inventoried first.
- No `Strict-Transport-Security` header from Caddy.
- `composer audit` and Dependabot are not in CI; GitHub Actions are pinned to tags, not commit SHAs.
- No automated test covers crop ownership in `edit_crop.php` and `delete_crop.php`.
- Login failures reveal timing differences between existing and unknown accounts; registration already reveals whether an email is taken, so this is low impact.

## How to check

```sh
composer install
vendor/bin/phpunit --testsuite unit     # no database needed
vendor/bin/phpstan analyse
vendor/bin/phpunit                      # with MariaDB, as in CI
```
