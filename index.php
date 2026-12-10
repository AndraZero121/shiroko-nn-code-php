<?php
declare(strict_types=1);

if (session_status() === PHP_SESSION_NONE) {
    session_set_cookie_params([
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    ]);
    session_start();
}
$_SESSION['csrf_token'] ??= bin2hex(random_bytes(32));

/**
 * ShirokoLang: binary -> zero-width unicode codec.
 * Format per karakter: "Nn" + 16+ bit tak terlihat. Token dipisah spasi, diakhiri "Sensei...".
 */
final class ShirokoCode
{
    public const MAX_CHARS = 2000;
    private const BIT_ZERO = "\u{200B}";
    private const BIT_ONE  = "\u{200C}";

    public function encode(string $text): string
    {
        if (trim($text) === '') {
            throw new InvalidArgumentException('empty_text');
        }
        $chars = mb_str_split($text, 1, 'UTF-8');
        if (count($chars) > self::MAX_CHARS) {
            throw new InvalidArgumentException('too_long');
        }

        $tokens = array_map(static function (string $char): string {
            $bits = str_pad(decbin(mb_ord($char, 'UTF-8')), 16, '0', STR_PAD_LEFT);
            return 'Nn' . strtr($bits, ['0' => self::BIT_ZERO, '1' => self::BIT_ONE]);
        }, $chars);

        return implode(' ', $tokens) . ' Sensei...';
    }

    public function decode(string $code): string
    {
        if (trim($code) === '') {
            throw new InvalidArgumentException('empty_code');
        }

        $out = '';
        foreach (preg_split('/\s+/u', trim($code), -1, PREG_SPLIT_NO_EMPTY) as $token) {
            if (!str_starts_with($token, 'Nn')) {
                continue;
            }
            $binary = strtr(mb_substr($token, 2, null, 'UTF-8'), [
                self::BIT_ZERO => '0',
                self::BIT_ONE  => '1',
            ]);
            $binary = preg_replace('/[^01]/', '', $binary) ?? '';
            if ($binary === '' || strlen($binary) > 24) {
                continue;
            }
            $cp = bindec($binary);
            if ($cp > 0x10FFFF || ($cp >= 0xD800 && $cp <= 0xDFFF)) {
                continue;
            }
            $out .= mb_chr((int)$cp, 'UTF-8');
        }

        if ($out === '') {
            throw new InvalidArgumentException('no_message');
        }
        return $out;
    }

    public function randomText(int $length = 12): string
    {
        $pool = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789!@#$%^&*()';
        $text = '';
        for ($i = 0; $i < $length; $i++) {
            $text .= $pool[random_int(0, strlen($pool) - 1)];
        }
        return $text;
    }
}

/** Riwayat disimpan di session server (bukan cookie) agar tidak kena batas 4 KB. */
final class ConversionHistory
{
    private const MAX = 10;

    public static function all(): array
    {
        return $_SESSION['history'] ?? [];
    }

    public static function add(string $type, string $input, string $output): void
    {
        $list = self::all();
        array_unshift($list, [
            'type'      => $type,
            'input'     => $input,
            'output'    => $output,
            'timestamp' => date('Y-m-d H:i'),
        ]);
        $_SESSION['history'] = array_slice($list, 0, self::MAX);
        $_SESSION['last']    = ['direction' => $type, 'input' => $input, 'output' => $output];
    }

    public static function remove(int $i): void
    {
        $list = self::all();
        if (isset($list[$i])) {
            array_splice($list, $i, 1);
        }
        $_SESSION['history'] = $list;
    }

    /** Kosongkan editor (teks + hasil) agar tidak muncul lagi setelah refresh. Riwayat tetap ada. */
    public static function clearEditor(): void
    {
        $_SESSION['last'] = ['direction' => $_SESSION['last']['direction'] ?? 'encode', 'input' => '', 'output' => ''];
    }

    public static function clear(): void
    {
        $_SESSION['history'] = [];
    }
}

const SUPPORTED_LANGS = ['id', 'en', 'ja'];

function httpGet(string $url): ?string
{
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 2, CURLOPT_CONNECTTIMEOUT => 2]);
        $r = curl_exec($ch);
        curl_close($ch);
        return is_string($r) ? $r : null;
    }
    $r = @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 2]]));
    return $r === false ? null : $r;
}

function clientIp(): string
{
    foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR'] as $key) {
        $ip = trim(explode(',', (string)($_SERVER[$key] ?? ''))[0]);
        if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP)) {
            return $ip;
        }
    }
    return '';
}

/**
 * Urutan: pilihan manual (cookie) -> cache session -> negara dari IP -> Accept-Language -> English.
 * Negara: header CDN (Cloudflare/Vercel/CloudFront) bila ada, jika tidak lookup ke ipwho.is.
 */
function detectLang(): string
{
    $manual = $_COOKIE['lang'] ?? '';
    if (in_array($manual, SUPPORTED_LANGS, true)) {
        return $manual;
    }
    if (in_array($_SESSION['geo_lang'] ?? '', SUPPORTED_LANGS, true)) {
        return $_SESSION['geo_lang'];
    }

    $cc = strtoupper((string)($_SERVER['HTTP_CF_IPCOUNTRY'] ?? $_SERVER['HTTP_X_VERCEL_IP_COUNTRY'] ?? $_SERVER['HTTP_CLOUDFRONT_VIEWER_COUNTRY'] ?? ''));
    if (!preg_match('/^[A-Z]{2}$/', $cc) || $cc === 'XX') {
        $cc = '';
        $ip = clientIp();
        if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            $data = json_decode(httpGet("https://ipwho.is/{$ip}?fields=success,country_code") ?? '', true);
            if (is_array($data) && ($data['success'] ?? false) === true) {
                $cc = strtoupper((string)($data['country_code'] ?? ''));
            }
        }
    }

    if ($cc !== '') {
        $lang = match ($cc) { 'ID' => 'id', 'JP' => 'ja', default => 'en' };
    } else {
        $al = strtolower(substr((string)($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? ''), 0, 2));
        $lang = in_array($al, SUPPORTED_LANGS, true) ? $al : 'en';
    }
    return $_SESSION['geo_lang'] = $lang;
}

// ---------- AJAX ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $flags = JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;

    if (!hash_equals($_SESSION['csrf_token'], (string)($_POST['csrf_token'] ?? ''))) {
        echo json_encode(['status' => 'error', 'code' => 'csrf'], $flags);
        exit;
    }

    $codec  = new ShirokoCode();
    $action = (string)$_POST['action'];
    $text   = (string)($_POST['text'] ?? '');

    try {
        $result = match ($action) {
            'encode'       => $codec->encode($text),
            'decode'       => $codec->decode($text),
            'random'       => $codec->randomText(),
            'clearHistory', 'clearEditor', 'deleteHistory' => '',
            default        => throw new InvalidArgumentException('unknown_action'),
        };

        if ($action === 'clearHistory') {
            ConversionHistory::clear();
        } elseif ($action === 'deleteHistory') {
            ConversionHistory::remove((int)($_POST['index'] ?? -1));
        } elseif ($action === 'clearEditor') {
            ConversionHistory::clearEditor();
        } elseif ($action === 'encode' || $action === 'decode') {
            ConversionHistory::add($action, $text, $result);
        }

        echo json_encode(['status' => 'success', 'result' => $result, 'history' => ConversionHistory::all()], $flags);
    } catch (InvalidArgumentException $e) {
        echo json_encode(['status' => 'error', 'code' => $e->getMessage()], $flags);
    } catch (Throwable) {
        echo json_encode(['status' => 'error', 'code' => 'server'], $flags);
    }
    exit;
}

$lang = detectLang();
$last = $_SESSION['last'] ?? ['direction' => 'encode', 'input' => '', 'output' => ''];
$boot = [
    'csrf'      => $_SESSION['csrf_token'],
    'direction' => $last['direction'] === 'decode' ? 'decode' : 'encode',
    'input'     => $last['input'],
    'output'    => $last['output'],
    'history'   => ConversionHistory::all(),
    'max'       => ShirokoCode::MAX_CHARS,
    'lang'      => $lang,
];
?>
<!DOCTYPE html>
<html lang="<?= $lang ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>ShirokoLang: sembunyikan pesan di balik "Nn"</title>
    <meta name="description" content="Ubah teks menjadi kode karakter tak terlihat (zero-width) yang tersembunyi di balik penanda Nn, dan baca kembali kapan saja.">
    <link rel="icon" href="https://www.andrazero121.my.id/logoandranew.png" type="image/png">
    <link rel="apple-touch-icon" href="https://www.andrazero121.my.id/logoandranew.png">

    <script>
        (() => {
            try { // buang parameter ?i=1 (biasanya ditambahkan hosting) dari address bar
                const u = new URL(location.href);
                if (u.searchParams.has('i')) { u.searchParams.delete('i'); history.replaceState(null, '', u.pathname + u.search + u.hash); }
            } catch {}
            let dark;
            try { const s = localStorage.getItem('theme'); dark = s ? s === 'dark' : matchMedia('(prefers-color-scheme: dark)').matches; }
            catch { dark = matchMedia('(prefers-color-scheme: dark)').matches; }
            document.documentElement.classList.toggle('dark', dark);
            document.documentElement.classList.add('js');
        })();
    </script>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Instrument+Sans:wght@400;500;600;700&family=Noto+Sans+JP:wght@400;500;600;700&family=JetBrains+Mono:wght@400;500&display=swap" rel="stylesheet">

    <script src="https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4"></script>
    <script src="https://cdn.jsdelivr.net/npm/motion@latest/dist/motion.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/lucide@0.469.0/dist/umd/lucide.min.js"></script>

    <style type="text/tailwindcss">
        @custom-variant dark (&:where(.dark, .dark *));

        :root {
            --bg: #f5f7fa; --surface: #ffffff; --muted: #eef1f5; --line: #e2e7ee;
            --fg: #0f1722; --sub: #66707f; --accent: #0b8fd6; --accent-fg: #ffffff;
        }
        .dark {
            --bg: #0a0d12; --surface: #11151b; --muted: #181d25; --line: #242b36;
            --fg: #f1f4f8; --sub: #8e99a8; --accent: #5ccbff; --accent-fg: #04141f;
        }
        @theme inline {
            --color-bg: var(--bg);
            --color-surface: var(--surface);
            --color-muted: var(--muted);
            --color-line: var(--line);
            --color-fg: var(--fg);
            --color-sub: var(--sub);
            --color-accent: var(--accent);
            --color-accent-fg: var(--accent-fg);
            --font-sans: 'Instrument Sans', 'Noto Sans JP', ui-sans-serif, system-ui, sans-serif;
            --font-mono: 'JetBrains Mono', ui-monospace, monospace;
        }

        body {
            @apply bg-bg text-fg font-sans antialiased;
            background-image: radial-gradient(70% 380px at 50% -80px, color-mix(in oklab, var(--accent) 13%, transparent), transparent);
            background-repeat: no-repeat;
            transition: background-color .3s, color .3s;
        }
        .icon-btn { @apply grid size-9 shrink-0 cursor-pointer place-items-center rounded-lg text-sub transition-colors hover:bg-muted hover:text-fg focus-visible:outline-2 focus-visible:outline-accent; }
        .icon-btn svg { @apply size-[18px]; }
        .mini-btn { @apply grid size-8 cursor-pointer place-items-center rounded-md text-sub transition-colors hover:bg-muted hover:text-fg focus-visible:outline-2 focus-visible:outline-accent; }
        .mini-btn svg { @apply size-4; }
        .seg-btn { @apply relative z-10 cursor-pointer rounded-lg px-4 py-1.5 text-sm font-medium text-sub transition-colors focus-visible:outline-2 focus-visible:outline-accent; }
        .seg-btn[aria-selected="true"] { @apply text-fg; }
        .js [data-intro] { opacity: 0; }
        .js:not(.i18n-ready) [data-i] { visibility: hidden; }
        html:lang(ja) h1 { line-height: 1.25; }
        .flag { display: inline-flex; flex-shrink: 0; }
        .flag svg { width: 20px; height: 14px; border-radius: 3px; box-shadow: 0 0 0 1px rgb(0 0 0 / .14); }
        .legal h3 { @apply mb-1.5 mt-5 text-sm font-semibold text-fg; }
        .legal p, .legal li { @apply text-sm leading-relaxed text-sub; }
        .legal ul { @apply list-disc space-y-1 pl-5; }
        .step-n { @apply grid size-6 shrink-0 place-items-center rounded-full bg-muted text-xs font-semibold text-fg; }
        .lbl-ul { text-decoration: underline; text-decoration-color: var(--accent); text-decoration-thickness: 2px; text-underline-offset: 7px; }
        .bg-shiroko {
            position: fixed; inset: 0; z-index: -1; pointer-events: none;
            background: url('https://media1.tenor.com/m/bLEBFmAZaqQAAAAC/shiroko-dance.gif') center top / cover no-repeat;
            opacity: .1; filter: grayscale(.55) contrast(1.05);
            -webkit-mask-image: linear-gradient(to bottom, #000 25%, transparent 92%);
            mask-image: linear-gradient(to bottom, #000 25%, transparent 92%);
        }
        .dark .bg-shiroko { opacity: .09; filter: grayscale(.7) brightness(.9); }
        textarea { scrollbar-width: thin; }
        @media (prefers-reduced-motion: reduce) { * { transition: none !important; } }
    </style>
</head>

<body class="min-h-screen">

<div class="bg-shiroko" aria-hidden="true"></div>

<header class="sticky top-0 z-30 border-b border-line/70 bg-bg/80 backdrop-blur-md">
    <div class="mx-auto flex h-14 max-w-5xl items-center justify-between px-4 sm:px-6">
        <a href="./" class="flex items-center gap-2.5">
            <img src="https://www.andrazero121.my.id/logoandranew.png" alt="Logo AndraZero121" width="32" height="32" class="size-8 rounded-[10px] object-cover">
            <span class="font-semibold tracking-tight">ShirokoLang</span>
        </a>
        <nav class="flex items-center gap-0.5">
            <div id="langWrap" class="relative">
                <button id="langBtn" type="button" aria-haspopup="listbox" aria-expanded="false" data-ia="title:nav_lang;aria-label:nav_lang" class="inline-flex h-9 cursor-pointer items-center gap-2 rounded-lg px-2.5 text-sm font-medium text-sub transition-colors hover:bg-muted hover:text-fg focus-visible:outline-2 focus-visible:outline-accent">
                    <span id="langFlag" class="flag"></span>
                    <span id="langCode">ID</span>
                    <i data-lucide="chevron-down" class="size-3.5"></i>
                </button>
                <ul id="langMenu" role="listbox" class="absolute right-0 top-full z-50 mt-2 hidden w-52 rounded-xl border border-line bg-surface p-1 shadow-xl"></ul>
            </div>
            <button id="openHistory" data-ia="title:nav_history;aria-label:nav_history" class="icon-btn" title="Riwayat" aria-label="Buka riwayat"><i data-lucide="history"></i></button>
            <a href="#cara-kerja" data-ia="title:nav_how;aria-label:nav_how" class="icon-btn" title="Cara kerja" aria-label="Cara kerja"><i data-lucide="circle-help"></i></a>
            <button id="themeBtn" data-ia="title:nav_theme;aria-label:nav_theme" class="icon-btn" title="Ganti tema" aria-label="Ganti tema">
                <i data-lucide="sun" class="hidden dark:block"></i>
                <i data-lucide="moon" class="dark:hidden"></i>
            </button>
            <a href="https://andrazero121.my.id" target="_blank" rel="noopener" class="icon-btn" data-ia="title:nav_site;aria-label:nav_site" title="Website AndraZero121" aria-label="Website AndraZero121"><i data-lucide="globe"></i></a>
            <a href="https://github.com/AndraZero121/shiroko-nn-code-php" target="_blank" rel="noopener" class="icon-btn" data-ia="title:nav_repo;aria-label:nav_repo" title="Repository GitHub" aria-label="Repository GitHub"><i data-lucide="github"></i></a>
        </nav>
    </div>
</header>

<main class="mx-auto max-w-5xl px-4 pb-20 pt-12 sm:px-6 sm:pt-16">

    <section class="mx-auto mb-10 max-w-2xl text-center" data-intro>
        <h1 data-i="h1" class="text-balance text-4xl font-semibold leading-[1.08] tracking-tight sm:text-5xl">
            Tulis pesan. Orang lain hanya melihat “Nn”.
        </h1>
        <p data-i="lead" class="mx-auto mt-4 max-w-md text-pretty text-[15px] leading-relaxed text-sub">
            Setiap huruf diubah menjadi deretan karakter zero-width yang tidak terlihat. Salin, kirim, lalu decode di sini.
        </p>
    </section>

    <section data-intro class="overflow-hidden rounded-2xl border border-line bg-surface/85 backdrop-blur-md shadow-[0_1px_2px_rgb(0_0_0/0.04),0_30px_60px_-40px_rgb(0_0_0/0.3)]">

        <div class="flex items-center justify-between gap-3 border-b border-line p-3">
            <div class="relative inline-flex rounded-xl bg-muted p-1" role="tablist">
                <span id="segInd" class="absolute left-0 top-1 bottom-1 rounded-lg bg-surface shadow-sm ring-1 ring-line"></span>
                <button id="tabEncode" data-i="tab_enc" class="seg-btn" role="tab">Encode</button>
                <button id="tabDecode" data-i="tab_dec" class="seg-btn" role="tab">Decode</button>
            </div>
            <button id="swapBtn" data-ia="title:swap;aria-label:swap" class="icon-btn" title="Tukar arah" aria-label="Tukar arah konversi"><i data-lucide="arrow-left-right"></i></button>
        </div>

        <div class="grid divide-y divide-line md:grid-cols-2 md:divide-x md:divide-y-0">
            <div class="flex flex-col">
                <div class="flex h-12 items-center justify-between pl-5 pr-3">
                    <label id="inLabel" for="inputText" class="text-sm font-semibold">Teks asli</label>
                    <div class="flex items-center gap-0.5">
                        <span id="inStats" class="mr-2 font-mono text-xs text-sub">0</span>
                        <button id="pasteInput" data-ia="title:paste;aria-label:paste" class="mini-btn" title="Tempel" aria-label="Tempel dari clipboard"><i data-lucide="clipboard-paste"></i></button>
                        <button id="clearInput" data-ia="title:clear;aria-label:clear" class="mini-btn" title="Kosongkan" aria-label="Kosongkan input"><i data-lucide="eraser"></i></button>
                    </div>
                </div>
                <textarea id="inputText" spellcheck="false" class="h-60 w-full resize-none bg-transparent px-5 pb-5 pt-1 text-[15px] leading-relaxed outline-none placeholder:text-sub/60 sm:h-72"></textarea>
            </div>

            <div class="flex flex-col bg-muted/40">
                <div class="flex h-12 items-center justify-between pl-5 pr-3">
                    <label id="outLabel" for="outputText" class="text-sm font-semibold">ShirokoLang</label>
                    <div class="flex items-center gap-0.5">
                        <span id="outStats" class="mr-2 font-mono text-xs text-sub">0</span>
                        <button id="copyOutput" data-ia="title:copy;aria-label:copy" class="mini-btn" title="Salin hasil" aria-label="Salin hasil"><i data-lucide="copy"></i></button>
                    </div>
                </div>
                <textarea id="outputText" readonly spellcheck="false" class="h-60 w-full resize-none bg-transparent px-5 pb-5 pt-1 font-mono text-sm leading-relaxed text-accent outline-none placeholder:text-sub/60 sm:h-72"></textarea>
            </div>
        </div>

        <div class="flex flex-col-reverse gap-3 border-t border-line p-3 sm:flex-row sm:items-center sm:justify-between">
            <button id="randomBtn" class="inline-flex cursor-pointer items-center justify-center gap-2 rounded-lg px-3 py-2 text-sm font-medium text-sub transition-colors hover:bg-muted hover:text-fg focus-visible:outline-2 focus-visible:outline-accent">
                <i data-lucide="shuffle" class="size-4"></i> <span data-i="random">Isi teks acak</span>
            </button>
            <button id="convertBtn" class="inline-flex cursor-pointer items-center justify-center gap-2.5 rounded-lg bg-accent px-5 py-2.5 text-sm font-semibold text-accent-fg transition hover:brightness-110 active:scale-[.98] disabled:opacity-60 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent">
                <span id="convertText">Encode pesan</span>
                <kbd class="hidden rounded bg-black/10 px-1.5 py-0.5 font-mono text-[11px] font-medium sm:inline">Ctrl ↵</kbd>
            </button>
        </div>
    </section>

    <section id="cara-kerja" class="mt-20 scroll-mt-24">
        <h2 data-i="how_title" class="text-xl font-semibold tracking-tight"></h2>
        <p data-i="how_lead" class="mt-2 max-w-2xl text-[15px] leading-relaxed text-sub"></p>

        <div class="mt-8 grid gap-6 lg:grid-cols-[1fr_1.2fr]">
            <div class="space-y-6">
                <div class="rounded-2xl border border-line bg-surface/85 p-5 backdrop-blur-md">
                    <h3 data-i="how_send_title" class="font-semibold"></h3>
                    <ol class="mt-4 space-y-3 text-sm leading-relaxed text-sub">
                        <li class="flex gap-3"><span class="step-n">1</span><span data-i="how_send_1"></span></li>
                        <li class="flex gap-3"><span class="step-n">2</span><span data-i="how_send_2"></span></li>
                        <li class="flex gap-3"><span class="step-n">3</span><span data-i="how_send_3"></span></li>
                    </ol>
                </div>
                <div class="rounded-2xl border border-line bg-surface/85 p-5 backdrop-blur-md">
                    <h3 data-i="how_read_title" class="font-semibold"></h3>
                    <ol class="mt-4 space-y-3 text-sm leading-relaxed text-sub">
                        <li class="flex gap-3"><span class="step-n">1</span><span data-i="how_read_1"></span></li>
                        <li class="flex gap-3"><span class="step-n">2</span><span data-i="how_read_2"></span></li>
                        <li class="flex gap-3"><span class="step-n">3</span><span data-i="how_read_3"></span></li>
                    </ol>
                </div>
            </div>
            <div class="rounded-2xl border border-line bg-surface/85 p-5 backdrop-blur-md">
                <h3 data-i="demo_title" class="font-semibold"></h3>
                <p data-i="demo_hint" class="mt-1 text-xs leading-relaxed text-sub"></p>
                <ol id="demoSteps" class="mt-5 space-y-5"></ol>
            </div>
        </div>

        <div class="mt-6 grid gap-3 sm:grid-cols-2">
            <p data-i="how_safe" class="rounded-xl border border-line bg-muted/50 p-4 text-sm leading-relaxed text-sub"></p>
            <p data-i="how_note" class="rounded-xl border border-line bg-muted/50 p-4 text-sm leading-relaxed text-sub"></p>
        </div>
    </section>
</main>

<footer class="mt-8 border-t border-line bg-surface/60 backdrop-blur-md">
    <div class="mx-auto max-w-5xl px-4 py-12 sm:px-6">
        <div class="grid gap-10 md:grid-cols-[1.5fr_1fr_1fr]">
            <div>
                <div class="flex items-center gap-2.5">
                    <img src="https://www.andrazero121.my.id/logoandranew.png" alt="" width="32" height="32" class="size-8 rounded-[10px] object-cover">
                    <span class="font-semibold tracking-tight">ShirokoLang</span>
                </div>
                <p data-i="foot_about" class="mt-4 max-w-xs text-sm leading-relaxed text-sub"></p>
                <div class="-ml-2 mt-5 flex items-center gap-1">
                    <a href="https://github.com/AndraZero121/shiroko-nn-code-php" target="_blank" rel="noopener" class="icon-btn" data-ia="title:nav_repo;aria-label:nav_repo"><i data-lucide="github"></i></a>
                    <a href="https://andrazero121.my.id" target="_blank" rel="noopener" class="icon-btn" data-ia="title:nav_site;aria-label:nav_site"><i data-lucide="globe"></i></a>
                </div>
            </div>
            <nav>
                <h4 data-i="foot_explore" class="text-sm font-semibold"></h4>
                <ul class="mt-4 space-y-2.5 text-sm text-sub">
                    <li><a href="#" data-i="foot_converter" class="transition-colors hover:text-fg"></a></li>
                    <li><a href="#cara-kerja" data-i="nav_how" class="transition-colors hover:text-fg"></a></li>
                    <li><button id="footHistory" type="button" data-i="nav_history" class="cursor-pointer transition-colors hover:text-fg"></button></li>
                </ul>
            </nav>
            <nav>
                <h4 data-i="foot_legal" class="text-sm font-semibold"></h4>
                <ul class="mt-4 space-y-2.5 text-sm text-sub">
                    <li><button type="button" data-legal="privacy" data-i="privacy" class="cursor-pointer transition-colors hover:text-fg"></button></li>
                    <li><button type="button" data-legal="terms" data-i="terms" class="cursor-pointer transition-colors hover:text-fg"></button></li>
                </ul>
            </nav>
        </div>
        <div class="mt-10 flex flex-col gap-2 border-t border-line pt-6 text-xs text-sub sm:flex-row sm:items-center sm:justify-between">
            <p>© <?= date('Y') ?> ShirokoLang. <span data-i="foot_by"></span> <a class="font-medium text-fg transition-colors hover:text-accent" href="https://andrazero121.my.id" target="_blank" rel="noopener">AndraZero121</a>.</p>
            <p><span data-i="foot_insp"></span> <a class="font-medium text-fg transition-colors hover:text-accent" href="https://ernestoyoofi.github.io/shiroko-nn-code" target="_blank" rel="noopener">@Ernestoyoofi</a>. <span data-i="foot_fan"></span></p>
        </div>
    </div>
</footer>

<!-- Drawer riwayat -->
<div id="drawerRoot" class="fixed inset-0 z-40 hidden">
    <div id="drawerBackdrop" class="absolute inset-0 bg-black/40 backdrop-blur-[2px]"></div>
    <aside id="drawer" class="absolute right-0 top-0 flex h-full w-full max-w-sm flex-col border-l border-line bg-surface shadow-2xl" role="dialog" data-ia="aria-label:nav_history" aria-label="Riwayat">
        <div class="flex h-14 items-center justify-between border-b border-line pl-5 pr-3">
            <h2 data-i="nav_history" class="font-semibold">Riwayat</h2>
            <div class="flex items-center gap-1">
                <button id="clearHistoryBtn" data-i="hist_clear" class="rounded-lg px-2.5 py-1.5 text-xs font-medium text-sub transition-colors hover:bg-muted hover:text-red-500">Hapus semua</button>
                <button id="closeHistory" data-ia="aria-label:close" class="icon-btn" aria-label="Tutup"><i data-lucide="x"></i></button>
            </div>
        </div>
        <div id="historyList" class="flex-1 space-y-2 overflow-y-auto p-3"></div>
    </aside>
</div>

<div id="legalRoot" class="fixed inset-0 z-50 hidden">
    <div id="legalBackdrop" class="absolute inset-0 bg-black/50 backdrop-blur-[2px]"></div>
    <div class="pointer-events-none absolute inset-0 grid place-items-center p-4">
        <div id="legalPanel" role="dialog" aria-modal="true" aria-labelledby="legalTitle" class="pointer-events-auto flex max-h-[85vh] w-full max-w-lg flex-col rounded-2xl border border-line bg-surface shadow-2xl">
            <div class="flex items-center justify-between pl-5 pr-3 pt-3">
                <h2 id="legalTitle" class="text-lg font-semibold tracking-tight"></h2>
                <button id="legalClose" class="icon-btn" data-ia="aria-label:close"><i data-lucide="x"></i></button>
            </div>
            <div id="legalBody" class="legal overflow-y-auto px-5 pb-6 pt-1"></div>
        </div>
    </div>
</div>

<div id="toasts" class="pointer-events-none fixed inset-x-0 bottom-5 z-50 flex flex-col items-center gap-2 px-4"></div>

<script>
const BOOT = <?= json_encode($boot, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?>;

// Kamus bahasa: [Indonesia, English, 日本語]. Teks adalah konten tepercaya (boleh berisi HTML sederhana).
const IDX = { id: 0, en: 1, ja: 2 };
const LANG_META = { id: { code: 'ID', name: 'Bahasa Indonesia' }, en: { code: 'EN', name: 'English' }, ja: { code: 'JA', name: '日本語' } };
const FLAGS = {
    id: '<svg viewBox="0 0 3 2" preserveAspectRatio="none"><rect width="3" height="1" fill="#e70011"/><rect y="1" width="3" height="1" fill="#fff"/></svg>',
    en: '<svg viewBox="0 0 60 40" preserveAspectRatio="none"><rect width="60" height="40" fill="#012169"/><path d="M0 0l60 40M60 0L0 40" stroke="#fff" stroke-width="8"/><path d="M0 0l60 40M60 0L0 40" stroke="#c8102e" stroke-width="3"/><path d="M30 0v40M0 20h60" stroke="#fff" stroke-width="13"/><path d="M30 0v40M0 20h60" stroke="#c8102e" stroke-width="8"/></svg>',
    ja: '<svg viewBox="0 0 3 2" preserveAspectRatio="none"><rect width="3" height="2" fill="#fff"/><circle cx="1.5" cy="1" r=".6" fill="#bc002d"/></svg>',
};
const CHECK = '<svg class="size-4 shrink-0 text-accent" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg>';
const T = {
    title: ['ShirokoLang: sembunyikan pesan di balik “Nn”', 'ShirokoLang: hide messages behind “Nn”', 'ShirokoLang: メッセージを「Nn」の裏に隠す'],
    desc: ['Ubah teks menjadi kode karakter tak terlihat (zero-width) yang tersembunyi di balik penanda Nn, dan baca kembali kapan saja.', 'Turn text into invisible zero-width characters hidden behind the “Nn” marker, and read it back anytime.', 'テキストを「Nn」の裏に隠れた不可視のゼロ幅文字に変換し、いつでも元に戻せます。'],
    nav_history: ['Riwayat', 'History', '履歴'],
    nav_how: ['Cara kerja', 'How it works', '仕組み'],
    nav_theme: ['Ganti tema', 'Toggle theme', 'テーマ切替'],
    nav_site: ['Website AndraZero121', 'AndraZero121’s website', 'AndraZero121のウェブサイト'],
    nav_repo: ['Repository GitHub', 'GitHub repository', 'GitHubリポジトリ'],
    nav_lang: ['Bahasa', 'Language', '言語'],
    h1: ['Tulis pesan. Orang lain hanya melihat “<span class="text-accent">Nn</span>”.', 'Write a message. Everyone else just sees “<span class="text-accent">Nn</span>”.', 'メッセージを書こう。他の人には「<span class="text-accent">Nn</span>」としか見えません。'],
    lead: ['Setiap huruf diubah menjadi deretan karakter zero-width yang tidak terlihat. Salin, kirim, lalu decode di sini.', 'Every letter becomes a run of invisible zero-width characters. Copy it, send it, then decode it here.', '一文字ずつ、見えないゼロ幅文字の並びに変換されます。コピーして送り、ここでデコードしましょう。'],
    tab_enc: ['Encode', 'Encode', 'エンコード'],
    tab_dec: ['Decode', 'Decode', 'デコード'],
    swap: ['Tukar arah', 'Swap direction', '方向を入れ替え'],
    lbl_plain: ['Teks asli', 'Original text', '元のテキスト'],
    paste: ['Tempel', 'Paste', '貼り付け'],
    clear: ['Bersihkan teks dan hasil', 'Clear text and result', 'テキストと結果をクリア'],
    copy: ['Salin hasil', 'Copy result', '結果をコピー'],
    random: ['Isi teks acak', 'Fill with random text', 'ランダムな文字を入力'],
    btn_enc: ['Encode pesan', 'Encode message', 'メッセージをエンコード'],
    btn_dec: ['Decode pesan', 'Decode message', 'メッセージをデコード'],
    ph_in_enc: ['Ketik pesan rahasiamu di sini…', 'Type your secret message here…', '秘密のメッセージを入力…'],
    ph_in_dec: ['Tempel kode ShirokoLang di sini…', 'Paste ShirokoLang code here…', 'ShirokoLangのコードを貼り付け…'],
    ph_out_enc: ['Kode hasil encode muncul di sini', 'The encoded result appears here', 'エンコード結果がここに表示されます'],
    ph_out_dec: ['Pesan hasil decode muncul di sini', 'The decoded message appears here', 'デコードしたメッセージがここに表示されます'],
    how_title: ['Cara kerjanya', 'How it works', '仕組み'],
    how_lead: ['ShirokoLang menyembunyikan pesanmu di dalam teks yang tampak biasa. Di bawah ini cara memakainya, dan apa yang sebenarnya terjadi saat sebuah pesan di-encode.', 'ShirokoLang hides your message inside text that looks ordinary. Below is how to use it, and what really happens when a message is encoded.', 'ShirokoLangは、メッセージを一見ふつうのテキストの中に隠します。使い方と、エンコード時に実際に何が起きているかを説明します。'],
    how_note: ['<b class="text-fg">Decode gagal?</b> Beberapa aplikasi chat membuang karakter tak terlihat. Pastikan kode disalin utuh dari awal sampai “Sensei…”.', '<b class="text-fg">Decoding failed?</b> Some chat apps strip invisible characters. Make sure the code was copied in full, from the start to “Sensei…”.', '<b class="text-fg">デコードできない？</b>一部のチャットアプリは不可視文字を削除します。最初から「Sensei…」まで完全にコピーされているか確認してください。'],
    how_safe: ['<b class="text-fg">Ini bukan enkripsi.</b> Siapa pun yang tahu formatnya bisa membaca pesanmu, jadi jangan dipakai untuk kata sandi.', '<b class="text-fg">This is not encryption.</b> Anyone who knows the format can read your message, so don’t use it for passwords.', '<b class="text-fg">これは暗号化ではありません。</b>形式を知っていれば誰でも読めるため、パスワードには使わないでください。'],
    how_send_title: ['Kirim pesan rahasia', 'Send a secret message', '秘密のメッセージを送る'],
    how_send_1: ['Pilih <b class="text-fg">Encode</b>, lalu ketik pesanmu di kolom kiri.', 'Choose <b class="text-fg">Encode</b>, then type your message in the left box.', '<b class="text-fg">エンコード</b>を選び、左の欄にメッセージを入力します。'],
    how_send_2: ['Klik <b class="text-fg">Encode pesan</b> atau tekan Ctrl + Enter.', 'Click <b class="text-fg">Encode message</b> or press Ctrl + Enter.', '<b class="text-fg">メッセージをエンコード</b>をクリック、またはCtrl + Enterを押します。'],
    how_send_3: ['Salin hasilnya dan kirim. Orang lain hanya melihat “Nn”.', 'Copy the result and send it. Everyone else only sees “Nn”.', '結果をコピーして送信します。他の人には「Nn」としか見えません。'],
    how_read_title: ['Baca pesan rahasia', 'Read a secret message', '秘密のメッセージを読む'],
    how_read_1: ['Pilih <b class="text-fg">Decode</b>, lalu tempel kode yang kamu terima.', 'Choose <b class="text-fg">Decode</b>, then paste the code you received.', '<b class="text-fg">デコード</b>を選び、受け取ったコードを貼り付けます。'],
    how_read_2: ['Klik <b class="text-fg">Decode pesan</b>.', 'Click <b class="text-fg">Decode message</b>.', '<b class="text-fg">メッセージをデコード</b>をクリックします。'],
    how_read_3: ['Pesan aslinya muncul di kolom kanan.', 'The original message appears in the right box.', '元のメッセージが右の欄に表示されます。'],
    demo_title: ['Di balik layar', 'Behind the scenes', '裏側の仕組み'],
    demo_hint: ['Contoh ini mengikuti huruf pertama yang kamu ketik di mode Encode.', 'This example follows the first letter you type in Encode mode.', 'この例は、エンコードモードで最初に入力した文字に合わせて変わります。'],
    ds1: ['<b class="text-fg">Ambil satu huruf.</b> Setiap huruf diproses satu per satu.', '<b class="text-fg">Take one letter.</b> Each letter is processed one at a time.', '<b class="text-fg">1文字を取り出す。</b>文字は1つずつ処理されます。'],
    ds2: ['<b class="text-fg">Ubah jadi angka.</b> Komputer menyimpan setiap karakter sebagai nomor Unicode.', '<b class="text-fg">Turn it into a number.</b> Computers store every character as a Unicode number.', '<b class="text-fg">数字に変換。</b>コンピューターはすべての文字をUnicode番号として保存しています。'],
    ds3: ['<b class="text-fg">Tulis sebagai biner.</b> Nomor itu menjadi {n} digit yang hanya berisi 0 dan 1. Kotak biru adalah angka 1.', '<b class="text-fg">Write it in binary.</b> That number becomes {n} digits made only of 0s and 1s. Blue boxes are 1s.', '<b class="text-fg">2進数で表す。</b>その番号は0と1だけの{n}桁になります。青いマスが1です。'],
    ds4: ['<b class="text-fg">Ganti tiap digit.</b> 0 dan 1 diganti dua karakter yang ada di teks tetapi lebarnya nol, sehingga tidak tampak.', '<b class="text-fg">Swap every digit.</b> 0 and 1 are replaced by two characters that exist in the text but have zero width, so they don’t show.', '<b class="text-fg">各桁を置き換える。</b>0と1を、テキスト内に存在するが幅がゼロの2種類の文字に置き換えます。そのため見えません。'],
    ds5: ['<b class="text-fg">Hasil di layar.</b> Yang tampak hanya “Nn”. {n} karakter tak terlihat ikut tersalin di belakangnya.', '<b class="text-fg">What you see.</b> Only “Nn” shows. {n} invisible characters are copied along behind it.', '<b class="text-fg">画面に見えるもの。</b>見えるのは「Nn」だけ。その後ろに{n}個の不可視文字が一緒にコピーされます。'],
    ds_hidden: ['karakter tak terlihat', 'invisible characters', '不可視文字'],
    hist_delete: ['Hapus item ini', 'Delete this item', 'この項目を削除'],
    toast_deleted: ['Item riwayat dihapus.', 'History item deleted.', '履歴の項目を削除しました。'],
    hist_clear: ['Hapus semua', 'Clear all', 'すべて削除'],
    close: ['Tutup', 'Close', '閉じる'],
    hist_empty: ['Belum ada riwayat. Konversi pertamamu akan muncul di sini.', 'No history yet. Your first conversion will show up here.', '履歴はまだありません。最初の変換がここに表示されます。'],
    hist_enc_sub: ['Nn · {n} karakter', 'Nn · {n} characters', 'Nn · {n}文字'],
    hist_dec_sub: ['dari kode ShirokoLang', 'from ShirokoLang code', 'ShirokoLangコードから'],
    stats_enc: ['{n}/{max} · {bits} bit', '{n}/{max} · {bits} bits', '{n}/{max} · {bits}ビット'],
    stats_chars: ['{n} karakter', '{n} characters', '{n}文字'],
    toast_empty: ['Isi teks dulu sebelum dikonversi.', 'Enter some text before converting.', '変換する前にテキストを入力してください。'],
    toast_enc: ['Pesan berhasil di-encode.', 'Message encoded.', 'エンコードしました。'],
    toast_dec: ['Pesan berhasil di-decode.', 'Message decoded.', 'デコードしました。'],
    toast_loaded: ['Riwayat dimuat ke editor.', 'History loaded into the editor.', '履歴をエディタに読み込みました。'],
    toast_cleared: ['Riwayat dihapus.', 'History cleared.', '履歴を削除しました。'],
    toast_nocopy: ['Belum ada hasil untuk disalin.', 'Nothing to copy yet.', 'コピーする結果がありません。'],
    toast_copied: ['Hasil disalin ke clipboard.', 'Result copied to clipboard.', '結果をクリップボードにコピーしました。'],
    toast_copyman: ['Salin manual dengan Ctrl+C.', 'Copy manually with Ctrl+C.', 'Ctrl+Cで手動コピーしてください。'],
    toast_clip: ['Browser tidak mengizinkan akses clipboard.', 'Your browser blocked clipboard access.', 'ブラウザがクリップボードへのアクセスを拒否しました。'],
    err_empty_text: ['Teks input tidak boleh kosong.', 'Input text can’t be empty.', 'テキストを入力してください。'],
    err_too_long: ['Teks terlalu panjang (maks. {max} karakter).', 'Text is too long (max {max} characters).', 'テキストが長すぎます（最大{max}文字）。'],
    err_empty_code: ['Kode ShirokoLang tidak boleh kosong.', 'ShirokoLang code can’t be empty.', 'ShirokoLangのコードを入力してください。'],
    err_no_message: ['Tidak ada pesan tersembunyi di teks ini. Pastikan kode disalin utuh, termasuk karakter tak terlihat.', 'No hidden message found in this text. Make sure the code was copied in full, including the invisible characters.', 'このテキストに隠しメッセージは見つかりません。不可視文字を含め、コードが完全にコピーされているか確認してください。'],
    err_csrf: ['Sesi kedaluwarsa. Muat ulang halaman lalu coba lagi.', 'Session expired. Reload the page and try again.', 'セッションの有効期限が切れました。ページを再読み込みしてもう一度お試しください。'],
    err_unknown_action: ['Aksi tidak dikenal.', 'Unknown action.', '不明な操作です。'],
    err_server: ['Terjadi kesalahan di server.', 'Something went wrong on the server.', 'サーバーでエラーが発生しました。'],
    foot_about: ['Encode dan decode pesan tersembunyi dengan karakter zero-width. Gratis, tanpa akun.', 'Encode and decode hidden messages with zero-width characters. Free, no account needed.', 'ゼロ幅文字で隠しメッセージをエンコード／デコード。無料、アカウント不要。'],
    foot_explore: ['Jelajahi', 'Explore', 'メニュー'],
    foot_legal: ['Legal', 'Legal', '法的情報'],
    foot_converter: ['Konverter', 'Converter', '変換ツール'],
    foot_by: ['Dibuat oleh', 'Made by', '制作:'],
    foot_insp: ['Terinspirasi dari', 'Inspired by', 'インスピレーション元:'],
    foot_fan: ['Proyek penggemar tidak resmi.', 'Unofficial fan project.', '非公式のファンプロジェクトです。'],
    privacy: ['Kebijakan privasi', 'Privacy policy', 'プライバシーポリシー'],
    terms: ['Syarat dan lisensi', 'Terms and license', '利用規約とライセンス'],
    privacy_body: [
        '<p>Terakhir diperbarui: Desember 2026.</p><h3>Data yang diproses</h3><p>Teks yang kamu masukkan dikirim ke server hanya untuk dikonversi. Situs ini tidak memakai database dan tidak membuat akun.</p><h3>Penyimpanan sementara</h3><p>Sepuluh konversi terakhir disimpan di session server agar muncul di riwayat. Kamu bisa menghapusnya kapan saja lewat “Hapus semua”, dan data hilang saat session berakhir.</p><h3>Cookie dan penyimpanan lokal</h3><ul><li>Cookie session untuk keamanan dan riwayat.</li><li>Cookie bahasa dan pengaturan tema di browser, hanya untuk mengingat pilihanmu.</li></ul><h3>Deteksi bahasa</h3><p>Bahasa dipilih dari negara asal IP. Jika CDN tidak menyediakan negaranya, IP dikirim ke layanan ipwho.is untuk mencari negara. Situs ini tidak menyimpan alamat IP.</p><h3>Layanan pihak ketiga</h3><p>Halaman memuat font dari Google Fonts, skrip dari jsDelivr, dan GIF dari Tenor. Penyedia tersebut dapat menerima alamat IP dan data browser-mu sesuai kebijakan masing-masing.</p><h3>Analitik dan iklan</h3><p>Situs ini tidak memakai analitik maupun iklan.</p>',
        '<p>Last updated: December 2026.</p><h3>Data we process</h3><p>The text you enter is sent to the server only to be converted. This site uses no database and creates no accounts.</p><h3>Temporary storage</h3><p>Your last ten conversions are kept in the server session so they show up in History. You can delete them anytime with “Clear all”, and they disappear when the session ends.</p><h3>Cookies and local storage</h3><ul><li>A session cookie for security and history.</li><li>A language cookie and a theme setting in your browser, used only to remember your choice.</li></ul><h3>Language detection</h3><p>The language is chosen from the country of your IP address. If the CDN doesn’t provide the country, the IP is sent to ipwho.is to look it up. This site does not store IP addresses.</p><h3>Third-party services</h3><p>The page loads fonts from Google Fonts, scripts from jsDelivr, and a GIF from Tenor. Those providers may receive your IP address and browser data under their own policies.</p><h3>Analytics and ads</h3><p>This site uses no analytics and no ads.</p>',
        '<p>最終更新: 2026年12月</p><h3>処理するデータ</h3><p>入力したテキストは変換のためだけにサーバーへ送信されます。データベースは使用せず、アカウントも作成しません。</p><h3>一時的な保存</h3><p>直近10件の変換は履歴表示のためサーバーのセッションに保存されます。「すべて削除」でいつでも消去でき、セッション終了時にも失われます。</p><h3>Cookieとローカルストレージ</h3><ul><li>セキュリティと履歴のためのセッションCookie。</li><li>言語設定のCookieとテーマ設定。選択を記憶するためだけに使用します。</li></ul><h3>言語の自動判定</h3><p>IPアドレスの国から言語を選びます。CDNが国情報を提供しない場合、国の判定のためIPがipwho.isへ送信されます。当サイトはIPアドレスを保存しません。</p><h3>外部サービス</h3><p>ページはGoogle Fonts、jsDelivr、Tenorからフォント、スクリプト、GIFを読み込みます。これらの提供元は、各社のポリシーに従ってIPアドレスやブラウザ情報を受け取る場合があります。</p><h3>解析と広告</h3><p>当サイトは解析ツールも広告も使用しません。</p>',
    ],
    terms_body: [
        '<h3>Penggunaan</h3><p>ShirokoLang disediakan “apa adanya” tanpa jaminan apa pun. Kamu bertanggung jawab atas pesan yang kamu buat dan kirim.</p><h3>Bukan enkripsi</h3><p>Karakter zero-width menyembunyikan pesan dari pandangan, bukan mengamankannya. Siapa pun yang tahu formatnya bisa membacanya. Jangan dipakai untuk data sensitif seperti kata sandi.</p><h3>Penggunaan yang dilarang</h3><p>Jangan memakai layanan ini untuk melanggar hukum, melecehkan orang lain, atau mengganggu layanan.</p><h3>Lisensi</h3><p>Kode sumber dipublikasikan di repository GitHub proyek, dan lisensinya mengikuti berkas LICENSE di sana. Ide kode “Nn” terinspirasi dari proyek @Ernestoyoofi.</p><h3>Hak cipta karakter</h3><p>Shiroko dan karya seni terkait adalah milik pemegang haknya (Blue Archive, Nexon Games). Situs ini proyek penggemar tidak resmi dan tidak berafiliasi dengan mereka.</p>',
        '<h3>Use of the service</h3><p>ShirokoLang is provided “as is”, without warranty of any kind. You are responsible for the messages you create and send.</p><h3>Not encryption</h3><p>Zero-width characters hide a message from view; they do not protect it. Anyone who knows the format can read it. Don’t use it for sensitive data such as passwords.</p><h3>Prohibited use</h3><p>Don’t use this service to break the law, harass others, or disrupt the service.</p><h3>License</h3><p>The source code is published in the project’s GitHub repository, and its license is the LICENSE file found there. The “Nn” code idea is inspired by the @Ernestoyoofi project.</p><h3>Character rights</h3><p>Shiroko and related artwork belong to their respective rights holders (Blue Archive, Nexon Games). This site is an unofficial fan project and is not affiliated with them.</p>',
        '<h3>ご利用について</h3><p>ShirokoLangは現状有姿で提供され、いかなる保証もありません。作成・送信するメッセージの責任は利用者にあります。</p><h3>暗号化ではありません</h3><p>ゼロ幅文字はメッセージを見えなくするだけで、保護するものではありません。形式を知っていれば誰でも読めます。パスワードなどの機密情報には使わないでください。</p><h3>禁止事項</h3><p>違法行為、他者への嫌がらせ、サービスの妨害には使用しないでください。</p><h3>ライセンス</h3><p>ソースコードはプロジェクトのGitHubリポジトリで公開されており、ライセンスはそこにあるLICENSEファイルに従います。「Nn」コードの着想は@Ernestoyoofiのプロジェクトによるものです。</p><h3>キャラクターの権利</h3><p>シロコおよび関連イラストの権利は各権利者（ブルーアーカイブ／Nexon Games）に帰属します。当サイトは非公式のファンプロジェクトであり、公式とは関係ありません。</p>',
    ],
};

document.addEventListener('DOMContentLoaded', () => {
    const $ = (id) => document.getElementById(id);
    const { animate, stagger } = window.Motion || {};
    const easeOut = [0.22, 1, 0.36, 1];
    const reduce = matchMedia('(prefers-reduced-motion: reduce)').matches;
    const motionOn = !!animate && !reduce;

    const inEl = $('inputText'), outEl = $('outputText');
    const ind = $('segInd'), tabs = { encode: $('tabEncode'), decode: $('tabDecode') };
    const count = (s) => [...s].length;
    let mode = BOOT.direction, history = BOOT.history, lang = BOOT.lang;

    const t = (k, v = {}) => (T[k]?.[IDX[lang]] ?? k).replace(/\{(\w+)\}/g, (_, n) => v[n] ?? '');
    const errMsg = (e) => (e.code ? t('err_' + e.code, { max: BOOT.max }) : t('err_server'));
    const lc = () => window.lucide && lucide.createIcons();

    function applyLang(l, persist = false) {
        lang = l;
        document.documentElement.lang = l;
        document.title = t('title');
        document.querySelector('meta[name=description]')?.setAttribute('content', t('desc'));
        document.querySelectorAll('[data-i]').forEach((el) => { el.innerHTML = t(el.dataset.i); });
        document.querySelectorAll('[data-ia]').forEach((el) => el.dataset.ia.split(';').forEach((pair) => {
            const [attr, key] = pair.split(':');
            el.setAttribute(attr, t(key));
        }));
        renderLang();
        if (legalKey) renderLegal();
        if (persist) document.cookie = `lang=${l}; path=/; max-age=31536000; samesite=lax`;
        document.documentElement.classList.add('i18n-ready');
        renderDemo();
    }

    function toast(msg, type = 'info') {
        const el = document.createElement('div');
        const dot = type === 'error' ? 'bg-red-500' : type === 'success' ? 'bg-emerald-500' : 'bg-accent';
        el.className = 'pointer-events-auto flex max-w-sm items-center gap-2.5 rounded-xl border border-line bg-surface px-4 py-2.5 text-sm shadow-lg';
        el.innerHTML = `<span class="size-2 shrink-0 rounded-full ${dot}"></span><span></span>`;
        el.lastChild.textContent = msg;
        $('toasts').appendChild(el);
        const hide = () => {
            if (!motionOn) return el.remove();
            animate(el, { opacity: 0, y: 8 }, { duration: .2 }).finished.then(() => el.remove());
        };
        if (motionOn) animate(el, { opacity: [0, 1], y: [12, 0] }, { duration: .35, ease: easeOut });
        setTimeout(hide, 2600);
    }

    function moveIndicator(animated) {
        const b = tabs[mode];
        const x = b.offsetLeft, w = b.offsetWidth;
        if (animated && motionOn) animate(ind, { x, width: w + 'px' }, { duration: .38, ease: easeOut });
        else { ind.style.width = w + 'px'; ind.style.transform = `translateX(${x}px)`; }
    }

    function setMode(next, animated = true) {
        mode = next;
        const enc = mode === 'encode';
        tabs.encode.setAttribute('aria-selected', enc);
        tabs.decode.setAttribute('aria-selected', !enc);
        $('inLabel').textContent = enc ? t('lbl_plain') : 'ShirokoLang';
        $('outLabel').textContent = enc ? 'ShirokoLang' : t('lbl_plain');
        $('inLabel').classList.toggle('lbl-ul', enc);
        $('outLabel').classList.toggle('lbl-ul', !enc);
        inEl.placeholder = t(enc ? 'ph_in_enc' : 'ph_in_dec');
        outEl.placeholder = t(enc ? 'ph_out_enc' : 'ph_out_dec');
        outEl.classList.toggle('font-mono', enc);
        outEl.classList.toggle('text-accent', enc);
        $('convertText').textContent = t(enc ? 'btn_enc' : 'btn_dec');
        moveIndicator(animated);
    }

    function stats() {
        const n = count(inEl.value);
        $('inStats').textContent = mode === 'encode' ? t('stats_enc', { n, max: BOOT.max, bits: n * 16 }) : t('stats_chars', { n });
        $('outStats').textContent = t('stats_chars', { n: count(outEl.value) });
        renderDemo();
    }

    async function post(action, text = '', extra = {}) {
        let data;
        try {
            const res = await fetch('', { method: 'POST', body: new URLSearchParams({ csrf_token: BOOT.csrf, action, text, ...extra }) });
            data = await res.json();
        } catch { throw Object.assign(new Error('server'), { code: 'server' }); }
        if (data.status !== 'success') throw Object.assign(new Error(data.code), { code: data.code });
        return data;
    }

    async function convert() {
        if (!inEl.value.trim()) return toast(t('toast_empty'), 'error');
        const btn = $('convertBtn');
        btn.disabled = true;
        try {
            const data = await post(mode, inEl.value);
            outEl.value = data.result;
            history = data.history;
            renderHistory();
            stats();
            toast(t(mode === 'encode' ? 'toast_enc' : 'toast_dec'), 'success');
            if (motionOn) animate(outEl, { opacity: [.3, 1] }, { duration: .4 });
        } catch (e) { toast(errMsg(e), 'error'); }
        finally { btn.disabled = false; }
    }

    const esc = (s) => String(s).replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    function renderHistory() {
        const box = $('historyList');
        if (!history.length) {
            box.innerHTML = `<p class="px-4 py-16 text-center text-sm text-sub">${t('hist_empty')}</p>`;
            return;
        }
        box.innerHTML = history.map((e, i) => `
            <div class="flex items-center rounded-xl border border-line transition-colors hover:border-accent/60">
                <button data-i-idx="${i}" class="min-w-0 flex-1 cursor-pointer rounded-l-xl p-3.5 text-left transition-colors hover:bg-muted/60">
                    <div class="flex items-center justify-between text-xs text-sub">
                        <span class="font-semibold ${e.type === 'encode' ? 'text-accent' : 'text-fg'}">${t(e.type === 'encode' ? 'tab_enc' : 'tab_dec')}</span>
                        <span class="font-mono">${esc(e.timestamp)}</span>
                    </div>
                    <p class="mt-2 truncate text-sm">${esc(e.type === 'encode' ? e.input : e.output)}</p>
                    <p class="mt-0.5 truncate font-mono text-xs text-sub">${e.type === 'encode' ? t('hist_enc_sub', { n: count(e.output) }) : t('hist_dec_sub')}</p>
                </button>
                <button data-del="${i}" class="mini-btn mr-2 shrink-0 hover:text-red-500" title="${t('hist_delete')}" aria-label="${t('hist_delete')}"><i data-lucide="trash-2"></i></button>
            </div>`).join('');
        lc();
    }

    // Contoh "di balik layar": mengikuti huruf pertama di kolom teks (mode Encode)
    function renderDemo() {
        const box = $('demoSteps');
        if (!box) return;
        const first = mode === 'encode' ? [...inEl.value.trimStart()][0] : '';
        const ch = first || 'A';
        const cp = ch.codePointAt(0);
        const bits = cp.toString(2).padStart(16, '0');
        const hex = 'U+' + cp.toString(16).toUpperCase().padStart(4, '0');
        const sq = (b) => `<span class="grid size-6 place-items-center rounded font-mono text-xs ${b === '1' ? 'bg-accent text-accent-fg' : 'bg-muted text-sub'}">${b}</span>`;
        const chip = (b, u) => `<span class="inline-flex items-center gap-1.5 rounded-md bg-muted px-2 py-1 font-mono text-xs"><span class="font-semibold ${b === '1' ? 'text-accent' : 'text-sub'}">${b}</span><span class="text-sub">→</span>${u}</span>`;
        const visuals = [
            `<span class="grid size-11 place-items-center rounded-xl border border-line bg-muted text-2xl font-medium">${esc(/\s/.test(ch) ? '␣' : ch)}</span>`,
            `<span class="font-mono text-sm"><span class="font-semibold text-accent">${hex}</span> <span class="text-sub">= ${cp}</span></span>`,
            `<div class="flex flex-wrap gap-x-3 gap-y-1.5">${bits.match(/.{1,4}/g).map((g) => `<span class="inline-flex gap-1">${[...g].map((b) => sq(b)).join('')}</span>`).join('')}</div>`,
            `<div class="flex flex-wrap gap-2">${chip('0', 'U+200B')}${chip('1', 'U+200C')}</div>`,
            `<div class="flex flex-wrap items-center gap-2 font-mono"><span class="text-base font-semibold text-accent">Nn</span><span class="rounded-md border border-dashed border-line px-2 py-0.5 text-xs text-sub">+${bits.length} ${t('ds_hidden')}</span></div>`,
        ];
        box.innerHTML = visuals.map((v, i) => `
            <li class="flex gap-3">
                <span class="step-n">${i + 1}</span>
                <div class="min-w-0 space-y-2.5">
                    <p class="text-sm leading-relaxed text-sub">${t('ds' + (i + 1), { n: bits.length })}</p>${v}
                </div>
            </li>`).join('');
    }

    function openDrawer() {
        $('drawerRoot').classList.remove('hidden');
        if (motionOn) {
            animate($('drawerBackdrop'), { opacity: [0, 1] }, { duration: .25 });
            animate($('drawer'), { x: ['100%', '0%'] }, { duration: .4, ease: easeOut });
        }
    }
    async function closeDrawer() {
        if (motionOn) {
            animate($('drawerBackdrop'), { opacity: 0 }, { duration: .2 });
            await animate($('drawer'), { x: '100%' }, { duration: .25, ease: 'easeIn' }).finished;
        }
        $('drawerRoot').classList.add('hidden');
    }

    $('historyList').addEventListener('click', async (ev) => {
        const del = ev.target.closest('[data-del]');
        if (del) {
            try {
                const data = await post('deleteHistory', '', { index: del.dataset.del });
                history = data.history;
                renderHistory();
                toast(t('toast_deleted'), 'success');
            } catch (e) { toast(errMsg(e), 'error'); }
            return;
        }
        const item = ev.target.closest('[data-i-idx]');
        if (!item) return;
        const e = history[+item.dataset.iIdx];
        setMode(e.type);
        inEl.value = e.input;
        outEl.value = e.output;
        stats();
        closeDrawer();
        toast(t('toast_loaded'));
    });
    $('openHistory').addEventListener('click', openDrawer);
    $('closeHistory').addEventListener('click', closeDrawer);
    $('drawerBackdrop').addEventListener('click', closeDrawer);
    $('clearHistoryBtn').addEventListener('click', async () => {
        try { await post('clearHistory'); history = []; renderHistory(); toast(t('toast_cleared'), 'success'); }
        catch (e) { toast(errMsg(e), 'error'); }
    });

    tabs.encode.addEventListener('click', () => { setMode('encode'); stats(); });
    tabs.decode.addEventListener('click', () => { setMode('decode'); stats(); });

    $('swapBtn').addEventListener('click', () => {
        const a = inEl.value, b = outEl.value;
        setMode(mode === 'encode' ? 'decode' : 'encode');
        if (b.trim()) { inEl.value = b; outEl.value = a; }
        stats();
    });

    $('randomBtn').addEventListener('click', async () => {
        try {
            const data = await post('random');
            setMode('encode');
            inEl.value = data.result;
            outEl.value = '';
            stats();
            inEl.focus();
        } catch (e) { toast(errMsg(e), 'error'); }
    });

    $('pasteInput').addEventListener('click', async () => {
        try { inEl.value = await navigator.clipboard.readText(); stats(); }
        catch { toast(t('toast_clip'), 'error'); }
    });
    $('clearInput').addEventListener('click', () => {
        inEl.value = '';
        outEl.value = '';
        stats();
        inEl.focus();
        post('clearEditor').catch(() => {});
    });
    $('copyOutput').addEventListener('click', async () => {
        if (!outEl.value) return toast(t('toast_nocopy'), 'error');
        try { await navigator.clipboard.writeText(outEl.value); toast(t('toast_copied'), 'success'); }
        catch { outEl.select(); toast(t('toast_copyman'), 'error'); }
    });

    $('convertBtn').addEventListener('click', convert);
    inEl.addEventListener('input', stats);
    document.addEventListener('keydown', (e) => {
        if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') convert();
        if (e.key === 'Escape' && !$('drawerRoot').classList.contains('hidden')) closeDrawer();
    });

    $('themeBtn').addEventListener('click', () => {
        const dark = document.documentElement.classList.toggle('dark');
        try { localStorage.setItem('theme', dark ? 'dark' : 'light'); } catch {}
    });

    // ---------- Language dropdown ----------
    function renderLang() {
        $('langFlag').innerHTML = FLAGS[lang];
        $('langCode').textContent = LANG_META[lang].code;
        $('langMenu').innerHTML = Object.keys(LANG_META).map((k) => `
            <li role="option" aria-selected="${k === lang}">
                <button type="button" data-lang="${k}" class="flex w-full cursor-pointer items-center gap-3 rounded-lg px-2.5 py-2 text-left text-sm transition-colors hover:bg-muted ${k === lang ? 'font-medium text-fg' : 'text-sub'}">
                    <span class="flag">${FLAGS[k]}</span><span class="flex-1">${LANG_META[k].name}</span>${k === lang ? CHECK : ''}
                </button>
            </li>`).join('');
    }
    function toggleLang(open) {
        const m = $('langMenu'), isOpen = !m.classList.contains('hidden');
        open = open ?? !isOpen;
        if (open === isOpen) return;
        $('langBtn').setAttribute('aria-expanded', open);
        if (open) {
            m.classList.remove('hidden');
            if (motionOn) animate(m, { opacity: [0, 1], y: [-6, 0], scale: [.97, 1] }, { duration: .22, ease: easeOut });
        } else if (motionOn) {
            animate(m, { opacity: 0, y: -4 }, { duration: .12 }).finished.then(() => m.classList.add('hidden'));
        } else m.classList.add('hidden');
    }
    $('langBtn').addEventListener('click', () => toggleLang());
    $('langMenu').addEventListener('click', (e) => {
        const b = e.target.closest('[data-lang]');
        if (!b) return;
        applyLang(b.dataset.lang, true);
        setMode(mode, false);
        stats();
        renderHistory();
        toggleLang(false);
    });
    document.addEventListener('click', (e) => { if (!e.target.closest('#langWrap')) toggleLang(false); });

    // ---------- Smooth scroll untuk link #anchor ----------
    document.addEventListener('click', (e) => {
        const a = e.target.closest('a[href^="#"]');
        if (!a) return;
        e.preventDefault();
        const id = a.getAttribute('href').slice(1);
        const el = id ? document.getElementById(id) : null;
        const behavior = reduce ? 'auto' : 'smooth';
        if (el) el.scrollIntoView({ behavior, block: 'start' });
        else scrollTo({ top: 0, behavior });
    });

    // ---------- Legal modal ----------
    let legalKey = null;
    function renderLegal() {
        $('legalTitle').textContent = t(legalKey);
        $('legalBody').innerHTML = t(legalKey + '_body');
    }
    function openLegal(key) {
        legalKey = key;
        renderLegal();
        $('legalBody').scrollTop = 0;
        $('legalRoot').classList.remove('hidden');
        if (motionOn) {
            animate($('legalBackdrop'), { opacity: [0, 1] }, { duration: .25 });
            animate($('legalPanel'), { opacity: [0, 1], y: [16, 0], scale: [.98, 1] }, { duration: .3, ease: easeOut });
        }
    }
    async function closeLegal() {
        if (motionOn) {
            animate($('legalBackdrop'), { opacity: 0 }, { duration: .15 });
            await animate($('legalPanel'), { opacity: 0, y: 8 }, { duration: .15 }).finished;
        }
        $('legalRoot').classList.add('hidden');
        legalKey = null;
    }
    document.querySelectorAll('[data-legal]').forEach((b) => b.addEventListener('click', () => openLegal(b.dataset.legal)));
    $('legalClose').addEventListener('click', closeLegal);
    $('legalBackdrop').addEventListener('click', closeLegal);
    $('footHistory').addEventListener('click', openDrawer);
    document.addEventListener('keydown', (e) => {
        if (e.key !== 'Escape') return;
        toggleLang(false);
        if (legalKey) closeLegal();
    });

    // Init
    applyLang(lang);
    lc();
    inEl.value = BOOT.input;
    outEl.value = BOOT.output;
    setMode(BOOT.direction, false);
    stats();
    renderHistory();
    addEventListener('resize', () => moveIndicator(false));
    document.fonts?.ready.then(() => moveIndicator(false));

    if (motionOn) {
        animate('[data-intro]', { opacity: [0, 1], y: [18, 0] }, { duration: .7, delay: stagger(.12), ease: easeOut });
    } else {
        document.documentElement.classList.remove('js');
    }
});
</script>
</body>
</html>
