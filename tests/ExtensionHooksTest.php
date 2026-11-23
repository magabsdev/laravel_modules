<?php

namespace absdev\Modules\Tests;

use absdev\Modules\Commands\GeneratorCommand;
use absdev\Modules\Commands\HelperMakeCommand;
use absdev\Modules\Commands\SupportMakeCommand;
use absdev\Modules\Commands\TraitMakeCommand;
use absdev\Modules\Contracts\ActivatorInterface;
use absdev\Modules\Contracts\RepositoryInterface;
use absdev\Modules\Generators\ModuleGenerator;
use absdev\Modules\LaravelModulesServiceProvider;
use absdev\Modules\ModulesServiceProvider;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Mockery;

class ExtensionHooksTest extends ModuleTestCase
{
    public function test_custom_generator_inherits_the_modules_root_namespace(): void
    {
        $module = $this->module('Sample');
        $command = new class extends GeneratorCommand {
            protected $signature = 'fixture:generate {name} {module}';

            protected string $argumentName = 'name';

            protected function getTemplateContents(): string
            {
                $module = $this->laravel['modules']->findOrFail($this->argument('module'));

                return '<?php namespace '.$this->getClassNamespace($module).'; class '.$this->getClass().' {}';
            }

            protected function getDestinationFilePath(): string
            {
                return module_path($this->argument('module'), $this->getClass().'.php');
            }
        };
        $this->app->make(Kernel::class)->registerCommand($command);

        $this->artisan('fixture:generate', ['module' => 'Sample', 'name' => 'CustomClass'])->assertSuccessful();
        $contents = file_get_contents($module.'/CustomClass.php');
        self::assertSame('<?php namespace Modules\Sample; class CustomClass {}', $contents);
        self::assertNotEmpty(token_get_all($contents, TOKEN_PARSE));
    }

    public function test_specialized_generators_expose_stable_naming_hooks_to_subclasses(): void
    {
        $helper = new class extends HelperMakeCommand {
            public function getFileName()
            {
                return parent::getFileName();
            }
        };
        $support = new class extends SupportMakeCommand {
            public function getFileName()
            {
                return parent::getFileName();
            }
        };
        $trait = new class extends TraitMakeCommand {
            public function getFileName()
            {
                return parent::getFileName();
            }
        };

        $helper->setLaravel($this->app);
        self::assertSame('Helpers', $helper->getDefaultNamespace());
        config(['modules.paths.generator.helpers.namespace' => 'Custom\Helpers']);
        self::assertSame('Custom\Helpers', $helper->getDefaultNamespace());
        self::assertSame('helper', $helper->getFileName());
        self::assertSame('ModuleInfo', $support->getFileName());
        self::assertSame('trait', $trait->getFileName());
    }

    public function test_module_generator_can_be_configured_and_invoked_directly(): void
    {
        $this->migrateStatuses();
        $repository = $this->repository();
        $config = $this->app['config'];
        $files = $this->app['files'];
        $activator = $this->app->make(ActivatorInterface::class);
        $console = Mockery::mock(Command::class);
        $console->shouldReceive('info')->once()->with('Created : '.$this->sandbox.'/Modules/Manual/module.json');
        $console->shouldReceive('info')->once()->with('Module [Manual] created successfully.');
        $replacements = $repository->config('stubs.replacements');
        $replacements['json'] = array_values(array_diff($replacements['json'], ['PROVIDER_NAMESPACE']));
        $folders = array_map(
            static fn (array $folder): array => array_replace($folder, ['generate' => false]),
            $config->get('modules.paths.generator'),
        );
        $config->set(['modules.stubs.replacements' => $replacements, 'modules.paths.generator' => $folders]);

        $generator = new ModuleGenerator('Manual', $repository, $config, $files, $console, $activator);
        self::assertSame($config, $generator->getConfig());
        self::assertSame($files, $generator->getFilesystem());
        self::assertSame($console, $generator->getConsole());
        self::assertSame($repository, $generator->getModule());
        self::assertSame($replacements, $generator->getReplacements());

        self::assertSame(0, $generator->setPlain(true)->setActive(true)->generate());
        $module = $repository->findOrFail('Manual');
        self::assertSame([], $module->get('providers'));
        self::assertTrue($module->isEnabled());
    }

    public function test_laravel_provider_registers_repository_singleton_with_configured_module_path(): void
    {
        $provider = $this->app->getProvider(LaravelModulesServiceProvider::class);
        $this->app->forgetInstance(RepositoryInterface::class);
        $provider->register();

        $module = $this->module('Sample');
        $repository = $this->app->make(RepositoryInterface::class);
        self::assertSame($repository, $this->app->make(RepositoryInterface::class));
        self::assertSame($repository, $this->app->make('modules'));
        self::assertSame($module, $repository->findOrFail('Sample')->getPath());
    }

    public function test_custom_module_provider_can_inherit_default_lifecycle_hooks(): void
    {
        $repository = $this->repository();
        $provider = new class($this->app) extends ModulesServiceProvider {
            protected function registerServices() {}
        };

        $this->app->register($provider);
        self::assertTrue($this->app->providerIsLoaded($provider::class));
        self::assertSame($repository::class, $this->repository()::class);
        self::assertArrayHasKey('module:list', Artisan::all());
    }
}
