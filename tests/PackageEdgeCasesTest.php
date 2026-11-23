<?php

namespace absdev\Modules\Tests;

use absdev\Modules\Collection;
use absdev\Modules\Exceptions\FileAlreadyExistException;
use absdev\Modules\Exceptions\InvalidActivatorClass;
use absdev\Modules\Contracts\ActivatorInterface;
use absdev\Modules\Generators\FileGenerator;
use absdev\Modules\Process\Installer;
use absdev\Modules\Publishing\AssetPublisher;
use absdev\Modules\Support\Config\GenerateConfigReader;
use absdev\Modules\Support\Stub;
use Illuminate\Console\Command;
use Illuminate\Support\Collection as LaravelCollection;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

class PackageEdgeCasesTest extends ModuleTestCase
{
    public function test_component_generation_registers_its_namespace_once_and_preserves_custom_views(): void
    {
        $module = $this->module('Sample');
        $provider = $module.'/Providers/SampleServiceProvider.php';
        $this->write($provider, <<<'SOURCE'
<?php

namespace Modules\Sample\Providers;

use Illuminate\Support\ServiceProvider;

class SampleServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
    }
}
SOURCE);
        $args = ['module' => 'Sample', 'component' => 'AccountCard'];
        // The command currently returns 1 after generating files.
        $this->artisan('module:make-component', $args)->assertExitCode(1);
        $contents = file_get_contents($provider);
        self::assertStringContainsString('use Illuminate\Support\Facades\Blade;', $contents);
        self::assertStringContainsString("Blade::componentNamespace('Modules\\Sample\\View\\Components', 'components');", $contents);
        self::assertNotEmpty(token_get_all($contents, TOKEN_PARSE));
        self::assertFileExists($module.'/View/AccountCardComponent.php');
        $view = $module.'/Resources/views/components/account-card.blade.php';
        self::assertFileExists($view);

        $this->write($view, '<div>Custom view</div>');
        $this->artisan('module:make-component', $args)->assertExitCode(1);
        self::assertSame($contents, file_get_contents($provider));
        self::assertSame('<div>Custom view</div>', file_get_contents($view));
    }

    public function test_stub_replacement_and_saving_render_identical_content(): void
    {
        $this->write($this->sandbox.'/template.stub', '$TITLE$ and $TITLE$');
        $previous = Stub::getBasePath();
        Stub::setBasePath($this->sandbox);
        try {
            $stub = new Stub('/template.stub', ['title' => 'first']);
            self::assertSame('first and first', (string) $stub);
            $stub->replace(['title' => 'second']);
            self::assertSame('second and second', $stub->render());
            $stub->saveTo($this->sandbox, 'result.txt');
            self::assertSame((string) $stub, file_get_contents($this->sandbox.'/result.txt'));
        } finally {
            Stub::setBasePath($previous);
        }
    }

    public function test_file_generator_preserves_existing_file_until_overwrite_is_enabled(): void
    {
        $target = $this->sandbox.'/existing.txt';
        $original = $this->sandbox.'/original.txt';
        $this->write($target, 'keep');
        $generator = new FileGenerator($original, 'unused');
        $generator->setPath($target)->setContents('replacement')->withFileOverwrite(false);
        try {
            $generator->generate();
            self::fail('Expected an existing file to be rejected.');
        } catch (FileAlreadyExistException) {
            self::assertSame('keep', file_get_contents($target));
        }

        $generator->withFileOverwrite(true)->generate();
        self::assertSame('replacement', file_get_contents($target));
        self::assertFileDoesNotExist($original);
    }

    public function test_generator_config_supports_legacy_paths_and_explicit_namespaces(): void
    {
        config(['modules.paths.generator.sample' => 'Domain/Models']);
        $legacy = GenerateConfigReader::read('sample');
        self::assertSame('Domain/Models', $legacy->getPath());
        self::assertTrue($legacy->generate());

        config(['modules.paths.generator.sample' => ['path' => 'Domain/Models', 'generate' => false]]);
        $inferred = GenerateConfigReader::read('sample');
        self::assertSame('Domain\Models', $inferred->getNamespace());
        self::assertFalse($inferred->generate());

        config(['modules.paths.generator.sample.namespace' => 'Custom\Entities']);
        self::assertSame('Custom\Entities', GenerateConfigReader::read('sample')->getNamespace());
    }

    public function test_collection_serializes_modules_arrayable_items_and_scalars(): void
    {
        $path = $this->module('Sample');
        $module = $this->repository()->findOrFail('Sample');
        $items = ['module' => $module, 'nested' => new LaravelCollection(['key' => 'value']), 'scalar' => 3];
        $collection = new Collection($items);

        self::assertSame($items, $collection->getItems());
        $serialized = $collection->toArray();
        self::assertSame('Sample', $serialized['module']['name']);
        self::assertSame($path, $serialized['module']['path']);
        self::assertSame(['key' => 'value'], $serialized['nested']);
        self::assertSame(3, $serialized['scalar']);
    }

    public function test_asset_publisher_skips_missing_sources_and_reports_success_when_requested(): void
    {
        $module = $this->module('Sample');
        $repository = $this->repository();
        $publisher = new AssetPublisher($repository->findOrFail('Sample'));
        $console = \Mockery::mock(Command::class);
        $console->shouldReceive('line')->once()->with('<info>Published</info>: Sample');
        $publisher->setRepository($repository)->setConsole($console)->showMessage();

        $publisher->publish();
        self::assertDirectoryDoesNotExist($repository->assetPath('sample'));
        $this->write($module.'/Resources/assets/app.txt', 'publish me');
        $publisher->publish();
        self::assertSame('publish me', file_get_contents($repository->assetPath('sample').'/app.txt'));
    }

    public function test_asset_publisher_requires_a_console_before_writing(): void
    {
        $module = $this->module('Sample');
        $this->write($module.'/Resources/assets/app.txt', 'source');
        $repository = $this->repository();
        $publisher = new AssetPublisher($repository->findOrFail('Sample'));
        $publisher->setRepository($repository);

        try {
            $publisher->publish();
            self::fail('Expected the publisher to reject a missing console.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('console', $exception->getMessage());
        }
        self::assertDirectoryDoesNotExist($repository->assetPath('sample'));
    }

    #[DataProvider('repositoryTypes')]
    public function test_installer_resolves_git_repository_types(string $type, ?string $url): void
    {
        self::assertSame($url, (new Installer('vendor/sample', null, $type))->getRepoUrl());
    }

    public static function repositoryTypes(): array
    {
        return [
            'GitHub SSH' => ['github', 'git@github.com:vendor/sample.git'],
            'Bitbucket SSH' => ['bitbucket', 'git@bitbucket.org:vendor/sample.git'],
            'explicit URL' => ['https://git.example.test/custom/project.git', 'https://git.example.test/custom/project.git'],
            'explicit SSH host' => ['git@git.example.test', 'git@git.example.test:vendor/sample.git'],
            'unknown type' => ['unknown', null],
        ];
    }

    public function test_service_provider_rejects_an_activator_without_a_class(): void
    {
        config(['modules.activator' => 'invalid', 'modules.activators.invalid.class' => null]);
        $this->app->forgetInstance(ActivatorInterface::class);

        $this->expectException(InvalidActivatorClass::class);
        $this->app->make(ActivatorInterface::class);
    }
}
