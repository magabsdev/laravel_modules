<?php

namespace absdev\Modules\Tests;

use absdev\Modules\database\Seeders\ModuleStatusSeeder;
use absdev\Modules\Exceptions\ModuleNotFoundException;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;

class ArtisanWorkflowsTest extends ModuleTestCase
{
    public function test_setup_creates_directories_and_reports_when_they_exist(): void
    {
        $this->artisan('module:setup')->assertSuccessful();
        self::assertDirectoryExists(config('modules.paths.modules'));
        self::assertDirectoryExists(config('modules.paths.assets'));
        $this->artisan('module:setup')->assertFailed();
    }

    public function test_cli_status_changes_selection_and_delete(): void
    {
        $this->migrateStatuses();
        $path = $this->module('Sample');
        $this->artisan('module:use', ['module' => 'Missing'])->assertFailed();
        $this->artisan('module:use', ['module' => 'sample'])->assertSuccessful();
        self::assertSame('Sample', $this->repository()->getUsedNow());
        $this->artisan('module:make-event', ['name' => 'Selected'])->assertSuccessful();
        self::assertFileExists($path.'/Events/Selected.php');
        $this->artisan('module:unuse')->assertSuccessful();

        $this->artisan('module:disable', ['module' => 'Sample'])->assertSuccessful();
        $this->assertDatabaseHas('module_statuses', ['module' => 'Sample', 'enabled' => false]);
        $this->artisan('module:list', ['--only' => 'disabled'])
            ->expectsTable(['Name', 'Status', 'Order', 'Path'], [['Sample', 'Disabled', 0, $path]])
            ->assertSuccessful();
        $this->artisan('module:enable', ['module' => 'Sample'])->assertSuccessful();
        $this->artisan('module:enable', ['module' => 'Sample'])
            ->expectsOutput('Module [Sample] has already enabled.')->assertSuccessful();
        $this->assertDatabaseHas('module_statuses', ['module' => 'Sample', 'enabled' => true]);
        $this->artisan('module:delete', ['module' => 'Sample'])->assertSuccessful();
        self::assertDirectoryDoesNotExist($path);
        $this->assertDatabaseMissing('module_statuses', ['module' => 'Sample']);

        $this->expectException(ModuleNotFoundException::class);
        $this->repository()->getUsedNow();
    }

    public function test_enable_all_and_repeated_named_status_changes_are_idempotent(): void
    {
        $this->migrateStatuses();
        $this->module('First');
        $this->module('Second');
        $this->repository()->enable('First');
        $this->repository()->disable('Second');

        $this->artisan('module:enable')->assertSuccessful();
        self::assertSame(['First', 'Second'], array_keys($this->repository()->allEnabled()));
        $this->artisan('module:enable')->assertSuccessful();
        $this->artisan('module:disable', ['module' => 'Second'])->assertSuccessful();
        $this->artisan('module:disable', ['module' => 'Second'])->assertSuccessful();
        self::assertSame(['Second'], array_keys($this->repository()->allDisabled()));
        $this->assertDatabaseCount('module_statuses', 2);
    }

    public function test_publishes_assets_and_migrations_to_configured_destinations(): void
    {
        $module = $this->module('Sample', ['migration' => ['path' => 'CustomMigrations']]);
        $this->write($module.'/Resources/assets/css/main.css', 'body { margin: 0; }');
        $migration = '2026_01_01_000000_example.php';
        $this->write($module.'/CustomMigrations/'.$migration, '<?php // Fixture');

        $this->app->setBasePath($this->sandbox);
        $this->write($module.'/Resources/lang/en/messages.php', '<?php return [];');
        $this->artisan('module:publish-translation', ['module' => 'Sample'])->assertSuccessful();
        self::assertSame('<?php return [];', file_get_contents(base_path('resources/lang/sample/en/messages.php')));

        $this->artisan('module:publish', ['module' => 'Sample'])->assertSuccessful();
        self::assertSame('body { margin: 0; }', file_get_contents(config('modules.paths.assets').'/sample/css/main.css'));
        $this->artisan('module:publish-migration', ['module' => 'Sample'])->assertSuccessful();
        self::assertSame('<?php // Fixture', file_get_contents(config('modules.paths.migration').'/'.$migration));
    }

    #[DataProvider('migrationStubs')]
    public function test_generates_migrations_with_expected_schema_operations(string $name, string $schema): void
    {
        $module = $this->module('Sample');
        $this->artisan('module:make-migration', [
            'name' => $name, 'module' => 'Sample', '--fields' => 'title:string:nullable',
        ])->assertSuccessful();
        $files = glob($module.'/Database/Migrations/*_'.$name.'.php');
        self::assertCount(1, $files);
        $contents = file_get_contents($files[0]);
        self::assertStringContainsString($schema, $contents);
        self::assertNotEmpty(token_get_all($contents, TOKEN_PARSE));
    }

    public static function migrationStubs(): array
    {
        return [
            'create' => ['create_entries_table', "Schema::create('entries'"],
            'add column' => ['add_title_to_entries_table', "->string('title')->nullable()"],
            'remove column' => ['remove_title_from_entries_table', "->dropColumn('title')"],
            'drop table' => ['drop_entries_table', "Schema::dropIfExists('entries')"],
            'plain' => ['backfill_entries', 'class BackfillEntries'],
        ];
    }

    public function test_runs_generated_migration_and_explicit_module_seeder(): void
    {
        $this->migrateStatuses();
        $this->app->setBasePath($this->sandbox);
        $this->module('Sample', ['migration' => ['seeds' => ['MissingSeeder', EntriesSeeder::class]]]);
        $this->artisan('module:make-migration', [
            'name' => 'create_seeded_entries_table', 'module' => 'Sample', '--fields' => 'title:string',
        ])->assertSuccessful();

        $this->artisan('module:migrate', ['module' => 'Sample', '--seed' => true])->assertSuccessful();
        self::assertTrue(Schema::hasColumns('seeded_entries', ['title']));
        $this->assertDatabaseHas('seeded_entries', ['title' => 'seeded entry']);
        $this->artisan('module:migrate-status', ['module' => 'Sample'])->assertSuccessful();

        // Also verify the legacy string form of the migration table setting.
        $settings = config('database.migrations');
        config(['database.migrations' => $settings['table']]);
        $this->artisan('module:migrate-rollback', ['module' => 'Sample'])->assertSuccessful();
        self::assertFalse(Schema::hasTable('seeded_entries'));
        $this->artisan('module:migrate-rollback', ['module' => 'Sample'])
            ->expectsOutput('Nothing to rollback.')->assertSuccessful();
        config(['database.migrations' => $settings]);
        $this->artisan('module:migrate', ['module' => 'Sample'])->assertSuccessful();
        self::assertTrue(Schema::hasTable('seeded_entries'));

        config(['database.migrations' => $settings['table']]);
        $this->artisan('module:migrate-reset', ['module' => 'Sample'])->assertSuccessful();
        self::assertFalse(Schema::hasTable('seeded_entries'));
        $this->artisan('module:migrate-refresh', ['module' => 'Missing'])->assertFailed();
    }

    public function test_sync_statuses_is_idempotent_and_preserves_existing_rows(): void
    {
        $this->artisan('module:sync-statuses')
            ->expectsOutput('The module_statuses table does not exist. Run php artisan migrate first.')
            ->assertFailed();

        $this->migrateStatuses();
        $this->artisan('module:sync-statuses')
            ->expectsOutput('No module manifests were found in the configured scan paths.')
            ->assertSuccessful();

        $this->app['files']->ensureDirectoryExists($this->sandbox.'/Modules/NotAModule');
        $this->module('Sample', ['version' => '1.0.0', 'description' => 'First release', 'order' => 3]);
        $this->artisan('module:sync-statuses')
            ->expectsOutput('Module sync complete. 1 added, 0 updated, 0 unchanged.')
            ->assertSuccessful();

        $this->repository()->disable('Sample');
        $this->module('Sample', ['version' => '2.0.0', 'description' => 'Second release', 'order' => 5]);
        $this->artisan('module:sync-statuses')
            ->expectsOutput('Module sync complete. 0 added, 0 updated, 1 unchanged.')
            ->assertSuccessful();
        $this->assertDatabaseHas('module_statuses', ['module' => 'Sample', 'enabled' => false, 'version' => '1.0.0']);

        $this->artisan('module:sync-statuses', ['--update-metadata' => true])
            ->expectsOutput('Module sync complete. 0 added, 1 updated, 0 unchanged.')
            ->assertSuccessful();
        $this->assertDatabaseHas('module_statuses', [
            'module' => 'Sample',
            'enabled' => false,
            'description' => 'Second release',
            'version' => '2.0.0',
            'sort_order' => 5,
        ]);

        $this->artisan('module:sync-statuses', ['--update-metadata' => true])
            ->expectsOutput('Module sync complete. 0 added, 0 updated, 1 unchanged.')
            ->assertSuccessful();
        $this->assertDatabaseCount('module_statuses', 1);
    }

    public function test_status_seeder_imports_file_values_without_replacing_database_overrides(): void
    {
        $this->migrateStatuses();
        $this->module('Sample');
        $this->repository()->enable('Sample');
        $file = config('modules.activators.file.statuses-file');
        $seeder = new ModuleStatusSeeder;
        $seeder->run();
        $this->write($file, '{invalid');
        $seeder->run();
        $this->assertDatabaseCount('module_statuses', 1);

        $this->write($file, '{"Sample":false," DisabledModule ":false,"NewModule":true," ":true,"0":true}');
        $seeder->run();
        $seeder->run();
        $this->assertDatabaseHas('module_statuses', ['module' => 'Sample', 'enabled' => true]);
        $this->assertDatabaseHas('module_statuses', ['module' => 'DisabledModule', 'enabled' => false]);
        $this->assertDatabaseHas('module_statuses', ['module' => 'NewModule', 'enabled' => true]);
        $this->assertDatabaseCount('module_statuses', 3);
    }
}

class EntriesSeeder extends Seeder
{
    public function run(): void
    {
        DB::table('seeded_entries')->insert(['title' => 'seeded entry']);
    }
}
