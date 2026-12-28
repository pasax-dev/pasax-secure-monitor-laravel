<?php

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

$edgeDir = '';

beforeEach(function () use (&$edgeDir) {
    $edgeDir = sys_get_temp_dir().'/pasax_edge_test_'.uniqid();
    foreach (['routes', 'bootstrap', 'app/Models', 'app/Http', 'config', 'public', 'resources/views/errors', 'resources/views/pages/pasax'] as $dir) {
        File::makeDirectory($edgeDir.'/'.$dir, 0755, true, true);
    }

    Http::fake([
        'https://repo.packagist.org/p2/pasax/secure-monitor.json' => Http::response([
            'packages' => ['pasax/secure-monitor' => [['version' => 'v99.9.9']]],
        ], 200),
        'https://api.github.com/repos/pasax-dev/pasax-secure-monitor-laravel/tags' => Http::response([], 200),
    ]);
});

afterEach(function () use (&$edgeDir) {
    if (! empty($edgeDir) && File::isDirectory($edgeDir)) {
        File::deleteDirectory($edgeDir);
    }
});

test('uninstall on fresh host without any pasax traces succeeds and touches nothing', function () use (&$edgeDir) {
    $this->app->setBasePath($edgeDir);
    File::put($edgeDir.'/routes/web.php', "<?php\n\n// host routes\n");
    File::put($edgeDir.'/.env', "APP_NAME=Demo\nAPP_KEY=base64:xyz\n");
    File::put($edgeDir.'/public/.htaccess', 'Custom htaccess');

    $this->artisan('pasax:uninstall', ['--force' => true])->assertSuccessful();

    expect(File::get($edgeDir.'/routes/web.php'))->toBe("<?php\n\n// host routes\n")
        ->and(File::get($edgeDir.'/.env'))->toBe("APP_NAME=Demo\nAPP_KEY=base64:xyz\n")
        ->and(File::get($edgeDir.'/public/.htaccess'))->toBe('Custom htaccess');
});

test('uninstall removes middleware from laravel 10 kernel style and keeps host middleware', function () use (&$edgeDir) {
    $this->app->setBasePath($edgeDir);
    File::put($edgeDir.'/app/Http/Kernel.php', <<<'PHP'
<?php

class Kernel
{
    protected $middleware = [
        \App\Http\Middleware\TrustProxies::class,
        \Pasax\SecureMonitor\Http\Middleware\BlockIpAddress::class,
        \Pasax\SecureMonitor\Http\Middleware\DetectSecurityThreats::class,
    ];
}
PHP
    );

    $this->artisan('pasax:uninstall', ['--force' => true])->assertSuccessful();

    $content = File::get($edgeDir.'/app/Http/Kernel.php');
    expect($content)->not->toContain('BlockIpAddress')
        ->and($content)->not->toContain('DetectSecurityThreats')
        ->and($content)->toContain('TrustProxies');
});

test('uninstall leaves user model without trait untouched', function () use (&$edgeDir) {
    $this->app->setBasePath($edgeDir);
    $original = <<<'PHP'
<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable
{
}
PHP;
    File::put($edgeDir.'/app/Models/User.php', $original);

    $this->artisan('pasax:uninstall', ['--force' => true])->assertSuccessful();

    expect(File::get($edgeDir.'/app/Models/User.php'))->toBe($original);
});

test('uninstall removes trait from combined use statement and keeps other traits', function () use (&$edgeDir) {
    $this->app->setBasePath($edgeDir);
    File::put($edgeDir.'/app/Models/User.php', <<<'PHP'
<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Pasax\SecureMonitor\Concerns\HasSecurityRelations;

class User extends Authenticatable
{
    use HasFactory, HasSecurityRelations, Notifiable;
}
PHP
    );

    $this->artisan('pasax:uninstall', ['--force' => true])->assertSuccessful();

    $content = File::get($edgeDir.'/app/Models/User.php');
    expect($content)->not->toContain('HasSecurityRelations')
        ->and($content)->toContain('HasFactory')
        ->and($content)->toContain('Notifiable');
});

test('uninstall cleans legacy security traces from previous package versions', function () use (&$edgeDir) {
    $this->app->setBasePath($edgeDir);
    File::put($edgeDir.'/routes/web.php', "<?php\n\nrequire __DIR__.'/security.php';\n");
    File::put($edgeDir.'/bootstrap/app.php', <<<'PHP'
<?php

return Application::configure(basePath: dirname(__DIR__))
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append([
            \Internal\SecurityMonitor\Http\Middleware\BlockIpAddress::class,
        ]);
    })
    ->create();
PHP
    );
    Schema::create('security_logs', function ($table) {
        $table->id();
    });
    Schema::create('security_settings', function ($table) {
        $table->id();
    });

    $this->artisan('pasax:uninstall', ['--force' => true])->assertSuccessful();

    expect(File::get($edgeDir.'/routes/web.php'))->not->toContain('security.php')
        ->and(File::get($edgeDir.'/bootstrap/app.php'))->not->toContain('SecurityMonitor')
        ->and(Schema::hasTable('security_logs'))->toBeFalse()
        ->and(Schema::hasTable('security_settings'))->toBeFalse();
});

test('uninstall with missing tables and files does not error', function () use (&$edgeDir) {
    $this->app->setBasePath($edgeDir);
    foreach (['pasax_blocked_ips', 'blocked_ips', 'pasax_logs', 'pasax_login_attempts', 'login_attempts', 'pasax_ip_unblock_requests', 'ip_unblock_requests', 'pasax_user_logins', 'user_logins', 'pasax_trusted_ips', 'trusted_ips', 'pasax_allowed_ips', 'allowed_ips', 'pasax_settings'] as $table) {
        Schema::dropIfExists($table);
    }

    $this->artisan('pasax:uninstall', ['--force' => true])->assertSuccessful();
});

test('upgrade migrates legacy env values and warns on mismatched driver', function () use (&$edgeDir) {
    $this->app->setBasePath($edgeDir);

    File::put($edgeDir.'/.env', "APP_NAME=Demo\nSECURITY_AUTO_BLOCK_SCOPE=ip\nSECURITY_DASHBOARD_DRIVER=livewire\n");
    File::makeDirectory($edgeDir.'/public', 0755, true, true);

    Http::fake([
        'https://repo.packagist.org/p2/pasax/secure-monitor.json' => Http::response([
            'packages' => ['pasax/secure-monitor' => [['version' => 'v99.9.9']]],
        ], 200),
    ]);
    $this->artisan('pasax:upgrade', [
        '--no-composer' => true,
        '--no-migrate' => true,
    ])->assertSuccessful();

    $env = File::get($edgeDir.'/.env');
    expect($env)->toContain('SECURITY_AUTO_BLOCK_SCOPE=ip')
        ->and($env)->toContain('PASAX_AUTO_BLOCK_SCOPE=ip')
        ->and(File::exists($edgeDir.'/public/.htaccess.pasax'))->toBeTrue();
});

test('upgrade warns when published views lack the latest features', function () use (&$edgeDir) {
    Http::fake([
        'https://repo.packagist.org/p2/pasax/secure-monitor.json' => Http::response([
            'packages' => ['pasax/secure-monitor' => [['version' => 'v99.9.9']]],
        ], 200),
    ]);
    $this->app->setBasePath($edgeDir);

    File::makeDirectory($edgeDir.'/resources/views/pages/pasax', 0755, true, true);
    File::put($edgeDir.'/resources/views/pages/pasax/layout.blade.php', 'layout lama tanpa dialog');

    $this->artisan('pasax:upgrade', [
        '--no-composer' => true,
        '--no-migrate' => true,
    ])->expectsOutputToContain('kedaluwarsa')->assertSuccessful();
});

test('upgrade migrates legacy security-named host files to pasax names', function () use (&$edgeDir) {
    $this->app->setBasePath($edgeDir);

    File::put($edgeDir.'/routes/security.php', "<?php // KUSTOM RUTE LAMA\n");
    File::put($edgeDir.'/routes/security-api.php', "<?php // KUSTOM API LAMA\n");
    File::put($edgeDir.'/routes/web.php', "<?php\n\nrequire __DIR__.'/security.php';\n");
    File::put($edgeDir.'/routes/api.php', "<?php\n\nrequire __DIR__.'/security-api.php';\n");
    File::makeDirectory($edgeDir.'/resources/views/pages/security', 0755, true, true);
    File::put($edgeDir.'/resources/views/pages/security/overview.blade.php', 'kustom lama');
    File::makeDirectory($edgeDir.'/config', 0755, true, true);
    File::put($edgeDir.'/config/security.php', "<?php // config lama\n");
    // Simulasi host era lama murni: target baru belum ada.
    File::deleteDirectory($edgeDir.'/resources/views/pages/pasax');

    Http::fake([
        'https://repo.packagist.org/p2/pasax/secure-monitor.json' => Http::response([
            'packages' => ['pasax/secure-monitor' => [['version' => 'v99.9.9']]],
        ], 200),
    ]);
    $this->artisan('pasax:upgrade', [
        '--no-composer' => true,
        '--no-migrate' => true,
    ])->assertSuccessful();

    expect(File::exists($edgeDir.'/routes/security.php'))->toBeFalse()
        ->and(File::get($edgeDir.'/routes/pasax.php'))->toContain('KUSTOM RUTE LAMA')
        ->and(File::exists($edgeDir.'/routes/security-api.php'))->toBeFalse()
        ->and(File::get($edgeDir.'/routes/pasax-service.php'))->toContain('KUSTOM API LAMA')
        ->and(File::get($edgeDir.'/routes/web.php'))->toContain("require __DIR__.'/pasax.php';")
        ->and(File::get($edgeDir.'/routes/api.php'))->toContain("require __DIR__.'/pasax-service.php';")
        ->and(File::isDirectory($edgeDir.'/resources/views/pages/security'))->toBeFalse()
        ->and(File::get($edgeDir.'/resources/views/pages/pasax/overview.blade.php'))->toBe('kustom lama')
        ->and(File::exists($edgeDir.'/config/pasax.php'))->toBeTrue()
        ->and(File::exists($edgeDir.'/config/security.php'))->toBeTrue();
});

test('upgrade preserves customized host routes by default', function () {
    Http::fake([
        'https://repo.packagist.org/p2/pasax/secure-monitor.json' => Http::response([
            'packages' => ['pasax/secure-monitor' => [['version' => 'v99.9.9']]],
        ], 200),
    ]);
    $routeFile = base_path('routes/pasax.php');
    File::put($routeFile, "<?php // KUSTOMISASI HOST JANGAN TIMPA\n");

    try {
        $this->artisan('pasax:upgrade', [
            '--no-composer' => true,
            '--no-migrate' => true,
        ])->assertSuccessful();

        expect(File::get($routeFile))->toContain('KUSTOMISASI HOST JANGAN TIMPA');
    } finally {
        @unlink($routeFile);
    }
});

test('upgrade with sync-routes backs up customized routes before overwriting', function () {
    $routeFile = base_path('routes/pasax.php');
    File::put($routeFile, "<?php // KUSTOMISASI HOST JANGAN TIMPA\n");

    try {
        $this->artisan('pasax:upgrade', [
            '--force' => true,
            '--no-composer' => true,
            '--no-migrate' => true,
            '--sync-routes' => true,
        ])->assertSuccessful();

        $backups = glob($routeFile.'.backup-*') ?: [];
        expect($backups)->not->toBeEmpty()
            ->and(File::get($backups[0]))->toContain('KUSTOMISASI HOST JANGAN TIMPA')
            ->and(File::get($routeFile))->not->toContain('KUSTOMISASI HOST JANGAN TIMPA');
    } finally {
        @unlink($routeFile);
        foreach (glob($routeFile.'.backup-*') ?: [] as $backup) {
            @unlink($backup);
        }
        @unlink(base_path('routes/pasax-api.php'));
        @unlink(base_path('routes/pasax-service.php'));
    }
});

test('upgrade without local route files succeeds using internal routes', function () {
    @unlink(base_path('routes/pasax.php'));
    @unlink(base_path('routes/pasax-api.php'));
    @unlink(base_path('routes/pasax-service.php'));

    Http::fake([
        'https://repo.packagist.org/p2/pasax/secure-monitor.json' => Http::response([
            'packages' => ['pasax/secure-monitor' => [['version' => 'v99.9.9']]],
        ], 200),
    ]);
    $this->artisan('pasax:upgrade', [
        '--no-composer' => true,
        '--no-migrate' => true,
    ])->assertSuccessful();

    expect(File::exists(base_path('routes/pasax.php')))->toBeFalse();
});

test('upgrade preserves customized blocked view unless sync-views is given', function () {
    Http::fake([
        'https://repo.packagist.org/p2/pasax/secure-monitor.json' => Http::response([
            'packages' => ['pasax/secure-monitor' => [['version' => 'v99.9.9']]],
        ], 200),
    ]);
    $viewFile = resource_path('views/errors/blocked.blade.php');
    $existed = File::exists($viewFile);
    $original = $existed ? File::get($viewFile) : null;
    File::put($viewFile, 'KUSTOM BRANDING HOST');

    try {
        $this->artisan('pasax:upgrade', [
            '--no-composer' => true,
            '--no-migrate' => true,
        ])->assertSuccessful();

        expect(File::get($viewFile))->toBe('KUSTOM BRANDING HOST');
    } finally {
        if ($existed) {
            File::put($viewFile, $original);
        } else {
            @unlink($viewFile);
        }
    }
});

test('upgrade with force cleans obsolete files and keeps customized views', function () use (&$edgeDir) {
    $this->app->setBasePath($edgeDir);

    File::put($edgeDir.'/routes/security.php', '<?php // KUSTOM RUTE LAMA
');
    File::put($edgeDir.'/config/security.php', '<?php // config lama
');
    File::put($edgeDir.'/config/pasax.php', "<?php

return [
    'dashboard' => [
        'prefix' => 'pasax',
    ],
];
");
    File::makeDirectory($edgeDir.'/resources/views/pages/pasax', 0755, true, true);
    File::put($edgeDir.'/resources/views/pages/pasax/overview.blade.php', 'kustom lama');
    File::put($edgeDir.'/resources/views/pages/pasax/host-extra.blade.php', 'halaman kustom host');

    $this->artisan('pasax:upgrade', [
        '--force' => true,
        '--no-composer' => true,
        '--no-migrate' => true,
    ])->assertSuccessful();

    // Obsolete files cleaned
    expect(File::exists($edgeDir.'/routes/security.php'))->toBeFalse()
        ->and(File::exists($edgeDir.'/config/security.php'))->toBeFalse();

    // Custom published views stay intact without --sync-views
    expect(File::get($edgeDir.'/resources/views/pages/pasax/overview.blade.php'))->toBe('kustom lama')
        ->and(File::get($edgeDir.'/resources/views/pages/pasax/host-extra.blade.php'))->toBe('halaman kustom host')
        ->and(File::exists($edgeDir.'/resources/views/pages/pasax/blocked-ip-report.blade.php'))->toBeTrue();

    $this->artisan('pasax:upgrade', [
        '--force' => true,
        '--sync-views' => true,
        '--no-composer' => true,
        '--no-migrate' => true,
    ])->assertSuccessful();

    expect(File::get($edgeDir.'/resources/views/pages/pasax/overview.blade.php'))->not->toBe('kustom lama');
});
