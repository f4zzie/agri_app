# AgriTrack threat model

This page describes who uses AgriTrack, what an attacker would want from it, where the trust boundaries are and which controls stand on each boundary. The controls themselves, with the code and tests behind them, are in [security-controls.md](security-controls.md). The history of the bugs that were found and fixed is in [SECURITY_CASE_STUDY.md](../SECURITY_CASE_STUDY.md).

It covers the code in this repository and the Docker deployment it ships (`docker-compose.yml` with `docker-compose.prod.yml`). The live server's own settings are out of scope.

## Architecture and trust boundaries

```mermaid
flowchart LR
    subgraph Internet["Untrusted: the internet"]
        F[Farmer browser]
        Bu[Buyer browser]
        Bot[Scrapers and bots]
    end
    subgraph Host["Docker host"]
        C["Caddy<br/>TLS, HSTS, bot filter"]
        subgraph Net["Private Docker network"]
            A["PHP 8 app (Apache)<br/>sessions, CSRF, role checks"]
            DB[("MariaDB<br/>not published")]
            U["/uploads<br/>images only, PHP off"]
        end
    end
    G["Google OAuth"]
    M["SMTP and Africa's Talking SMS"]

    F & Bu & Bot -- "HTTPS (boundary 1)" --> C
    C -- "HTTP + X-Forwarded-For (boundary 2)" --> A
    A -- "PDO prepared statements (boundary 3)" --> DB
    A -- "validated image bytes (boundary 4)" --> U
    A -. "OAuth code exchange (boundary 5)" .-> G
    A -. "outbound only" .-> M
```

| Boundary | What crosses it | What the app trusts | What it never trusts |
|---|---|---|---|
| 1. Internet to Caddy | Every request | Nothing | Headers, cookies, form fields, URLs, file names, MIME types |
| 2. Caddy to app | Proxied requests | `X-Forwarded-For` and `X-Forwarded-Proto`, only when the direct peer is in `TRUSTED_PROXIES` | The same headers from anyone else |
| 3. App to database | Queries | The schema's own constraints and triggers | Any value that came from the request |
| 4. App to uploads | Stored images | Bytes that `finfo` identifies as JPEG, PNG, GIF or WebP | The client's file name and declared type |
| 5. App to Google | OAuth code and profile | An email Google marks as verified, the `state` value it echoes back | An unverified email |

## Actors

| Actor | Can do | Wants to |
|---|---|---|
| Anonymous visitor | Browse the marketplace, register, log in, reset a password | Take over an account, scrape farmer phone numbers, upload code |
| Buyer | Message farmers, rate a finished deal | Read other buyers' threads, change a farmer's listing, rate a deal twice |
| Farmer | Create, edit and delete their own listings, reply to buyers | Change another farmer's listing or price history, read threads they are not in |
| Someone on the same network | See traffic | Steal a session cookie or a reset link |

There is no admin role in the application. Database administration happens outside it.

## Assets

1. **The server.** Running code on it would expose everything else.
2. **Accounts and sessions.** Each one holds a name, phone number, county and role.
3. **Listings and price history.** Farmers rely on them, and buyers use the trend charts.
4. **Conversations and ratings.** These are private to the two people in a deal, and ratings feed a farmer's reputation.
5. **Reset and verification tokens.** Each is worth a whole account while it is valid.

## Threats (STRIDE)

| # | STRIDE | Threat | Control (see [controls](security-controls.md)) |
|---|---|---|---|
| T1 | Elevation | Upload a `.php` file disguised as an image and run it | C1 upload validation, C2 no execution in uploads |
| T2 | Elevation | Register with a role other than farmer or buyer | C6 server-side role allow-list |
| T3 | Spoofing | Guess or stuff passwords | C4 per-account and per-IP limits |
| T4 | Spoofing | Use a stolen or guessed reset link | C5 hashed, single-use, expiring tokens |
| T5 | Spoofing | Sign in with Google as an address you don't own | C7 verified Google email only, OAuth `state` check |
| T6 | Spoofing | Fix a session ID before the victim logs in | C3 session regeneration and cookie flags |
| T7 | Tampering | Make a logged-in user submit a form | C8 CSRF token on every form, logout included |
| T8 | Tampering / Info disclosure | Open, edit or delete another farmer's listing by changing the ID | C9 ownership in the `WHERE` clause |
| T9 | Info disclosure | Read a conversation you are not part of | C10 participant check |
| T10 | Tampering | SQL injection through any field | C11 prepared statements |
| T11 | Tampering | Stored or reflected XSS | C12 output encoding |
| T12 | Repudiation | Spoof `X-Forwarded-For` to dodge the per-IP limit or hide in the activity log | C13 trusted-proxy client IP |
| T13 | Info disclosure | Downgrade to HTTP to read cookies | C14 HTTPS with HSTS, Secure cookies |
| T14 | Denial of service | Scrapers exhausting the small server | C15 Caddy user-agent filter (a speed bump, not a defence) |
| T15 | Tampering | A vulnerable library pulled in through Composer | C16 `composer audit` in CI, Dependabot |

## Accepted risks and open items

- **No Content-Security-Policy.** Output encoding is the only XSS defence. Several pages use inline scripts, so a strict policy needs those moved into files first.
- **The user-agent filter is easy to bypass.** It only reduces noise from naive scrapers.
- **Phone numbers are visible to logged-in buyers** on a farmer's page, because contacting the farmer is the point of the app. A scraper with a buyer account can collect them.
- **No account lockout notification.** Failed logins are limited but the account owner is not told.
- **SMS has not been tested against the live provider.** Only a fake transport is tested.
