<?php

namespace absdev\Modules\Tests;

use absdev\Modules\Activators\DatabaseActivator;
use absdev\Modules\Activators\FileActivator;
use absdev\Modules\Generators\FileGenerator;
use absdev\Modules\Json;
use absdev\Modules\Migrations\Migrator;
use absdev\Modules\Support\Migrations\NameParser;
use absdev\Modules\Support\Migrations\SchemaParser;
use absdev\Modules\Support\Stub;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class CoverageBoundaryTest extends ModuleTestCase
{
    public function test_activation_checks_fall_back_when_the_database_is_unavailable(): void
    {
        $this->module('Sample');
        $module = $this->repository()->findOrFail('Sample');
        Schema::shouldReceive('hasTable')->with('module_statuses')->andThrow(new RuntimeException('Database offline'));
        $activator = new DatabaseActivator;
        self::assertTrue($activator->hasStatus($module, true));
        $activator->disable($module);
        self::assertTrue($activator->hasStatus($module, true));
    }

    public function test_file_activator_can_set_status_and_ignores_deleting_an_unknown_module(): void
    {
        $this->module('Sample');
        $module = $this->repository()->findOrFail('Sample');
        $activator = new FileActivator($this->app);
        $activator->delete($module);
        self::assertFileDoesNotExist($activator->getStatusesFilePath());
        $activator->setActive($module, true);
        self::assertTrue((new FileActivator($this->app))->hasStatus($module, true));
    }

    public function test_redirected_json_save_preserves_the_source_manifest(): void
    {
        $source = $this->sandbox.'/source.json';
        $target = $this->sandbox.'/target.json';
        $this->write($source, '{"name":"Sample"}');
        $files = new Filesystem;
        $manifest = Json::make($source)->setFilesystem($files)->setPath($target);
        self::assertSame($files, $manifest->getFilesystem());
        $manifest->set('enabled', false)->save();
        self::assertSame('{"name":"Sample"}', file_get_contents($source));
        self::assertFalse(Json::make($target)->get('enabled'));
    }

    public function test_file_generator_writes_through_the_custom_filesystem(): void
    {
        $path = $this->sandbox.'/generated.txt';
        $files = new Filesystem;
        $generator = (new FileGenerator($path, 'content'))->setFilesystem($files);
        self::assertSame($files, $generator->getFilesystem());
        self::assertSame(7, $generator->generate());
        self::assertSame('content', $files->get($path));
    }

    public function test_stub_can_be_redirected_without_losing_replacements(): void
    {
        $this->write($this->sandbox.'/stubs/first.stub', 'first $ITEM$');
        $this->write($this->sandbox.'/stubs/second.stub', 'second $ITEM$');
        $original = Stub::getBasePath();
        Stub::setBasePath($this->sandbox.'/stubs');
        try {
            $stub = new Stub('/first.stub', ['item' => 'sample']);
            self::assertSame('first sample', $stub->render());
            self::assertSame('second sample', $stub->setPath('/second.stub')->render());
            self::assertSame(['item' => 'sample'], $stub->getReplaces());
        } finally {
            Stub::setBasePath($original);
        }
    }

    public function test_name_parser_preserves_input_and_exposes_its_action_and_segments(): void
    {
        $name = 'remove_status_from_orders_table';
        $parser = new NameParser($name);
        self::assertSame($name, $parser->getOriginalName());
        self::assertSame(['remove', 'status', 'from', 'orders', 'table'], $parser->getData());
        self::assertTrue($parser->is('remove'));
        self::assertFalse($parser->is('drop'));
    }

    public function test_migrator_applies_and_records_a_module_migration_then_rolls_it_back(): void
    {
        $this->migrateStatuses();
        $this->module('Manual');
        $module = $this->repository()->findOrFail('Manual');
        $migrator = new Migrator($module, $this->app);
        $previousBatch = $migrator->getLastBatchNumber();
        $this->artisan('module:make-migration', [
            'name' => 'create_manual_ledger_table', 'module' => 'Manual',
        ])->assertSuccessful();

        $migrations = $migrator->getMigrations();
        self::assertCount(1, $migrations);
        [$name] = $migrations;
        self::assertFalse($migrator->getRan()->contains($name));

        $migrator->requireFiles($migrations);
        $migrator->up($name);
        $migrator->log($name);
        self::assertTrue(Schema::hasTable('manual_ledger'));
        self::assertTrue($migrator->getRan()->contains($name));
        $this->assertDatabaseHas('migrations', ['migration' => $name, 'batch' => $previousBatch + 1]);

        self::assertSame([$name], $migrator->rollback());
        self::assertFalse(Schema::hasTable('manual_ledger'));
        self::assertFalse($migrator->getRan()->contains($name));
    }

    public function test_migrate_subpath_runs_only_the_selected_migrations(): void
    {
        $this->migrateStatuses();
        $this->app->setBasePath($this->sandbox);
        $module = $this->module('Sample');
        foreach (['create_main_ledger_table', 'create_selected_ledger_table'] as $name) {
            $this->artisan('module:make-migration', ['name' => $name, 'module' => 'Sample'])->assertSuccessful();
        }
        [$selected] = glob($module.'/Database/Migrations/*_create_selected_ledger_table.php');
        $subdirectory = $module.'/Database/Migrations/Selected';
        $this->app['files']->ensureDirectoryExists($subdirectory);
        $this->app['files']->move($selected, $subdirectory.'/'.basename($selected));

        $this->artisan('module:migrate', ['module' => 'Sample', '--subpath' => 'Selected'])->assertSuccessful();
        self::assertTrue(Schema::hasTable('selected_ledger'));
        self::assertFalse(Schema::hasTable('main_ledger'));
    }

    public function test_disabling_a_module_flushes_cached_discovery_and_preserves_metadata(): void
    {
        $this->migrateStatuses();
        config(['modules.cache.enabled' => true]);
        $this->module('Sample', ['description' => 'Test module', 'priority' => '10']);
        $repository = $this->repository();
        $module = $repository->findOrFail('Sample');
        $module->setActive(true);
        self::assertSame('Test module', $module->getDescription());
        self::assertSame('10', $module->getPriority());
        self::assertSame(['Sample'], array_keys($repository->collections()->getItems()));

        $this->module('NewModule');
        self::assertNull($repository->find('NewModule'));
        $module->disable();
        self::assertTrue($repository->isDisabled('Sample'));
        self::assertTrue($repository->has('NewModule'));
    }

    public function test_force_scaffolding_replaces_the_existing_module(): void
    {
        $this->migrateStatuses();
        $oldModule = $this->module('Sample', ['description' => 'old']);
        $this->write($oldModule.'/obsolete.txt', 'remove on replacement');

        $this->artisan('module:make', ['name' => ['Sample'], '--plain' => true, '--force' => true])->assertSuccessful();
        self::assertFileDoesNotExist($oldModule.'/obsolete.txt');
        self::assertNotSame('old', $this->repository()->findOrFail('Sample')->get('description'));
        self::assertTrue($this->repository()->isEnabled('Sample'));
    }

    public function test_seed_command_reports_invalid_manifest_class_values_as_a_failure(): void
    {
        $this->migrateStatuses();
        $this->module('Sample', ['migration' => ['seeds' => [['invalid']]]]);
        $this->artisan('module:seed', ['module' => 'Sample'])->assertFailed();
        self::assertStringContainsString('class_exists()', file_get_contents($this->sandbox.'/laravel.log'));
    }

    public function test_schema_parser_preserves_explicit_foreign_key_modifiers(): void
    {
        $parser = new SchemaParser("belongsTo:Account:id:accounts:onDelete('cascade')");
        self::assertStringContainsString("->on('accounts')->onDelete('cascade');", $parser->up());
    }

    public function test_model_generator_uses_plural_snake_case_and_keeps_an_existing_model(): void
    {
        $module = $this->module('Sample');
        $args = ['module' => 'Sample', 'model' => 'PurchaseOrder', '--migration' => true];
        $this->artisan('module:make-model', $args)->assertSuccessful();
        $model = $module.'/Models/PurchaseOrder.php';
        $this->write($model, '<?php // customized');
        $this->artisan('module:make-model', $args)->assertFailed();
        self::assertSame('<?php // customized', file_get_contents($model));
        self::assertCount(1, glob($module.'/Database/Migrations/*_create_purchase_orders_table.php'));
    }
}
