<?php

namespace absdev\Modules\Tests;

use absdev\Modules\Activators\DatabaseActivator;
use absdev\Modules\Activators\FileActivator;
use absdev\Modules\Exceptions\InvalidAssetPath;
use absdev\Modules\Exceptions\ModuleNotFoundException;
use Illuminate\Support\Facades\Event;

class RepositoryTest extends ModuleTestCase
{
    public function test_discovers_modules_from_primary_explicit_and_configured_paths(): void
    {
        $base = $this->module('Base', ['alias' => 'shared']);
        $this->module('Consumer', ['requires' => ['shared', 'missing']], $this->sandbox.'/Extra');
        $this->module('Vendor', [], $this->sandbox.'/Vendor');
        $this->write($this->sandbox.'/Modules/NoManifest/README.md', '# Ignored');

        $repository = $this->repository()->addLocation($this->sandbox.'/Extra');
        self::assertSame(['Consumer', 'Base'], array_keys($repository->all()));

        config(['modules.scan.enabled' => true, 'modules.scan.paths' => [$this->sandbox.'/Vendor/*']]);
        self::assertCount(3, $repository);
        self::assertSame($base, $repository->findOrFail('BASE')->getPath());
        self::assertSame('Base', $repository->findByAlias('shared')->getName());
        [$dependency, $missing] = $repository->findRequirements('Consumer');
        self::assertSame('Base', $dependency->getName());
        self::assertNull($missing);
        self::assertNull($repository->find('NoManifest'));
        self::assertSame($base.'/Config', module_path('Base', 'Config'));
        self::assertSame($this->sandbox.'/Modules/NewModule/', $repository->getModulePath('new-module'));

        $this->expectException(ModuleNotFoundException::class);
        $repository->findOrFail('Missing');
    }

    public function test_cached_discovery_refreshes_when_cache_is_cleared(): void
    {
        config(['modules.cache.enabled' => true]);
        $this->module('First');
        self::assertSame(['First'], array_keys($this->repository()->all()));

        $this->module('Second');
        self::assertSame(['First'], array_keys($this->repository()->all()));
        $this->app['cache']->forget(config('modules.cache.key'));
        self::assertSame(['First', 'Second'], array_keys($this->repository()->all()));
    }

    public function test_activates_orders_and_deletes_modules_using_database_statuses(): void
    {
        $this->migrateStatuses();
        $alpha = $this->module('Alpha', ['order' => 20]);
        $this->module('Beta', ['order' => 10]);
        Event::fake();
        $repository = $this->repository();

        $repository->enable('Alpha');
        $repository->enable('Beta');
        self::assertSame(['Beta', 'Alpha'], array_keys($repository->getOrdered()));
        self::assertSame(['Alpha', 'Beta'], array_keys($repository->getOrdered('desc')));

        $repository->disable('Beta');
        self::assertSame(['Alpha'], array_keys($repository->allEnabled()));
        self::assertTrue($repository->isDisabled('Beta'));
        self::assertSame(['Beta'], array_keys($repository->allDisabled()));
        $this->assertDatabaseHas('module_statuses', ['module' => 'Beta', 'enabled' => false]);

        self::assertTrue($repository->delete('Alpha'));
        self::assertDirectoryDoesNotExist($alpha);
        $this->assertDatabaseMissing('module_statuses', ['module' => 'Alpha']);
        (new DatabaseActivator)->reset();
        $this->assertDatabaseCount('module_statuses', 0);
    }

    public function test_database_activator_tolerates_a_missing_status_table(): void
    {
        $this->module('Alpha');
        $module = $this->repository()->findOrFail('Alpha');
        $activator = new DatabaseActivator;
        $activator->disable($module);
        $activator->delete($module);
        $activator->reset();
        self::assertTrue($activator->hasStatus($module, true));
    }

    public function test_file_activation_persists_across_instances_and_supports_reset(): void
    {
        $this->module('Alpha');
        $module = $this->repository()->findOrFail('Alpha');
        $activator = new FileActivator($this->app);

        self::assertTrue($activator->hasStatus($module, false));
        $activator->enable($module);
        self::assertTrue((new FileActivator($this->app))->hasStatus($module, true));
        $activator->disable($module);
        self::assertTrue((new FileActivator($this->app))->hasStatus($module, false));
        $activator->enable($module);
        $activator->delete($module);
        self::assertSame([], json_decode(file_get_contents($activator->getStatusesFilePath()), true));
        $activator->enable($module);
        $activator->reset();
        self::assertTrue((new FileActivator($this->app))->hasStatus($module, false));
    }

    public function test_file_activator_invalidates_cached_statuses_after_a_write(): void
    {
        config(['modules.cache.enabled' => true]);
        $this->module('Sample');
        $module = $this->repository()->findOrFail('Sample');
        $activator = new FileActivator($this->app);
        self::assertTrue($this->app['cache']->has(config('modules.activators.file.cache-key')));
        $activator->enable($module);
        self::assertFalse($this->app['cache']->has(config('modules.activators.file.cache-key')));
        self::assertTrue((new FileActivator($this->app))->hasStatus($module, true));
    }

    public function test_asset_urls_require_a_module_prefix(): void
    {
        self::assertStringEndsWith('/modules/alpha/css/app.css', $this->repository()->asset('alpha:css/app.css'));
        $this->expectException(InvalidAssetPath::class);
        $this->repository()->asset('css/app.css');
    }
}
