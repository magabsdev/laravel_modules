<?php

namespace absdev\Modules\Tests;

use absdev\Modules\Commands\SeedMakeCommand;
use absdev\Modules\Commands\SyncModuleStatusesCommand;
use absdev\Modules\Contracts\RepositoryInterface;
use absdev\Modules\LaravelModulesServiceProvider;
use absdev\Modules\Providers\ConsoleServiceProvider;
use absdev\Modules\Publishing\AssetPublisher;
use Illuminate\Console\Command;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\AliasLoader;
use Illuminate\Support\Facades\Artisan;
use Mockery;

class ServiceAndCacheCoverageTest extends ModuleTestCase
{
    public function test_declared_provider_services_are_available_through_the_container_and_artisan(): void
    {
        $provider = $this->app->getProvider(LaravelModulesServiceProvider::class);
        foreach ($provider->provides() as $service) {
            $repository = $this->app->make($service);
            self::assertInstanceOf(RepositoryInterface::class, $repository);
            self::assertSame($this->sandbox.'/Modules', $repository->getPath());
        }
        self::assertSame([RepositoryInterface::class, 'modules'], $provider->provides());

        $console = $this->app->getProvider(ConsoleServiceProvider::class);
        $commands = collect(Artisan::all())->map(fn ($command) => $command::class);
        self::assertContains(SeedMakeCommand::class, $console->provides());
        self::assertContains(SyncModuleStatusesCommand::class, $console->provides());
        self::assertSame([], array_values(array_diff($console->provides(), $commands->all())));
    }

    public function test_module_registration_adds_manifest_aliases(): void
    {
        $alias = 'ModuleFixtureAlias';
        $loader = AliasLoader::getInstance();
        $previous = $loader->getAliases();
        $this->module('Sample', ['aliases' => [$alias => Filesystem::class]]);

        try {
            $this->repository()->findOrFail('Sample')->register();
            self::assertSame(Filesystem::class, $loader->getAliases()[$alias]);
        } finally {
            $loader->setAliases($previous);
        }
    }

    public function test_vapor_uses_the_config_cache_directory_for_module_services(): void
    {
        $this->module('Sample');
        $module = $this->repository()->findOrFail('Sample');
        $key = 'VAPOR_MAINTENANCE_MODE';
        $previous = getenv($key);
        putenv($key.'=1');
        try {
            self::assertSame(
                dirname($this->app->getCachedConfigPath()).'/sample_module.php',
                $module->getCachedServicesPath(),
            );
        } finally {
            putenv($previous === false ? $key : $key.'='.$previous);
        }
    }

    public function test_seed_generator_invalidates_cached_module_discovery(): void
    {
        config(['modules.cache.enabled' => true]);
        $sample = $this->module('Sample');
        $repository = $this->repository();
        self::assertSame(['Sample'], array_keys($repository->all()));

        $this->module('NewModule');
        self::assertSame(['Sample'], array_keys($repository->all()));
        $this->artisan('module:make-seed', ['module' => 'Sample', 'name' => 'Audit'])->assertSuccessful();
        self::assertFileExists($sample.'/Database/Seeders/AuditTableSeeder.php');
        self::assertSame(['NewModule', 'Sample'], array_keys($repository->all()));
    }

    public function test_publishing_reports_copy_failure_and_can_suppress_success_output(): void
    {
        $source = $this->module('Sample').'/Resources/assets';
        $destination = $this->sandbox.'/published/sample';
        $this->write($source.'/app.txt', 'source');
        $module = $this->repository()->findOrFail('Sample');
        $repository = Mockery::mock(RepositoryInterface::class);
        $files = Mockery::mock(Filesystem::class)->makePartial();
        $repository->shouldReceive('getFiles')->andReturn($files);
        $repository->shouldReceive('assetPath')->with('sample')->andReturn($destination);
        $files->shouldReceive('copyDirectory')->once()->with($source, $destination)->andReturnFalse();

        $console = Mockery::mock(Command::class);
        $console->shouldReceive('error')->once();
        $console->shouldNotReceive('line');
        $publisher = (new AssetPublisher($module))->setRepository($repository)->setConsole($console)->hideMessage();
        self::assertSame($repository, $publisher->getRepository());
        self::assertSame($console, $publisher->getConsole());

        $publisher->publish();
        self::assertFileDoesNotExist($destination.'/app.txt');

        $publisher->setRepository($this->repository())->publish();
        self::assertSame('source', file_get_contents($this->repository()->assetPath('sample').'/app.txt'));
    }

    public function test_bulk_update_merges_enabled_module_scripts_in_module_order(): void
    {
        $this->migrateStatuses();
        $this->app->setBasePath($this->sandbox);
        $this->write(base_path('composer.json'), '{"scripts":{}}');
        foreach (['First' => 1, 'Second' => 2] as $name => $order) {
            $path = $this->module($name, ['order' => $order]);
            $this->write($path.'/composer.json', json_encode(['scripts' => ['check' => [$name]]], JSON_THROW_ON_ERROR));
            $this->repository()->enable($name);
        }
        $this->module('Disabled');
        $this->repository()->disable('Disabled');

        $directory = getcwd();
        try {
            $this->artisan('module:update')->assertSuccessful();
        } finally {
            chdir($directory);
        }
        $composer = json_decode(file_get_contents(base_path('composer.json')), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['First', 'Second'], $composer['scripts']['check']);
    }
}
