<div align="center">

# ShirokoLang

<img src="https://media1.tenor.com/m/ropc7R3ldMkAAAAC/shiroko-iwak.gif" width="200" height="200" alt="Shiroko">

**Hide messages behind "Nn". Zero-width Unicode text encoder / decoder, written in PHP.**

![PHP](https://img.shields.io/badge/PHP-8.0%2B-777BB4?logo=php&logoColor=white)
![Tailwind CSS](https://img.shields.io/badge/Tailwind_CSS-v4-38BDF8?logo=tailwindcss&logoColor=white)
![i18n](https://img.shields.io/badge/i18n-ID_%7C_EN_%7C_JA-0ea5e9)
![License](https://img.shields.io/badge/License-MIT-blue)

[Overview](#-overview) | [Features](#-features) | [How it works](#-how-it-works) | [Installation](#-installation) | [Usage](#-usage) | [Configuration](#-configuration) | [API](#-endpoints) | [Security](#-security--privacy) | [Contributing](#-contributing)

</div>

---

## 📝 Overview

ShirokoLang turns ordinary text into a string of **invisible zero-width characters** hidden behind the marker `Nn` (Shiroko's famous line from Blue Archive), and reads it back again. Copy the result, send it anywhere, and only `Nn` shows on screen.

> [!NOTE]
> This is a fun, themed project. Zero-width characters **hide** a message, they do not **protect** it. Anyone who knows the format can decode it, so never use it for passwords or other sensitive data.

## 🌟 Features

| | Feature | Details |
|---|---|---|
| 🔐 | **Encode / Decode** | Text to ShirokoLang code and back, with full Unicode support (kanji, emoji, and so on) |
| 🔄 | **Swap direction** | Move the result into the input and flip the mode in one click |
| 🎲 | **Random text** | Fills the input with 12 random characters to try the encoder |
| 🧹 | **Clear** | Erases the text *and* the result, and stays clean after a refresh |
| 📜 | **History** | Last 10 conversions, load any of them back, delete one or all |
| 🌍 | **Auto language** | Indonesian, English, and Japanese, picked from the visitor's IP country (manual override available) |
| 🌗 | **Light / dark mode** | Follows the system theme, remembers your choice |
| 📱 | **Mobile first** | Stacked panels, 16px inputs (no iOS zoom), safe-area aware overlays, large touch targets |
| 📖 | **Built-in guide** | An interactive "behind the scenes" demo that follows the letter you type |
| 🛡️ | **Hardened backend** | CSRF token, escaped output, input limits, session-only storage |

## 🔧 How it works

Every character is converted to its Unicode code point, written as binary (at least 16 bits), and each bit is swapped for an invisible character:

| Bit | Character | Code point |
|:---:|---|---|
| `0` | Zero Width Space (ZWSP) | `U+200B` |
| `1` | Zero Width Non-Joiner (ZWNJ) | `U+200C` |

Each character becomes one **token**: `Nn` followed by its hidden bits. Tokens are separated by a space and the whole message ends with `Sensei...`.

```text
Input   : Hi
H = U+0048 = 0000000001001000
i = U+0069 = 0000000001101001

Output  : Nn‹0000000001001000› Nn‹0000000001101001› Sensei...
          └─ ‹…› is invisible in reality, only "Nn Nn Sensei..." is shown
```

| Property | Value |
|---|---|
| Visible part | `Nn` per character, plus `Sensei...` at the end |
| Hidden size | 16 invisible characters per character (more for emoji and rare symbols) |
| Max input | 2000 characters |
| Decoder | Ignores any token that does not start with `Nn`, so extra text around the code is harmless |

> [!TIP]
> Some chat apps strip zero-width characters. If decoding fails, make sure the code was copied in full, from the first `Nn` to `Sensei...`.

### Built with

| Layer | Technology |
|---|---|
| Backend | PHP 8.0+ (single file, no database, no Composer) |
| Styling | [Tailwind CSS v4](https://tailwindcss.com) (browser build) |
| Animation | [Motion](https://motion.dev) |
| Icons | [Lucide](https://lucide.dev) |
| Fonts | Instrument Sans, Noto Sans JP, JetBrains Mono (Google Fonts) |

## 🚀 Installation

### Requirements

| Requirement | Needed | Notes |
|---|:---:|---|
| PHP 8.0+ | ✅ | Tested on PHP 8.3 |
| `mbstring` extension | ✅ | Used for Unicode-safe string handling |
| PHP sessions | ✅ | Stores CSRF token and history |
| `curl` or `allow_url_fopen` | ➖ | Only for the IP-based language lookup (falls back to the browser language) |
| Modern browser, JavaScript, cookies | ✅ | |

### Quick start

```bash
git clone https://github.com/AndraZero121/shiroko-nn-code-php.git
cd shiroko-nn-code-php
php -S localhost:8000
```

Then open <http://localhost:8000>.

### Using a local web server

Copy the folder into your web root and open it in the browser:

| Stack | Web root | URL |
|---|---|---|
| XAMPP | `C:\xampp\htdocs\` | `http://localhost/shiroko-nn-code-php` |
| Laragon | `C:\laragon\www\` | `http://localhost/shiroko-nn-code-php` |
| Apache | `C:\Apache24\htdocs\` | `http://localhost/shiroko-nn-code-php` |

### Project structure

```text
shiroko-nn-code-php/
├── index.php    # Backend (codec, history, language detection, JSON endpoints) + UI
├── README.md
└── LICENSE
```

## 💡 Usage

| Step | Encode | Decode |
|:---:|---|---|
| 1 | Select **Encode** and type your message | Select **Decode** and paste the code you received |
| 2 | Click **Encode message** or press `Ctrl` + `Enter` | Click **Decode message** |
| 3 | Copy the result and send it | The original message appears on the right |

Other controls:

- `⇅ / ⇄` swaps direction and moves the result into the input.
- The eraser clears both panels. The conversion stays in **History**.
- **History** (clock icon) lets you reload an entry, delete one entry, or clear everything.
- The flag menu switches language. Your choice is remembered in a cookie.

## 🧩 Configuration

All settings live in `index.php`:

| Setting | Location | Default |
|---|---|---|
| Max input length | `ShirokoCode::MAX_CHARS` | `2000` |
| History size | `ConversionHistory::MAX` | `10` |
| Random text length | `ShirokoCode::randomText(12)` | `12` |
| Supported languages | `SUPPORTED_LANGS` | `id`, `en`, `ja` |
| Country to language map | `detectLang()` | `ID` → `id`, `JP` → `ja`, others → `en` |

### Language detection

The first rule that matches wins:

| Priority | Source | Notes |
|:---:|---|---|
| 1 | `lang` cookie | Set when the visitor picks a language manually |
| 2 | Session cache | Avoids repeated lookups |
| 3 | CDN country header | `CF-IPCountry`, `X-Vercel-IP-Country`, or `CloudFront-Viewer-Country` |
| 4 | IP lookup | [ipwho.is](https://ipwho.is) over HTTPS, 2 second timeout, private IPs skipped |
| 5 | `Accept-Language` | Browser language |
| 6 | Fallback | English |

> [!NOTE]
> On `localhost` the IP is private, so detection falls back to the browser language.

<details>
<summary><b>Add a new language</b></summary>

1. Add the code to `SUPPORTED_LANGS` and map its country in `detectLang()`.
2. In the script block, add an entry to `IDX`, `LANG_META`, and `FLAGS`.
3. Add one more value to every row of the `T` dictionary (the order is `[id, en, ja, …]`).
4. The language menu is generated from `LANG_META`, so no HTML change is needed.

</details>

## 📡 Endpoints

The UI talks to `index.php` with `POST` requests (`application/x-www-form-urlencoded`). Every request needs a valid `csrf_token`.

| `action` | Extra params | Result |
|---|---|---|
| `encode` | `text` | ShirokoLang code |
| `decode` | `text` | Original message |
| `random` | none | Random plain text |
| `deleteHistory` | `index` | Removes one history entry |
| `clearHistory` | none | Removes all history entries |
| `clearEditor` | none | Forgets the last text and result (history is kept) |

```jsonc
// success
{ "status": "success", "result": "Nn… Sensei...", "history": [ /* last 10 */ ] }

// error
{ "status": "error", "code": "no_message" }
```

<details>
<summary><b>Error codes</b></summary>

| Code | Meaning |
|---|---|
| `empty_text` | Nothing to encode |
| `too_long` | Over the 2000 character limit |
| `empty_code` | Nothing to decode |
| `no_message` | No hidden message found in the input |
| `csrf` | Missing or expired security token (reload the page) |
| `unknown_action` | Unsupported `action` |
| `server` | Unexpected server error |

</details>

## 🔐 Security & privacy

| Area | What is done |
|---|---|
| CSRF | Per-session token, compared with `hash_equals()` |
| Sessions | `HttpOnly`, `SameSite=Lax`, and `Secure` automatically on HTTPS |
| Output | HTML is escaped, and data embedded in the page uses `JSON_HEX_*` flags |
| Input | Length limit, strict types, code point validation while decoding |
| Storage | No database. Only the last 10 conversions live in the PHP session |
| Third parties | Google Fonts, jsDelivr, Tenor (assets), ipwho.is (only when the CDN gives no country) |
| Tracking | No analytics, no ads |

The in-app **Privacy policy** and **Terms and license** pages describe the same details for visitors.

## 🧰 Troubleshooting

| Problem | Likely cause | Fix |
|---|---|---|
| `Call to undefined function mb_str_split()` | `mbstring` is disabled | Enable `extension=mbstring` in `php.ini` |
| "Session expired" toast | CSRF token no longer matches | Reload the page |
| Decode says no hidden message | The code was copied partially, or the app removed zero-width characters | Copy the full code, or send it as a file or code block |
| Always English on localhost | Private IP, no country available | Expected, use the language menu |
| Language never auto-detects on hosting | `curl` and `allow_url_fopen` both disabled | Enable one of them, or rely on the CDN country header |

## 🤝 Contributing

1. Fork the repository
2. Create a feature branch: `git checkout -b feature/amazing-feature`
3. Commit your changes: `git commit -m "Add amazing feature"`
4. Push the branch: `git push origin feature/amazing-feature`
5. Open a Pull Request

## 📜 License

Distributed under the **MIT License**. See [`LICENSE`](LICENSE) for details.

> [!IMPORTANT]
> Shiroko and related artwork belong to their respective rights holders (Blue Archive, Nexon Games). This is an **unofficial fan project** and is not affiliated with them.

## 🙏 Acknowledgments

- Inspired by [@Ernestoyoofi's Shiroko Nn Code](https://ernestoyoofi.github.io/shiroko-nn-code)
- The Blue Archive community
- The [Tailwind CSS](https://tailwindcss.com), [Motion](https://motion.dev), and [Lucide](https://lucide.dev) teams

## 👤 Author

**AndraZero121**

| | |
|---|---|
| Website | [andrazero121.my.id](https://andrazero121.my.id) |
| GitHub | [@AndraZero121](https://github.com/AndraZero121) |
| Instagram | [@andrazero121](https://www.instagram.com/andrazero121) |

---

<div align="center">

Made with 💖 by AndraZero121

© 2025-2026 ShirokoLang. Released under the MIT License.

</div>
