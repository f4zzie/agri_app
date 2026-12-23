# AgriTrack security controls

Each control below names the code that enforces it and the test or CI step that checks it. A control with no automated check says so. The threats these controls answer are in [threat-model.md](threat-model.md).

## Controls

| ID | Control | Where it is enforced | How it is checked |
|---|---|---|---|
| C1 | Upload validation: the file type comes from the bytes (`finfo`), the extension from that type, the name is random, and size is capped | `src/Upload.php` (`validateImage`, `storeImage`, `isSafeStoredName`) | `tests/Unit/UploadTest.php`: `testExtensionComesFromContentNotFileName`, `testRejectsNonImageEvenWithImageExtension`, `testRejectsOversizedFiles`, `testOnlyGeneratedNamesAreTreatedAsStoredFiles` |
| C2 | No script execution in uploads | `public/uploads/.htaccess` (PHP engine off, script extensions denied, no indexes) | No automated check |
| C3 | Session hardening: new ID at login, strict mode, HttpOnly and SameSite=Lax cookies, Secure over HTTPS | `config.php` (`login_user`, session cookie setup) | CI "Session cookie is Secure over HTTPS" step on the Caddy stack |
| C4 | Login limits: 5 failures per account and 20 per IP in 15 minutes; `password_hash` with rehash on login | `public/login.php` | Not covered by an automated test |
| C5 | Reset and verification tokens: 256-bit, stored as SHA-256, single use, 1-hour expiry set by the database, older links retired | `src/Token.php`, `public/forgot_password.php`, `public/reset_password.php` | `tests/Unit/TokenInquiriesMigratorTest.php` |
| C6 | Role allow-list at sign-up (`farmer` or `buyer` only) and `require_role()` on role pages | `public/register.php`, `public/oauth_google.php`, `includes/auth_check.php` | Smoke test: a buyer is refused the farmer's edit page |
| C7 | Google sign-in: random `state` checked on return; unverified Google emails refused | `public/oauth_google.php` | No automated check (needs Google) |
| C8 | CSRF token on every state-changing form, logout included; an empty token never matches | `config.php` (`csrf_token`, `csrf_is_valid`, `csrf_verify`) | `tests/Unit/CsrfAndHelpersTest.php`: `testValidation`, `testEmptyTokenNeverValidatesAgainstEmptySession` |
| C9 | Listing ownership in SQL (`WHERE id = ? AND user_id = ?`) for view, edit and delete | `public/edit_crop.php`, `public/delete_crop.php` | Smoke test (`tests/smoke.sh`): a buyer and a second farmer are refused the edit page, and the second farmer's edit and delete leave the listing unchanged |
| C10 | Conversations readable only by their buyer and farmer; one rating per deal | `src/Inquiries.php` (`findForUser`, `canRate`) and database constraints | `tests/Integration/DatabaseTest.php`: `testOnlyTheTwoPartiesCanReadAThread`, `testRatingsAreOnePerDealAndOneToFive` |
| C11 | Prepared statements for every query with user input | PDO throughout | PHPStan in CI; manual review |
| C12 | Output encoding with `e()` (htmlspecialchars) on every echoed value | `includes/helpers.php` | `tests/Unit/CsrfAndHelpersTest.php`: `testEscaping` |
| C13 | Client IP from `X-Forwarded-For` only when the direct peer is a trusted proxy, walking the chain from the right | `src/ClientIp.php`, `client_ip()` in `config.php` | `tests/Unit/ClientIpTest.php` (11 tests); CI step "the app sees the client IP, not Caddy's" |
| C14 | HTTPS only in production, with HSTS (one year); baseline headers on every page (`nosniff`, `X-Frame-Options: DENY`, referrer and permissions policies) | `docker/Caddyfile`, `config.php` | CI steps "HTTP redirects to HTTPS" and "HTTPS responses carry HSTS" |
| C15 | Network exposure: only Caddy publishes ports; the app and MariaDB stay on the Docker network | `docker-compose.prod.yml` | CI step "Only Caddy is published" |
| C16 | Dependency advisories fail the build; weekly Dependabot updates for Composer, Actions and the Docker base image | `.github/workflows/ci.yml` (`composer audit --locked`), `.github/dependabot.yml` | Runs on every push |
| C17 | Demo accounts cannot be logged into with a password when `DEMO_MODE=1`, and the demo reset empties uploads | `src/Demo.php`, `bin/reset_demo.php` | `tests/Unit/DemoTest.php`, `tests/Unit/DemoUploadsTest.php`, CI "Demo account password is locked" |

## OWASP Top 10 (2021)

| Category | Controls | Status |
|---|---|---|
| A01 Broken Access Control | C6, C9, C10 | Controlled and tested. Listing ownership is tested end to end by the smoke test. |
| A02 Cryptographic Failures | C3, C5, C14 | Controlled. Passwords use `password_hash`, tokens are stored hashed, HSTS is sent. |
| A03 Injection | C11, C12 | Controlled. No Content-Security-Policy yet, so encoding is the only XSS layer. |
| A04 Insecure Design | C1, C4, C5 | Controlled. See the [case study](../SECURITY_CASE_STUDY.md) for the upload redesign. |
| A05 Security Misconfiguration | C2, C14, C15 | Partly. Content-Security-Policy is still missing. |
| A06 Vulnerable and Outdated Components | C16 | Controlled. `composer audit` found eight PHPMailer and two masterminds/html5 advisories; both were upgraded (PHPMailer 7.5.0, html5 2.13.0) and the build now fails on new ones. |
| A07 Identification and Authentication Failures | C3, C4, C5, C7 | Controlled. The login limits have no automated test. |
| A08 Software and Data Integrity Failures | C16, versioned migrations | Controlled. GitHub Actions are pinned to commit SHAs, and Dependabot proposes updates. |
| A09 Security Logging and Monitoring Failures | C13, `activity_log` | Controlled for attribution. Nothing alerts on repeated failures. |
| A10 Server-Side Request Forgery | None needed | Not applicable: no feature fetches a URL a user supplies. |

## Gaps worth closing next

1. Add a Content-Security-Policy once the inline scripts in `dashboard.php`, `index.php` and `price_trends.php` move into files.
2. Add an integration test for the login limits (C4).
3. Pin the `php:8.3.36-apache` and `composer:2.8` base images to digests (Dependabot's Docker updates would keep it current).
