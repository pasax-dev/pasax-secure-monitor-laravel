<?php

declare(strict_types=1);

use League\CommonMark\GithubFlavoredMarkdownConverter;

require dirname(__DIR__).'/vendor/autoload.php';

$root = dirname(__DIR__);
$source = $root.'/documents';
$output = __DIR__.'/dist';

if (! is_dir($output)) {
    mkdir($output, 0755, true);
}

$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$converter = new GithubFlavoredMarkdownConverter([
    'html_input' => 'strip',
    'allow_unsafe_links' => false,
]);

$pages = [];
foreach (glob($source.'/*/*.md') ?: [] as $file) {
    $relative = substr($file, strlen($source) + 1);
    $markdown = (string) file_get_contents($file);
    preg_match('/^#\s+(.+)$/m', $markdown, $match);
    $pages[] = [
        'relative' => $relative,
        'url' => '/'.substr($relative, 0, -3).'.html',
        'title' => $match[1] ?? basename($file, '.md'),
        'markdown' => $markdown,
    ];
}

$navigation = '';
$lastSection = '';
foreach ($pages as $page) {
    $section = dirname($page['relative']);
    if ($section !== $lastSection) {
        $navigation .= '<h2>'.$escape(str_replace('-', ' ', preg_replace('/^\d+-/', '', $section))).'</h2>';
        $lastSection = $section;
    }
    $navigation .= '<a href="'.$escape($page['url']).'" data-title="'.$escape(strtolower($page['title'])).'">'.$escape($page['title']).'</a>';
}

$layout = static function (string $title, string $body, string $current) use ($navigation, $escape): string {
    $nav = str_replace('href="'.$escape($current).'"', 'class="active" aria-current="page" href="'.$escape($current).'"', $navigation);
    $canonical = $current !== '' ? '<link rel="canonical" href="https://laravel-secure-monitor.pasax.web.id'.$escape($current).'">' : '';

    return '<!doctype html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="color-scheme" content="dark light"><meta name="description" content="Dokumentasi Pasax Bulwark v3.0.6 untuk Laravel"><link rel="icon" href="/favicon.ico" sizes="any"><title>'.$escape($title).' · Pasax Docs</title>'.$canonical.'<link rel="stylesheet" href="/style.css"></head><body><header><a class="brand" href="/" aria-label="Pasax Docs"><img src="/pasax-logo.png" alt="Pasax"></a><span class="version">Bulwark v3.0.6</span><a href="https://packagist.org/packages/pasax/secure-monitor">Packagist ↗</a><a href="https://github.com/pasax-dev/pasax-secure-monitor-laravel">GitHub ↗</a></header><div class="shell"><aside><label for="search">Cari bab</label><input id="search" type="search" placeholder="Ketik judul bab…" autocomplete="off"><nav id="chapters"><a href="/">Beranda</a>'.$nav.'</nav></aside><main>'.$body.'</main></div><footer>Pasax Bulwark · Open source MIT · Cloud opsional</footer><script src="/site.js" defer></script></body></html>';
};

$rewriteLinks = static function (string $html, string $file) use ($source): string {
    return preg_replace_callback('/href="([^"#?]+\.md)(#[^"]*)?"/', static function (array $match) use ($file, $source): string {
        $target = realpath(dirname($file).'/'.html_entity_decode($match[1], ENT_QUOTES, 'UTF-8'));
        if ($target === false || ! str_starts_with($target, $source.'/')) {
            return $match[0];
        }

        $path = '/'.substr($target, strlen($source) + 1, -3).'.html';

        return 'href="'.htmlspecialchars($path, ENT_QUOTES, 'UTF-8').($match[2] ?? '').'"';
    }, $html) ?? $html;
};

foreach ($pages as $page) {
    $file = $source.'/'.$page['relative'];
    $html = $rewriteLinks((string) $converter->convert($page['markdown']), $file);
    $destination = $output.$page['url'];
    if (! is_dir(dirname($destination))) {
        mkdir(dirname($destination), 0755, true);
    }
    file_put_contents($destination, $layout($page['title'], '<article class="prose">'.$html.'</article>', $page['url']));
}

$home = '<section class="hero"><p class="eyebrow">PASAX BULWARK · v3.0.6</p><h1>Keamanan Laravel yang tetap milik Anda.</h1><p>WAF lokal, deteksi ancaman, karantina IP dan perangkat, audit server, serta dashboard. Pasax Cloud tersedia sebagai integrasi opsional.</p><div class="actions"><a class="primary" href="/01-getting-started/02-installation.html">Mulai instalasi →</a><a href="/01-getting-started/03-configuration.html">Lihat konfigurasi</a></div><pre><code>composer require "pasax/secure-monitor:^3.0.0"&#10;php artisan pasax:install</code></pre><p class="note">Tanpa API key. Tanpa koneksi Cloud. WAF lokal tetap aktif.</p></section><section class="cards"><a href="/01-getting-started/02-installation.html"><strong>Instalasi</strong><span>Composer, Artisan, migrasi, dan opsi Cloud</span></a><a href="/02-core-architecture/01-threat-detection-engine.html"><strong>WAF lokal</strong><span>Aturan ancaman dan pemblokiran</span></a><a href="/05-cli-and-automation/03-upgrade-and-uninstall.html"><strong>Operasi</strong><span>Upgrade dan uninstall</span></a></section>';
file_put_contents($output.'/index.html', $layout('Dokumentasi Pasax', $home, '/'));
file_put_contents($output.'/404.html', $layout('Halaman tidak ditemukan', '<section class="hero"><h1>Halaman tidak ditemukan</h1><p>Periksa alamat atau kembali ke daftar dokumentasi.</p><a class="primary" href="/">Kembali ke beranda →</a></section>', ''));
copy(__DIR__.'/style.css', $output.'/style.css');
copy(__DIR__.'/site.js', $output.'/site.js');
copy(__DIR__.'/brand/pasax-logo.png', $output.'/pasax-logo.png');
copy(__DIR__.'/brand/favicon.ico', $output.'/favicon.ico');

echo count($pages)." halaman dokumentasi dibuat di {$output}\n";
