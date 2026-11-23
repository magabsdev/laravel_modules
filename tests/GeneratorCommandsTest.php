<?php

namespace absdev\Modules\Tests;

use ParseError;
use PHPUnit\Framework\Attributes\DataProvider;

class GeneratorCommandsTest extends ModuleTestCase
{
    #[DataProvider('generators')]
    public function test_generates_php_with_expected_declaration(
        string $command,
        string $relativePath,
        string $declaration,
        array $options = [],
    ): void {
        $module = $this->module('Sample');
        $arguments = ['module' => 'Sample'] + $options;
        $argument = match ($command) {
            'make-controller' => 'controller',
            'make-model' => 'model',
            'make-trait' => 'trait',
            'make-component' => 'component',
            'route-provider', 'make-helper', 'make-support' => null,
            default => 'name',
        };
        if ($argument !== null) {
            $arguments[$argument] = 'Example';
        }

        $this->artisan('module:'.$command, $arguments)
            ->assertExitCode($command === 'make-component' ? 1 : 0);

        $file = $module.'/'.$relativePath;
        self::assertFileExists($file);
        $contents = file_get_contents($file);
        self::assertStringContainsString($declaration, $contents);
        try {
            token_get_all($contents, TOKEN_PARSE);
        } catch (ParseError $exception) {
            self::fail($relativePath.' contains invalid PHP: '.$exception->getMessage());
        }

        if ($command === 'make-component') {
            self::assertFileExists($module.'/Resources/views/components/example.blade.php');
        }
    }

    public static function generators(): array
    {
        return [
            'artisan command' => ['make-command', 'Console/Example.php', 'test:example', ['--command' => 'test:example']],
            'resource controller' => ['make-controller', 'Http/Controllers/ExampleController.php', 'function create('],
            'API controller' => ['make-controller', 'Http/Controllers/ExampleController.php', 'function store(', ['--api' => true]],
            'plain controller' => ['make-controller', 'Http/Controllers/ExampleController.php', 'class ExampleController', ['--plain' => true]],
            'event' => ['make-event', 'Events/Example.php', 'class Example'],
            'factory' => ['make-factory', 'Database/factories/Example.php', '$factory->define(Model::class'],
            'helper' => ['make-helper', 'Helpers/ExampleHelper.php', 'function sample_feature_enabled', ['--helper' => 'Example']],
            'support' => ['make-support', 'Support/ExampleModuleInfo.php', 'class ModuleInfo', ['--support' => 'Example']],
            'queued job' => ['make-job', 'Jobs/Example.php', 'implements ShouldQueue'],
            'sync job' => ['make-job', 'Jobs/Example.php', 'function handle(', ['--sync' => true]],
            'listener' => ['make-listener', 'Listeners/Example.php', 'class Example'],
            'queued untyped listener' => ['make-listener', 'Listeners/Example.php', 'implements ShouldQueue', ['--queued' => true]],
            'synchronous typed listener' => ['make-listener', 'Listeners/Example.php', 'handle(OrderPlaced $event)', ['--event' => 'OrderPlaced']],
            'queued typed listener' => ['make-listener', 'Listeners/Example.php', 'ShouldQueue', ['--event' => 'OrderPlaced', '--queued' => true]],
            'mail' => ['make-mail', 'Emails/Example.php', 'extends Mailable'],
            'middleware' => ['make-middleware', 'Http/Middleware/Example.php', 'function handle('],
            'model' => ['make-model', 'Models/Example.php', '["title","amount"]', ['--fillable' => 'title,amount']],
            'notification' => ['make-notification', 'Notifications/Example.php', 'extends Notification'],
            'policy' => ['make-policy', 'Policies/Example.php', 'class Example'],
            'provider' => ['make-provider', 'Providers/Example.php', 'extends ServiceProvider'],
            'route provider' => ['route-provider', 'Providers/RouteServiceProvider.php', 'class RouteServiceProvider'],
            'request' => ['make-request', 'Http/Requests/Example.php', 'extends FormRequest'],
            'resource' => ['make-resource', 'Transformers/Example.php', 'extends JsonResource'],
            'resource collection' => ['make-resource', 'Transformers/Example.php', 'extends ResourceCollection', ['--collection' => true]],
            'rule' => ['make-rule', 'Rules/Example.php', 'class Example'],
            'seeder' => ['make-seed', 'Database/Seeders/ExampleTableSeeder.php', 'class ExampleTableSeeder'],
            'unit test' => ['make-test', 'Tests/Unit/Example.php', 'class Example'],
            'feature test' => ['make-test', 'Tests/Feature/Example.php', 'class Example', ['--feature' => true]],
            'trait' => ['make-trait', 'Traits/ExampleTrait.php', 'trait ExampleTrait'],
            'component' => ['make-component', 'View/ExampleComponent.php', 'class ExampleComponent'],
        ];
    }

    public function test_scaffolds_active_and_disabled_modules_and_preserves_existing_manifest(): void
    {
        $this->migrateStatuses();
        $this->artisan('module:make', ['name' => ['Inventory']])->assertSuccessful();
        $this->artisan('module:make', ['name' => ['Reports'], '--plain' => true, '--disabled' => true])->assertSuccessful();

        $inventory = $this->repository()->findOrFail('Inventory');
        self::assertTrue($inventory->isEnabled());
        self::assertFileExists($inventory->getExtraPath('Routes/web.php'));
        self::assertFileExists($inventory->getExtraPath('composer.json'));
        self::assertTrue($this->repository()->isDisabled('Reports'));
        self::assertFileDoesNotExist($this->repository()->findOrFail('Reports')->getExtraPath('Routes/web.php'));

        $manifest = $inventory->getExtraPath('module.json');
        $original = file_get_contents($manifest);
        $this->artisan('module:make', ['name' => ['Inventory']])->assertFailed();
        self::assertSame($original, file_get_contents($manifest));
    }

    public function test_route_provider_refuses_to_overwrite_without_force(): void
    {
        $module = $this->module('Sample');
        $file = $module.'/Providers/RouteServiceProvider.php';
        $this->write($file, '<?php // Existing route provider');
        $this->artisan('module:route-provider', ['module' => 'Sample'])->assertFailed();
        self::assertSame('<?php // Existing route provider', file_get_contents($file));

        $this->artisan('module:route-provider', ['module' => 'Sample', '--force' => true])->assertSuccessful();
        self::assertStringContainsString('class RouteServiceProvider', file_get_contents($file));
    }
}
