<?php

namespace absdev\Modules\Tests;

use absdev\Modules\Contracts\RepositoryInterface;
use absdev\Modules\LaravelModulesServiceProvider;
use Illuminate\Filesystem\Filesystem;
use Orchestra\Testbench\TestCase;
use RuntimeException;

abstract class ModuleTestCase extends TestCase
{
    protected string $sandbox;

    protected function setUp(): void
    {
        $this->sandbox = sys_get_temp_dir().'/laravel-modules-'.bin2hex(random_bytes(12));
        if (! mkdir($this->sandbox, 0700)) {
            throw new RuntimeException('Could not create module test directory.');
        }

        parent::setUp();
    }

    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            (new Filesystem)->deleteDirectory($this->sandbox);
        }
    }

    protected function getPackageProviders($app)
    {
        return [LaravelModulesServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app->useStoragePath($this->sandbox.'/storage');
        $app['config']->set([
            'cache.default' => 'array',
            'logging.default' => 'single',
            'logging.channels.single.path' => $this->sandbox.'/laravel.log',
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'session.driver' => 'array',
            'view.compiled' => $this->sandbox.'/views',
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);

        // The provider merges config at boot and only fills missing top-level keys.
        $modules = require __DIR__.'/../config/config.php';
        $modules['paths']['modules'] = $this->sandbox.'/Modules';
        $modules['paths']['assets'] = $this->sandbox.'/public/modules';
        $modules['paths']['migration'] = $this->sandbox.'/published-migrations';
        $modules['activators']['file']['statuses-file'] = $this->sandbox.'/statuses.json';
        $modules['cache']['enabled'] = false;
        $app['config']->set('modules', $modules);
    }

    protected function repository(): RepositoryInterface
    {
        return $this->app['modules'];
    }

    protected function module(string $name, array $attributes = [], ?string $root = null): string
    {
        $path = ($root ?? $this->sandbox.'/Modules').'/'.$name;
        $this->write($path.'/module.json', json_encode($attributes + [
            'name' => $name,
            'alias' => strtolower($name),
            'description' => '',
            'order' => 0,
            'providers' => [],
            'files' => [],
        ], JSON_THROW_ON_ERROR));

        return $path;
    }

    protected function write(string $path, string $contents): void
    {
        $files = $this->app['files'];
        $files->ensureDirectoryExists(dirname($path));
        $files->put($path, $contents);
    }

    protected function migrateStatuses(): void
    {
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
    }
}
