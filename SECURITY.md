# Security Policy

## Supported versions

Only the latest code on the `main` branch receives security fixes.

## Reporting a vulnerability

Please **do not** open a public issue for security problems.

1. Go to the repository's **Security** tab.
2. Click **Report a vulnerability** ([direct link](https://github.com/AndraZero121/shiroko-nn-code-php/security/advisories/new)).
3. Describe the issue, how to reproduce it, and the impact.

You can expect an acknowledgement within a few days. Once fixed, the report can be credited to you if you wish.

## Scope

| In scope | Out of scope |
|---|---|
| CSRF, XSS, injection, session handling | Messages being readable by anyone who knows the format (zero-width text is **not** encryption) |
| Input validation and limits | Chat apps removing zero-width characters |
| Information disclosure | Issues in third-party services (Google Fonts, jsDelivr, Tenor, ipwho.is) |

## Good to know

- There is no database and no user accounts.
- Only the last 10 conversions are stored, in the PHP session.
- See the in-app **Privacy policy** for details.
