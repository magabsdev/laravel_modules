<?php

namespace absdev\Modules\Tests;

use absdev\Modules\Process\Installer;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\DataProvider;

class PackageIntegrationTest extends ModuleTestCase
{
    #[DataProvider('fileLoadingPhases')]
    public function test_enabled_modules_register_providers_load_files_and_boot_translations(bool $onBoot): void
    {
        $this->migrateStatuses();
        $path = $this->module('Sample', [
            'providers' => [FixtureModuleProvider::class],
            'files' => ['bootstrap.php'],
        ]);
        $this->write($path.'/bootstrap.php', "<?php app()->instance('fixture.module.file', true);");
        $this->write($path.'/Resources/lang/en/messages.php', "<?php return ['greeting' => 'Hello from the module'];");
        $this->module('Inactive', ['files' => ['should-not-load.php']]);
        $this->repository()->enable('Sample');
        $this->repository()->disable('Inactive');
        config(['modules.register.files' => $onBoot ? 'boot' : 'register']);
        $registered = [];
        $booted = [];
        $this->app['events']->listen('modules.sample.register', function ($module) use (&$registered): void {
            $registered[] = $module->getName();
        });
        $this->app['events']->listen('modules.sample.boot', function ($module) use (&$booted): void {
            $booted[] = $module->getName();
        });

        $this->repository()->register();
        self::assertTrue($this->app->make('fixture.module.provider'));
        self::assertSame(!$onBoot, $this->app->bound('fixture.module.file'));
        $this->repository()->boot();
        self::assertTrue($this->app->make('fixture.module.file'));
        self::assertSame('Hello from the module', __('sample::messages.greeting'));
        self::assertSame(['Sample'], $registered);
        self::assertSame(['Sample'], $booted);
        self::assertSame($path, $this->repository()->toCollection()->toArray()['Sample']['path']);
    }

    public static function fileLoadingPhases(): array
    {
        return ['register' => [false], 'boot' => [true]];
    }

    public function test_installer_selects_git_subtree_and_composer_commands_without_fetching(): void
    {
        $repository = $this->repository();
        $composer = (new Installer('vendor/sample-module'))->setRepository($repository);
        self::assertSame('SampleModule', $composer->getModuleName());
        self::assertSame($this->sandbox.'/Modules/SampleModule/', $composer->getDestinationPath());
        self::assertStringContainsString('composer require vendor/sample-module:dev-master', $composer->getProcess()->getCommandLine());

        $git = (new Installer('vendor/sample-module', 'release', 'github-https'))
            ->setRepository($repository)->setPath($this->sandbox.'/clone');
        self::assertSame('https://github.com/vendor/sample-module.git', $git->getRepoUrl());
        self::assertStringContainsString('git clone https://github.com/vendor/sample-module.git '.$this->sandbox.'/clone', $git->getProcess()->getCommandLine());
        self::assertStringEndsWith('git checkout release', $git->getProcess()->getCommandLine());

        $tree = (new Installer('vendor/sample-module', null, 'gitlab', true))->setRepository($repository);
        self::assertSame('master', $tree->getBranch());
        self::assertStringContainsString('git remote add SampleModule git@gitlab.com:vendor/sample-module.git', $tree->getProcess()->getCommandLine());
        self::assertStringContainsString('git subtree add', $tree->getProcess()->getCommandLine());
    }

    public function test_install_command_handles_a_missing_and_an_empty_manifest(): void
    {
        $this->app->setBasePath($this->sandbox);
        $this->artisan('module:install')->expectsOutput("File 'modules.json' does not exist in your project root.")->assertFailed();
        $this->write(base_path('modules.json'), '{"require":[]}');
        $this->artisan('module:install')->assertSuccessful();
    }

    public function test_install_update_and_dump_pass_arguments_to_a_local_composer_fixture(): void
    {
        $this->app->setBasePath($this->sandbox);
        $module = $this->module('Sample');
        $calls = $this->sandbox.'/composer-calls.log';
        $bin = $this->sandbox.'/bin';
        $this->write($bin.'/composer', '#!/bin/sh'.PHP_EOL.'printf "%s|%s\\n" "$(pwd -P)" "$*" >> '.escapeshellarg($calls).PHP_EOL);
        chmod($bin.'/composer', 0700);

        $previousPath = getenv('PATH');
        $previousDirectory = getcwd();
        putenv('PATH='.$bin.PATH_SEPARATOR.$previousPath);
        try {
            $this->write(base_path('modules.json'), '{"require":[{"name":"vendor/sample","version":"1.2.3"}]}');
            $this->artisan('module:install', ['--no-update' => true, '--timeout' => 10])->assertSuccessful();
            $this->write(base_path('composer.json'), '{"scripts":{}}');
            $this->write($module.'/composer.json', '{"require":{"vendor/runtime":"^2.0"},"require-dev":{"vendor/dev":"^3.0"}}');
            $this->artisan('module:install', ['name' => 'vendor/sample', 'version' => '2.0.0'])->assertSuccessful();
            $this->artisan('module:dump')->assertSuccessful();
            $this->artisan('module:dump', ['module' => 'Sample'])->assertSuccessful();
        } finally {
            putenv($previousPath === false ? 'PATH' : 'PATH='.$previousPath);
            chdir($previousDirectory);
        }

        self::assertSame([
            realpath($this->sandbox).'|require vendor/sample:1.2.3',
            realpath($this->sandbox).'|require vendor/sample:2.0.0',
            realpath($this->sandbox).'|require vendor/runtime:^2.0',
            realpath($this->sandbox).'|require --dev vendor/dev:^3.0',
            realpath($module).'|dump -o -n -q',
            realpath($module).'|dump -o -n -q',
        ], file($calls, FILE_IGNORE_NEW_LINES));
    }

    public function test_git_install_passes_explicit_destination_and_branch_to_the_local_process(): void
    {
        $this->app->setBasePath($this->sandbox);
        $bin = $this->sandbox.'/bin';
        $log = $this->sandbox.'/git-calls.log';
        $destination = $this->sandbox.'/custom-destination';
        $this->write($bin.'/git', <<<'SH'
#!/bin/sh
set -eu
printf '%s|%s\n' "$(pwd -P)" "$*" >> "$(dirname "$0")/../git-calls.log"
if [ "$1" = clone ]; then
    mkdir -p "$3"
fi
SH);
        chmod($bin.'/git', 0700);

        $path = getenv('PATH');
        putenv('PATH='.$bin.PATH_SEPARATOR.$path);
        try {
            $this->artisan('module:install', [
                'name' => 'vendor/sample',
                'version' => 'release',
                '--type' => 'github-https',
                '--path' => $destination,
                '--no-update' => true,
            ])->assertSuccessful();
        } finally {
            putenv($path === false ? 'PATH' : 'PATH='.$path);
        }

        self::assertDirectoryExists($destination);
        self::assertSame([
            realpath($this->sandbox).'|clone https://github.com/vendor/sample.git '.$destination,
            realpath($destination).'|checkout release',
        ], file($log, FILE_IGNORE_NEW_LINES));
    }

    public function test_updating_module_merges_composer_scripts_without_duplicates(): void
    {
        $this->app->setBasePath($this->sandbox);
        $path = $this->module('Sample');
        $this->write(base_path('composer.json'), '{"scripts":{"checks":["one"],"other":["keep"]}}');
        $this->write($path.'/composer.json', '{"scripts":{"checks":["one","two"],"new":["three"]}}');

        $workingDirectory = getcwd();
        try {
            self::assertSame(0, Artisan::call('module:update', ['module' => 'Sample']));
        } finally {
            chdir($workingDirectory);
        }

        $scripts = json_decode(file_get_contents(base_path('composer.json')), true)['scripts'];
        self::assertSame(['one', 'two'], array_values($scripts['checks']));
        self::assertSame(['keep'], $scripts['other']);
        self::assertSame(['three'], $scripts['new']);
    }
}

class FixtureModuleProvider extends \Illuminate\Support\ServiceProvider
{
    public function register(): void
    {
        $this->app->instance('fixture.module.provider', true);
    }
}
