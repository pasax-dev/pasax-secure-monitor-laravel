<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Pasax\SecureMonitor\Models\BlockedIp;
use Pasax\SecureMonitor\Models\SecurityLog;
use Pasax\SecureMonitor\Services\PasaxService;
use Pasax\SecureMonitor\Tests\TestUser;

beforeEach(function () {
    config()->set('pasax.enabled', true);
    config()->set('pasax.block_enforcement', true);
    config()->set('pasax.auto_block.enabled', true);
    config()->set('pasax.auto_block.threshold', 3);
    config()->set('pasax.auto_block.scope', 'device');
    config()->set('pasax.instant_block.enabled', true);
    config()->set('pasax.instant_block.scope', 'device');
});

test('admin can retrieve current security settings via api', function () {
    $admin = TestUser::create([
        'name' => 'Admin User',
        'email' => 'admin-settings@example.com',
        'password' => bcrypt('password'),
        'role' => 'admin',
    ]);

    $response = $this->actingAs($admin)->getJson('/api/pasax/settings');

    $response->assertSuccessful();
    $response->assertJson([
        'success' => true,
        'settings' => [
            'auto_block_scope' => 'device',
            'instant_block_scope' => 'device',
            'auto_block_enabled' => true,
            'auto_block_threshold' => 3,
        ],
    ]);
});

test('auto-block honors user-configured threat levels', function () {
    config()->set('pasax.auto_block.scope', 'ip');

    $service = app(PasaxService::class);

    // Default: high + critical dihitung.
    expect($service->autoBlockLevels())->toBe(['high', 'critical']);

    // User membatasi hanya critical: high tidak lagi memicu.
    $service->updateSettings(['auto_block_levels' => ['critical']]);
    expect($service->autoBlockLevels())->toBe(['critical']);

    $ip = '198.51.100.77';
    foreach (range(1, 5) as $i) {
        SecurityLog::create([
            'ip_address' => $ip,
            'event_type' => 'threat_detected',
            'threat_level' => 'high',
            'path' => "/?q=union-select-{$i}",
        ]);
    }

    expect($service->autoBlockIfNeeded($ip))->toBeNull();

    // Kembalikan high: ambang tercapai → blokir.
    $service->updateSettings(['auto_block_levels' => ['high', 'critical']]);
    expect($service->autoBlockIfNeeded($ip))->not->toBeNull();

    // Nilai invalid diabaikan, pengaturan lama bertahan.
    $service->updateSettings(['auto_block_levels' => ['bogus']]);
    expect($service->autoBlockLevels())->toBe(['high', 'critical']);
});

test('admin can update settings to switch between device and ip scope', function () {
    $admin = TestUser::create([
        'name' => 'Admin User 2',
        'email' => 'admin-settings2@example.com',
        'password' => bcrypt('password'),
        'role' => 'admin',
    ]);

    $service = app(PasaxService::class);

    // 1. Update to IP scope
    $response = $this->actingAs($admin)->postJson('/api/pasax/settings', [
        'threat_map_enabled' => true,
        'auto_block_scope' => 'ip',
        'instant_block_scope' => 'ip',
        'auto_block_threshold' => 5,
    ]);

    $response->assertSuccessful();
    $response->assertJson([
        'success' => true,
        'settings' => [
            'threat_map_enabled' => true,
            'auto_block_scope' => 'ip',
            'instant_block_scope' => 'ip',
            'auto_block_threshold' => 5,
        ],
    ]);

    expect($service->getSetting('auto_block.scope'))->toBe('ip');
    expect($service->isThreatMapEnabled())->toBeTrue();
    expect($service->getSetting('instant_block.scope'))->toBe('ip');
    expect($service->getSetting('auto_block.threshold'))->toBe(5);

    // 2. Switch back to device scope
    $response2 = $this->actingAs($admin)->postJson('/api/pasax/settings', [
        'threat_map_enabled' => false,
        'auto_block_scope' => 'device',
        'instant_block_scope' => 'device',
        'auto_block_threshold' => 3,
    ]);

    $response2->assertSuccessful();
    $response2->assertJson([
        'success' => true,
        'settings' => [
            'threat_map_enabled' => false,
            'auto_block_scope' => 'device',
            'instant_block_scope' => 'device',
            'auto_block_threshold' => 3,
        ],
    ]);

    expect($service->getSetting('auto_block.scope'))->toBe('device');
    expect($service->isThreatMapEnabled())->toBeFalse();
    expect($service->getSetting('instant_block.scope'))->toBe('device');
});

test('dynamic setting switches auto block behavior from device isolation to entire router ip', function () {
    $service = app(PasaxService::class);
    $sharedRouterIp = '103.247.10.99';
    $attackerDeviceId = 'attacker-device-99';
    $innocentDeviceId = 'innocent-device-99';

    // 1. With default 'device' scope: only attacker device is quarantined
    $service->setSetting('auto_block.scope', 'device');
    $service->setSetting('auto_block.threshold', 2);

    for ($i = 1; $i <= 2; $i++) {
        $this->withServerVariables(['REMOTE_ADDR' => $sharedRouterIp])
            ->withHeaders(['X-Device-Id' => $attackerDeviceId])
            ->get('/?search='.urlencode("<script>alert({$i})</script>"));
    }

    $block = BlockedIp::query()->where('ip_address', $sharedRouterIp)->first();
    expect($block)->not->toBeNull();
    expect($block->block_scope)->toBe('device');

    // Attacker is 403, innocent is NOT 403
    $this->withServerVariables(['REMOTE_ADDR' => $sharedRouterIp])
        ->withHeaders(['X-Device-Id' => $attackerDeviceId])
        ->get('/')
        ->assertForbidden();

    $innocentRes = $this->withServerVariables(['REMOTE_ADDR' => $sharedRouterIp])
        ->withHeaders(['X-Device-Id' => $innocentDeviceId])
        ->get('/');
    expect($innocentRes->status())->not->toBe(403);

    // 2. Change setting dynamically to 'ip' scope
    $service->setSetting('auto_block.scope', 'ip');
    $service->setSetting('auto_block.threshold', 2);
    BlockedIp::query()->delete();

    $newAttackerIp = '103.247.10.100';
    for ($i = 1; $i <= 2; $i++) {
        $this->withServerVariables(['REMOTE_ADDR' => $newAttackerIp])
            ->withHeaders(['X-Device-Id' => 'attacker-new'])
            ->get('/?search='.urlencode("<script>alert({$i})</script>"));
    }

    $ipBlock = BlockedIp::query()->where('ip_address', $newAttackerIp)->first();
    expect($ipBlock)->not->toBeNull();
    expect($ipBlock->block_scope)->toBe('ip');

    // Now everyone from this IP is blocked because scope is 'ip'
    $this->withServerVariables(['REMOTE_ADDR' => $newAttackerIp])
        ->withHeaders(['X-Device-Id' => 'innocent-new'])
        ->get('/')
        ->assertForbidden();
});

test('dashboard back url defaults to slash and falls back properly', function () {
    $service = app(PasaxService::class);

    // Default configuration
    expect($service->getDashboardBackUrl())->toBe('/');

    // If config changes
    config()->set('pasax.dashboard.back_url', '/admin/overview');
    expect($service->getDashboardBackUrl())->toBe('/admin/overview');

    // Setting in DB overrides config
    $service->setSetting('dashboard.back_url', 'https://example.com/admin');
    expect($service->getDashboardBackUrl())->toBe('https://example.com/admin');

    // Empty string falls back to default
    $service->updateSettings(['back_url' => '']);
    expect($service->getDashboardBackUrl())->toBe('/');
});

test('admin can update dashboard back url via api and settings form', function () {
    $admin = TestUser::create([
        'name' => 'Super Admin',
        'email' => 'admin-backurl@example.com',
        'password' => bcrypt('password'),
        'role' => 'admin',
    ]);

    $service = app(PasaxService::class);

    // 1. Update via JSON API
    $response = $this->actingAs($admin)->postJson('/api/pasax/settings', [
        'back_url' => '/custom-admin-dashboard',
    ]);

    $response->assertSuccessful();
    $response->assertJson([
        'success' => true,
        'settings' => [
            'back_url' => '/custom-admin-dashboard',
        ],
    ]);
    expect($service->getDashboardBackUrl())->toBe('/custom-admin-dashboard');

    // Ensure dashboard views and routes are loaded
    $viewsTarget = resource_path('views/pages/pasax');
    File::ensureDirectoryExists($viewsTarget);
    File::copyDirectory(
        dirname(__DIR__, 2).'/stubs/blade/pages/pasax',
        $viewsTarget,
    );
    require dirname(__DIR__, 2).'/routes/pasax-web-blade.php';
    Route::getRoutes()->refreshNameLookups();

    // 2. Settings blade page renders the updated back url and test button
    $page = $this->actingAs($admin)->get(route('pasax.dashboard.settings'));
    $page->assertSuccessful();
    $page->assertSee('/custom-admin-dashboard');
    $page->assertSee(__('Integrasi Navigasi: URL Kembali ke Dashboard Aplikasi Host'));
    $page->assertSee('Dashboard Utama');
    $page->assertSee('rel="icon"', false);
});
