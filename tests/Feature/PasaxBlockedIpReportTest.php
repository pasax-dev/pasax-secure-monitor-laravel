<?php

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Pasax\SecureMonitor\Http\Controllers\Dashboard\PasaxBlockedIpController;
use Pasax\SecureMonitor\Models\PasaxBlockedIp;
use Pasax\SecureMonitor\Models\PasaxLog;
use Pasax\SecureMonitor\PasaxServiceProvider;
use Pasax\SecureMonitor\Services\PasaxBlockedIpReportService;

function publishBlockedIpReportViews(): void
{
    $target = resource_path('views/pages/pasax');
    File::ensureDirectoryExists($target);
    File::copyDirectory(
        dirname(__DIR__, 2).'/stubs/blade/pages/pasax',
        $target,
    );
}

function registerBlockedIpReportRoutes(): void
{
    config()->set('pasax.dashboard.enabled', true);
    config()->set('pasax.dashboard.auth.enabled', false);

    if (! Route::has('pasax.dashboard.blocked-ips.report')) {
        require dirname(__DIR__, 2).'/routes/pasax-web-blade.php';
        Route::getRoutes()->refreshNameLookups();
    }
}

function seedBlockedIpReportFixture(): void
{
    $blockedAt = Carbon::parse('2026-12-20 10:00:00');

    PasaxBlockedIp::query()->create([
        'ip_address' => '203.0.113.10',
        'device_id' => 'dev-office-1',
        'block_scope' => 'device',
        'reason' => 'Ambang medium tercapai',
        'source' => 'auto',
        'blocked_at' => $blockedAt,
        'expires_at' => $blockedAt->copy()->addDay(),
        'is_active' => true,
        'hit_count' => 2,
    ]);

    PasaxBlockedIp::query()->create([
        'ip_address' => '203.0.113.10',
        'device_id' => 'dev-office-2',
        'block_scope' => 'device',
        'reason' => 'Ambang medium tercapai lagi',
        'source' => 'auto',
        'blocked_at' => $blockedAt->copy()->addHour(),
        'expires_at' => $blockedAt->copy()->addDay(),
        'is_active' => false,
        'hit_count' => 1,
    ]);

    PasaxBlockedIp::query()->create([
        'ip_address' => '198.51.100.77',
        'block_scope' => 'ip',
        'reason' => 'SQL injection',
        'source' => 'auto',
        'blocked_at' => $blockedAt,
        'expires_at' => null,
        'is_active' => true,
        'hit_count' => 4,
    ]);

    $ordinary = PasaxLog::query()->create([
        'ip_address' => '203.0.113.10',
        'device_id' => 'dev-office-1',
        'event_type' => 'custom_form_noise',
        'threat_level' => 'medium',
        'method' => 'POST',
        'path' => '/laporan/harian',
        'full_url' => 'https://app.test/laporan/harian',
        'rule_label' => 'Pola formulir mencurigakan',
        'evidence' => 'Pekanbaru -- Pemerintah Kota',
        'user_agent' => 'Mozilla/5.0 OfficeBrowser',
        'was_blocked' => false,
        'action_taken' => 'logged',
    ]);
    $ordinary->forceFill([
        'created_at' => $blockedAt->copy()->subMinutes(8),
        'updated_at' => $blockedAt->copy()->subMinutes(8),
    ])->save();

    $attack = PasaxLog::query()->create([
        'ip_address' => '198.51.100.77',
        'event_type' => 'sql_injection',
        'threat_level' => 'critical',
        'method' => 'GET',
        'path' => '/search',
        'full_url' => 'https://app.test/search?q=1',
        'rule_label' => 'Indikasi SQL Injection',
        'evidence' => "' OR '1'='1",
        'user_agent' => 'sqlmap/1.7',
        'was_blocked' => true,
        'action_taken' => 'blocked',
    ]);
    $attack->forceFill([
        'created_at' => $blockedAt->copy()->subMinutes(2),
        'updated_at' => $blockedAt->copy()->subMinutes(2),
    ])->save();
}

beforeEach(function () {
    publishBlockedIpReportViews();
    registerBlockedIpReportRoutes();
    seedBlockedIpReportFixture();
});

afterEach(function () {
    File::deleteDirectory(resource_path('views/pages/pasax'));
});

test('blocked ip report groups sanctions by address and reconstructs pre-block activity', function () {
    $report = app(PasaxBlockedIpReportService::class)->build([]);

    expect($report['stats']['unique_ips'])->toBe(2)
        ->and($report['stats']['blocks'])->toBe(3);

    $byIp = collect($report['groups'])->keyBy('ip_address');

    expect($byIp['203.0.113.10']['block_count'])->toBe(2)
        ->and($byIp['203.0.113.10']['leading_event_count'])->toBe(1)
        ->and($byIp['203.0.113.10']['review'])->toBe('perlu_ditinjau')
        ->and($byIp['203.0.113.10']['paths'])->toHaveKey('/laporan/harian')
        ->and($byIp['198.51.100.77']['review'])->toBe('kemungkinan_serangan')
        ->and($byIp['198.51.100.77']['event_types'])->toHaveKey('sql_injection');

    $withTimeline = app(PasaxBlockedIpReportService::class)->attachTimelines(
        [$byIp['203.0.113.10']],
        24,
    );

    expect($withTimeline[0]['timeline'][0]['path'])->toBe('/laporan/harian')
        ->and($withTimeline[0]['timeline'][0]['evidence'])->toContain('Pekanbaru');
});

test('blocked ip report page renders grouped analysis and export actions', function () {
    $response = app(PasaxBlockedIpController::class)->report(
        Request::create('/pasax/blocked-ips/report', 'GET'),
        app(PasaxBlockedIpReportService::class),
    );

    $html = $response->render();

    expect($html)->toContain('Rekap blokir per IP')
        ->and($html)->toContain('203.0.113.10')
        ->and($html)->toContain('198.51.100.77')
        ->and($html)->toContain('/laporan/harian')
        ->and($html)->toContain('Perlu ditinjau')
        ->and($html)->toContain('Unduh ZIP lengkap')
        ->and($html)->toContain('CSV linimasa');
});

test('blocked ip report http page and blocked-ips list expose the recap', function () {
    $admin = $this->createAdminUser();

    $list = $this->actingAs($admin)
        ->withSession(['pasax_dashboard_authenticated' => true])
        ->get(route('pasax.dashboard.blocked-ips'));

    $list->assertOk();
    $list->assertSee('Rekap analisis per IP');
    $list->assertSee(route('pasax.dashboard.blocked-ips.report'), false);

    $report = $this->actingAs($admin)
        ->withSession(['pasax_dashboard_authenticated' => true])
        ->get(route('pasax.dashboard.blocked-ips.report', [
            'review' => 'perlu_ditinjau',
        ]));

    $report->assertOk();
    $report->assertSee('203.0.113.10');
    $report->assertDontSee('198.51.100.77');
    $report->assertSee('/laporan/harian');
});

test('blocked ip report export zip contains summary and timeline evidence', function () {
    $response = $this->actingAs($this->createAdminUser())
        ->withSession(['pasax_dashboard_authenticated' => true])
        ->get(route('pasax.dashboard.blocked-ips.report.export', [
            'dataset' => 'zip',
        ]));

    $response->assertOk();
    expect($response->headers->get('content-type'))->toContain('application/zip');

    $zipPath = $response->baseResponse->getFile()->getPathname();
    $zip = new ZipArchive;
    expect($zip->open($zipPath))->toBeTrue();

    $summary = $zip->getFromName('01-ringkasan-per-ip.csv');
    $timeline = $zip->getFromName('03-linimasa-sampai-blokir.csv');
    $zip->close();

    expect($summary)->toContain('203.0.113.10')
        ->and($summary)->toContain('perlu_ditinjau')
        ->and($timeline)->toContain('/laporan/harian')
        ->and($timeline)->toContain('198.51.100.77')
        ->and($timeline)->toContain('sql_injection');
});

test('blocked ip report csv timeline export includes request path until block', function () {
    $response = $this->actingAs($this->createAdminUser())
        ->withSession(['pasax_dashboard_authenticated' => true])
        ->get(route('pasax.dashboard.blocked-ips.report.export', [
            'dataset' => 'timeline',
        ]));

    $response->assertOk();
    $csv = $response->getContent();

    expect($csv)->toContain('/laporan/harian')
        ->and($csv)->toContain('Pekanbaru -- Pemerintah Kota')
        ->and($csv)->toContain('sql_injection');
});

test('dashboard route files expose the blocked ip report endpoints', function () {
    expect(file_get_contents(dirname(__DIR__, 2).'/routes/pasax-web-blade.php'))
        ->toContain('blocked-ips.report')
        ->and(file_get_contents(dirname(__DIR__, 2).'/stubs/routes/pasax.php.stub'))
        ->toContain('blocked-ips.report.export');
});

test('upgrade from old host routes injects report endpoints without wiping customizations', function () {
    Http::fake([
        'https://repo.packagist.org/p2/pasax/secure-monitor.json' => Http::response([
            'packages' => ['pasax/secure-monitor' => [['version' => 'v99.9.9']]],
        ], 200),
        'https://api.github.com/repos/pasax-dev/pasax-secure-monitor-laravel/tags' => Http::response([], 200),
    ]);

    $routeFile = base_path('routes/pasax.php');
    File::ensureDirectoryExists(dirname($routeFile));
    $original = File::exists($routeFile) ? File::get($routeFile) : null;
    File::put($routeFile, <<<'PHP'
<?php
// KUSTOM HOST LAMA
Route::get('blocked-ips', [PasaxBlockedIpController::class, 'index'])->name('blocked-ips');
Route::get('blocked-ips/{id}', [PasaxBlockedIpController::class, 'show'])->whereNumber('id')->name('blocked-ips.show');
PHP);

    try {
        $this->artisan('pasax:upgrade', [
            '--force' => true,
            '--no-composer' => true,
            '--no-migrate' => true,
        ])->assertSuccessful();

        $updated = File::get($routeFile);
        expect($updated)->toContain('KUSTOM HOST LAMA')
            ->and($updated)->toContain("name('blocked-ips.report')")
            ->and($updated)->toContain("name('blocked-ips.report.export')")
            ->and($updated)->toContain('blocked-ips/{id}');
    } finally {
        if ($original !== null) {
            File::put($routeFile, $original);
        } else {
            @unlink($routeFile);
        }
    }
});

test('upgrade copies missing report view and keeps customized blocked-ips page', function () {
    Http::fake([
        'https://repo.packagist.org/p2/pasax/secure-monitor.json' => Http::response([
            'packages' => ['pasax/secure-monitor' => [['version' => 'v99.9.9']]],
        ], 200),
        'https://api.github.com/repos/pasax-dev/pasax-secure-monitor-laravel/tags' => Http::response([], 200),
    ]);

    $views = resource_path('views/pages/pasax');
    File::ensureDirectoryExists($views);
    File::put($views.'/blocked-ips.blade.php', 'KUSTOM DAFTAR BLOKIR HOST');
    if (File::exists($views.'/blocked-ip-report.blade.php')) {
        File::delete($views.'/blocked-ip-report.blade.php');
    }

    $this->artisan('pasax:upgrade', [
        '--force' => true,
        '--no-composer' => true,
        '--no-migrate' => true,
    ])->assertSuccessful();

    expect(File::get($views.'/blocked-ips.blade.php'))->toBe('KUSTOM DAFTAR BLOKIR HOST')
        ->and(File::exists($views.'/blocked-ip-report.blade.php'))->toBeTrue()
        ->and(File::get($views.'/blocked-ip-report.blade.php'))->toContain('Rekap blokir per IP');
});

test('missing published report view still resolves from package stubs after upgrade', function () {
    config()->set('pasax.dashboard.enabled', true);

    $provider = new PasaxServiceProvider(app());
    $method = new ReflectionMethod($provider, 'registerDashboardViewFallback');
    $method->setAccessible(true);
    $method->invoke($provider);

    $published = resource_path('views/pages/pasax/blocked-ip-report.blade.php');
    if (File::exists($published)) {
        File::delete($published);
    }

    expect(view()->exists('pages.pasax.blocked-ip-report'))->toBeTrue();

    $html = app(PasaxBlockedIpController::class)->report(
        Request::create('/pasax/blocked-ips/report', 'GET'),
        app(PasaxBlockedIpReportService::class),
    )->render();

    expect($html)->toContain('203.0.113.10')
        ->and($html)->toContain('Rekap blokir per IP');
});
