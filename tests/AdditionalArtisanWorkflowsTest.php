<?php

namespace absdev\Modules\Tests;

use absdev\Modules\Tests\Fixtures\Sample\Database\Seeders\SampleDatabaseSeeder;
use absdev\Modules\Tests\Fixtures\Sample\Providers\SampleServiceProvider;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AdditionalArtisanWorkflowsTest extends ModuleTestCase
{
    public function test_disables_all_modules_and_returns_success_on_repeat(): void
    {
        $this->migrateStatuses();
        $this->module('Alpha');
        $this->module('Beta');
        $this->repository()->enable('Alpha');
        $this->repository()->disable('Beta');

        $this->artisan('module:disable')->assertSuccessful();
        $this->artisan('module:disable')->assertSuccessful();
        $this->assertDatabaseCount('module_statuses', 2);
        self::assertSame(['Alpha', 'Beta'], array_keys($this->repository()->allDisabled()));
    }

    public function test_refresh_rebuilds_and_seeds_only_the_selected_module(): void
    {
        $this->migrateStatuses();
        $this->app->setBasePath($this->sandbox);
        $this->module('Refreshable', ['migration' => ['seeds' => [SampleDatabaseSeeder::class]]]);
        $this->artisan('module:make-migration', [
            'name' => 'make_seeded_entries_table', 'module' => 'Refreshable', '--fields' => 'title:string',
        ])->assertSuccessful();
        $this->artisan('module:migrate', ['module' => 'Refreshable'])->assertSuccessful();
        DB::table('seeded_entries')->insert(['title' => 'stale entry']);
        Schema::create('unrelated', fn (Blueprint $table) => $table->string('value'));
        DB::table('unrelated')->insert(['value' => 'keep me']);

        $this->artisan('module:migrate-refresh', ['module' => 'Refreshable', '--seed' => true])->assertSuccessful();
        $this->assertDatabaseCount('seeded_entries', 1);
        $this->assertDatabaseHas('seeded_entries', ['title' => 'legacy seed']);
        $this->assertDatabaseHas('unrelated', ['value' => 'keep me']);
    }

    public function test_bulk_migration_commands_operate_in_the_requested_order(): void
    {
        $this->migrateStatuses();
        $this->app->setBasePath($this->sandbox);
        foreach (['Alpha' => 1, 'Beta' => 2] as $module => $order) {
            $this->module($module, ['order' => $order]);
            $this->repository()->enable($module);
            $this->artisan('module:make-migration', [
                'name' => 'create_bulk_'.strtolower($module).'_table', 'module' => $module,
            ])->assertSuccessful();
        }

        $this->artisan('module:migrate', ['--direction' => 'desc'])->assertSuccessful();
        self::assertTrue(Schema::hasTable('bulk_alpha'));
        self::assertTrue(Schema::hasTable('bulk_beta'));
        $rows = DB::table('migrations')->orderBy('id')->pluck('migration');
        self::assertStringEndsWith('_create_bulk_beta_table', $rows->get($rows->count() - 2));
        self::assertStringEndsWith('_create_bulk_alpha_table', $rows->last());
        $this->artisan('module:migrate-status', ['--direction' => 'desc'])->assertSuccessful();
        $this->artisan('module:migrate-refresh')->assertSuccessful();
        self::assertTrue(Schema::hasTable('bulk_alpha'));
        self::assertTrue(Schema::hasTable('bulk_beta'));

        $this->artisan('module:migrate-rollback', ['--database' => 'sqlite'])->assertSuccessful();
        self::assertFalse(Schema::hasTable('bulk_alpha'));
        self::assertFalse(Schema::hasTable('bulk_beta'));
        $this->artisan('module:migrate-reset', ['--database' => 'sqlite'])->assertSuccessful();
        self::assertTrue(Schema::hasTable('module_statuses'));
    }

    public function test_list_filters_enabled_modules_and_orders_all_modules(): void
    {
        $this->migrateStatuses();
        $alpha = $this->module('Alpha', ['order' => 1]);
        $beta = $this->module('Beta', ['order' => 2]);
        $this->repository()->enable('Alpha');
        $this->repository()->enable('Beta');
        $headers = ['Name', 'Status', 'Order', 'Path'];
        $alphaRow = ['Alpha', 'Enabled', 1, $alpha];
        $betaRow = ['Beta', 'Enabled', 2, $beta];

        $this->artisan('module:list')->expectsTable($headers, [$alphaRow, $betaRow])->assertSuccessful();
        $this->artisan('module:list', ['--only' => 'enabled'])
            ->expectsTable($headers, [$alphaRow, $betaRow])->assertSuccessful();
        $this->artisan('module:list', ['--only' => 'ordered', '--direction' => 'desc'])
            ->expectsTable($headers, [$betaRow, $alphaRow])->assertSuccessful();
    }

    public function test_publish_config_preserves_existing_files_unless_forced(): void
    {
        $this->migrateStatuses();
        $path = $this->module('Sample');
        $this->module('Inactive');
        $this->repository()->disable('Inactive');
        config(['modules.namespace' => 'absdev\Modules\Tests\Fixtures']);
        $source = $path.'/Config/settings.php';
        $target = $this->sandbox.'/config/sample.php';
        $this->write($source, '<?php return ["initial"];');
        $this->app->instance('fixture.config.paths', [$source => $target]);
        $this->app->register(SampleServiceProvider::class);

        $this->artisan('module:publish-config')->assertSuccessful();
        self::assertSame(['initial'], require $target);
        $this->write($source, '<?php return ["updated"];');
        $this->artisan('module:publish-config', ['module' => 'Sample'])->assertSuccessful();
        self::assertSame(['initial'], require $target);
        $this->artisan('module:publish-config', ['module' => 'Sample', '--force' => true])->assertSuccessful();
        self::assertSame(['updated'], require $target);
    }

    public function test_legacy_seeder_discovery_skips_disabled_modules_and_honors_overrides(): void
    {
        $this->migrateStatuses();
        config(['modules.namespace' => 'absdev\Modules\Tests\Fixtures']);
        $this->module('Sample');
        $this->module('Inactive', ['migration' => ['seeds' => [SampleDatabaseSeeder::class]]]);
        $this->repository()->disable('Inactive');
        Schema::create('seeded_entries', fn (Blueprint $table) => $table->string('title'));
        $this->artisan('module:seed')->assertSuccessful();
        $this->assertDatabaseCount('seeded_entries', 1);
        $this->assertDatabaseHas('seeded_entries', ['title' => 'legacy seed']);

        config(['database.connections.secondary' => config('database.connections.sqlite')]);
        Schema::connection('secondary')->create('seeded_entries', fn (Blueprint $table) => $table->string('title'));
        $this->artisan('module:seed', [
            'module' => 'Sample', '--database' => 'secondary', '--class' => 'OverrideSeeder', '--force' => true,
        ])->assertSuccessful();
        $this->assertDatabaseHas('seeded_entries', ['title' => 'override seed'], 'secondary');
        $this->assertDatabaseCount('seeded_entries', 1);
        $this->artisan('module:seed', ['module' => 'Missing'])->assertFailed();
    }

    public function test_model_generator_also_creates_requested_migration(): void
    {
        $path = $this->module('Sample');
        $this->artisan('module:make-model', [
            'module' => 'Sample', 'model' => 'Invoice', '--migration' => true,
        ])->assertSuccessful();
        self::assertFileExists($path.'/Models/Invoice.php');
        $migrations = glob($path.'/Database/Migrations/*_create_invoices_table.php');
        self::assertCount(1, $migrations);
        self::assertStringContainsString("Schema::create('invoices'", file_get_contents($migrations[0]));
    }

    public function test_bulk_publish_commands_copy_files_from_discovered_modules(): void
    {
        $this->migrateStatuses();
        $this->app->setBasePath($this->sandbox);
        foreach (['Alpha', 'Beta'] as $name) {
            $module = $this->module($name);
            $this->write($module.'/Resources/assets/app.txt', $name);
            $this->write($module.'/Resources/lang/en/messages.php', '<?php return '.var_export([$name], true).';');
            $this->write($module.'/Database/Migrations/2026_01_01_000000_'.strtolower($name).'.php', '<?php // '.$name);
        }
        $this->artisan('module:publish')->assertSuccessful();
        $this->artisan('module:publish-translation')->assertSuccessful();
        $this->artisan('module:publish-migration')->assertSuccessful();

        foreach (['Alpha', 'Beta'] as $name) {
            $alias = strtolower($name);
            self::assertSame($name, file_get_contents(config('modules.paths.assets').'/'.$alias.'/app.txt'));
            self::assertSame([$name], require base_path('resources/lang/'.$alias.'/en/messages.php'));
            self::assertSame('<?php // '.$name, file_get_contents(config('modules.paths.migration').'/2026_01_01_000000_'.$alias.'.php'));
        }
    }
}

namespace absdev\Modules\Tests\Fixtures\Sample\Providers;

class SampleServiceProvider extends \Illuminate\Support\ServiceProvider
{
    public function boot(): void
    {
        $this->publishes($this->app->make('fixture.config.paths'), 'config');
    }
}

namespace absdev\Modules\Tests\Fixtures\Sample\Database\Seeders;

use Illuminate\Support\Facades\DB;

class SampleDatabaseSeeder extends \Illuminate\Database\Seeder
{
    public function run(): void
    {
        DB::table('seeded_entries')->insert(['title' => 'legacy seed']);
    }
}

class OverrideSeeder extends \Illuminate\Database\Seeder
{
    public function run(): void
    {
        DB::table('seeded_entries')->insert(['title' => 'override seed']);
    }
}
