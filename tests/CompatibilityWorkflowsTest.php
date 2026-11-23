<?php

namespace absdev\Modules\Tests;

use absdev\Modules\Facades\Module as ModuleFacade;
use absdev\Modules\LaravelModulesServiceProvider;
use absdev\Modules\Support\DatabaseModuleRegistry;
use absdev\Modules\Support\Stub;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;

class CompatibilityWorkflowsTest extends ModuleTestCase
{
    public function test_migrations_upgrade_existing_status_rows_and_allow_full_rollback(): void
    {
        Schema::create('module_statuses', function (Blueprint $table): void {
            $table->id();
            $table->string('module')->unique();
            $table->boolean('enabled');
            $table->timestamps();
        });
        DB::table('module_statuses')->insert(['module' => 'Legacy', 'enabled' => false]);

        $this->migrateStatuses();
        self::assertTrue(Schema::hasColumns('module_statuses', [
            'description', 'version', 'sort_order', 'icon', 'category', 'vendor_type', 'author', 'notes',
        ]));
        $this->assertDatabaseHas('module_statuses', ['module' => 'Legacy', 'enabled' => false, 'sort_order' => 0]);

        $this->artisan('migrate:rollback', ['--step' => 1, '--force' => true])->assertSuccessful();
        self::assertFalse(Schema::hasColumn('module_statuses', 'icon'));
        self::assertTrue(Schema::hasColumn('module_statuses', 'version'));
        $this->assertDatabaseHas('module_statuses', ['module' => 'Legacy', 'enabled' => false]);

        $this->artisan('migrate:rollback', ['--force' => true])->assertSuccessful();
        self::assertFalse(Schema::hasTable('module_statuses'));
        $this->migrateStatuses();
        self::assertTrue(Schema::hasColumns('module_statuses', ['version', 'icon']));
        $this->assertDatabaseCount('module_statuses', 0);
    }

    public function test_legacy_metadata_migrations_handle_missing_tables_and_restore_missing_version(): void
    {
        $directory = __DIR__.'/../src/database/migrations';
        $metadata = require $directory.'/2026_07_01_000100_add_database_metadata_to_module_statuses_table.php';
        $version = require $directory.'/2026_07_01_000200_add_database_version_to_module_statuses_table.php';
        $metadata->up();
        $version->up();
        $version->down();
        $metadata->down();
        self::assertFalse(Schema::hasTable('module_statuses'));

        $this->migrateStatuses();
        $version->down();
        self::assertFalse(Schema::hasColumn('module_statuses', 'version'));
        $version->up();
        self::assertTrue(Schema::hasColumn('module_statuses', 'version'));
        $metadata->down();
        self::assertFalse(Schema::hasColumn('module_statuses', 'description'));
        self::assertFalse(Schema::hasColumn('module_statuses', 'sort_order'));
    }

    #[DataProvider('gitHeads')]
    public function test_registry_reads_commit_metadata_from_the_application(string $head, ?string $reference, ?string $expected): void
    {
        $this->migrateStatuses();
        $this->app->setBasePath($this->sandbox);
        $this->module('Sample');
        $this->write(base_path('.git/HEAD'), $head.PHP_EOL);
        if ($reference !== null) {
            $this->write(base_path('.git/refs/heads/main'), $reference.PHP_EOL);
        }

        self::assertSame($expected, $this->app->make(DatabaseModuleRegistry::class)->find('Sample')['git_commit']);
    }

    public static function gitHeads(): array
    {
        return [
            'branch' => ['ref: refs/heads/main', '1234567890abcdef', '1234567890ab'],
            'detached head' => ['abcdef0123456789', null, 'abcdef012345'],
            'empty head' => ['', null, null],
        ];
    }

    public function test_custom_stub_configuration_drives_generation_and_supports_repository_overrides(): void
    {
        $module = $this->module('Sample');
        $repository = $this->repository();
        $stubs = $this->sandbox.'/stubs';
        $this->write($stubs.'/event.stub', '<?php namespace $NAMESPACE$; class $CLASS$ { public const SOURCE = "custom"; }');
        self::assertSame($module, ModuleFacade::findOrFail('Sample')->getPath());
        self::assertNull($repository->getStubPath());
        config(['modules.stubs.enabled' => true, 'modules.stubs.path' => $stubs]);
        self::assertSame($stubs, $repository->getStubPath());

        $original = Stub::getBasePath();
        try {
            $this->app->getProvider(LaravelModulesServiceProvider::class)->setupStubPath();
            $this->artisan('module:make-event', ['module' => 'Sample', 'name' => 'CustomEvent'])->assertSuccessful();
            $contents = file_get_contents($module.'/Events/CustomEvent.php');
            self::assertStringContainsString('class CustomEvent', $contents);
            self::assertStringContainsString('SOURCE = "custom"', $contents);
            self::assertNotEmpty(token_get_all($contents, TOKEN_PARSE));
        } finally {
            Stub::setBasePath($original);
        }

        $repository->setStubPath($this->sandbox.'/override');
        self::assertSame($this->sandbox.'/override', $repository->getStubPath());
    }

    public function test_seeder_falls_back_to_the_namespace_of_a_configured_scan_directory(): void
    {
        $this->migrateStatuses();
        $root = $this->sandbox.'/VendorFixtures';
        config([
            'modules.scan.enabled' => true,
            'modules.scan.paths' => [$this->sandbox.'/AbsentVendor', $root],
        ]);
        $this->module('Catalog', [], $root);
        class_alias(CatalogFixtureSeeder::class, 'VendorFixtures\Catalog\Database\Seeders\CatalogDatabaseSeeder');

        $this->artisan('module:seed', ['module' => 'Catalog'])->assertSuccessful();
        $this->assertDatabaseHas('module_statuses', ['module' => 'VendorSeedMarker', 'enabled' => true]);
    }
}

class CatalogFixtureSeeder extends Seeder
{
    public function run(): void
    {
        DB::table('module_statuses')->insert(['module' => 'VendorSeedMarker', 'enabled' => true]);
    }
}
