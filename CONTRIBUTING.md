# Contributing to ShirokoLang

Thanks for helping out! Every kind of contribution is welcome, from a typo fix to a whole new language.

> [!TIP]
> New here? Look for issues labelled `good first issue`, or open one to say what you would like to work on before you start.

## Ways to contribute

| I want to… | How |
|---|---|
| Report a bug | [Open a bug report](https://github.com/AndraZero121/shiroko-nn-code-php/issues/new?template=bug_report.yml) |
| Suggest a feature | [Open a feature request](https://github.com/AndraZero121/shiroko-nn-code-php/issues/new?template=feature_request.yml) |
| Add or improve a translation | Edit the `T` dictionary in `index.php` (see [Translations](#translations)) |
| Improve docs | Edit `README.md` or this file, then open a pull request |
| Report a security issue | Follow [`SECURITY.md`](SECURITY.md), please **do not** open a public issue |

## Development setup

You only need **PHP 8.0+** with `mbstring` and **Git**. There is no build step and no Composer.

```bash
# 1. Fork on GitHub, then clone your fork
git clone https://github.com/<your-username>/shiroko-nn-code-php.git
cd shiroko-nn-code-php
git remote add upstream https://github.com/AndraZero121/shiroko-nn-code-php.git

# 2. Run it (Linux, macOS, Windows/WSL)
php -S localhost:8000
```

See the [Installation section](README.md#-installation) of the README for OS-specific instructions and Docker.

## Project layout

Everything lives in `index.php`, in this order:

| Section | What it does |
|---|---|
| `ShirokoCode` | Encode / decode / random text |
| `ConversionHistory` | Session-based history and editor state |
| `detectLang()` | Language detection (cookie, CDN header, IP lookup, `Accept-Language`) |
| AJAX block | `POST` endpoints returning JSON |
| HTML | Markup styled with Tailwind CSS v4 utilities |
| `<script>` | `T` translations dictionary, then the UI logic |

## Workflow

```bash
git fetch upstream && git checkout -b feat/short-description upstream/main
# …make your changes…
php -l index.php            # must print: No syntax errors detected
git commit -m "feat: short description"
git push origin feat/short-description
```

Then open a pull request against `main` and fill in the template.

### Branch and commit names

We use [Conventional Commits](https://www.conventionalcommits.org):

| Prefix | Use for | Branch example |
|---|---|---|
| `feat:` | New feature | `feat/export-history` |
| `fix:` | Bug fix | `fix/decode-emoji` |
| `docs:` | Documentation only | `docs/linux-install` |
| `style:` | Visual or formatting change, no logic | `style/mobile-header` |
| `refactor:` | Code change that is neither a fix nor a feature | `refactor/history-class` |
| `chore:` | Tooling and maintenance | `chore/issue-templates` |

## Coding guidelines

**PHP**
- Keep `declare(strict_types=1);` and type hints.
- Never trust input: validate, limit length, and compare tokens with `hash_equals()`.
- Return error **codes** (for example `no_message`), never user-facing sentences. The browser translates them.
- No new dependencies unless there is a strong reason.

**JavaScript**
- Vanilla JS only. Escape anything inserted with `innerHTML` (use the `esc()` helper).
- Respect `prefers-reduced-motion` (`motionOn` guards every animation).

**UI**
- Use Tailwind utilities and the colour tokens (`bg-surface`, `text-sub`, `text-accent`, and so on), not hard-coded colours.
- Every change must look right in **light and dark** mode.
- Check at **360px** wide: no horizontal scroll, tap targets at least 36px.
- Give icon-only buttons a label (`data-ia="title:key;aria-label:key"`).

### Translations

All visible text lives in the `T` dictionary as `key: ['Indonesia', 'English', '日本語']`.

1. Never hard-code text in HTML or JS. Add a key and use `data-i="key"` or `t('key')`.
2. Provide **all three** languages for every key.
3. Adding a new language? Update `SUPPORTED_LANGS`, `detectLang()`, `IDX`, `LANG_META`, `FLAGS`, and add a value to every row of `T`.

## Testing checklist

There is no automated test suite yet, so please run through this before opening a PR:

- [ ] `php -l index.php` passes
- [ ] Encode then decode round-trips, including kanji and emoji (for example `Hi 日本 😀`)
- [ ] Switching Encode / Decode animates smoothly and keeps the text
- [ ] Erase clears text and result, and stays clear after a refresh
- [ ] History: load an entry, delete one entry, clear all
- [ ] Language menu switches ID / EN / JA without a reload
- [ ] Light and dark mode both look right
- [ ] Mobile width (360px): no sideways scrolling
- [ ] Browser console shows no errors

Quick server-side round trip:

```bash
php -S 127.0.0.1:8000 &
# open the page once to get a session and CSRF token, then POST action=encode / action=decode
```

## Pull request tips

- Keep PRs focused: one change, one PR.
- Add screenshots or a short screen recording for any UI change (light **and** dark, desktop **and** mobile).
- Link the issue it closes with `Closes #123`.
- Be patient and kind. Reviews are done in spare time.

## Licensing

By contributing you agree that your work is released under the project's [MIT License](LICENSE).

Please also read the [Code of Conduct](CODE_OF_CONDUCT.md).
