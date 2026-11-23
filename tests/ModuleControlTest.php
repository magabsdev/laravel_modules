<?php

namespace absdev\Modules\Tests;

use absdev\Modules\Support\DatabaseModuleRegistry;
use PHPUnit\Framework\Attributes\DataProvider;

class ModuleControlTest extends ModuleTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->write($this->sandbox.'/components/app.blade.php', '<main>{{ $slot }}</main>');
        $this->app['blade.compiler']->anonymousComponentPath($this->sandbox.'/components', 'layouts');
        $this->migrateStatuses();
        $platform = $this->module('Platform', ['description' => 'On-disk platform', 'version' => '2.4.0', 'order' => 20]);
        $this->module('Reports', ['requires' => ['Platform', 'Missing'], 'version' => '1.0.0', 'order' => 10]);
        $external = $this->module('External');
        $this->write($external.'/composer.json', json_encode([
            'name' => 'vendor/external',
            'authors' => [['name' => 'Jane']],
            'autoload' => ['psr-4' => ['External\\' => 'src/']],
        ], JSON_THROW_ON_ERROR));
        $this->write($platform.'/README.md', '# Platform documentation');
        $this->write($platform.'/Routes/web.php', '<?php // Fixture route');
        $this->registry()->syncMissingStatuses();
        $this->registry()->update('Platform', ['version' => '2.0.0', 'description' => 'Saved platform description', 'sort_order' => 20]);
        $this->registry()->disable('External');
    }

    private function registry(): DatabaseModuleRegistry
    {
        return $this->app->make(DatabaseModuleRegistry::class);
    }

    private function bypassAuthentication(): void
    {
        $this->withoutMiddleware(\Illuminate\Auth\Middleware\Authenticate::class);
    }

    public function test_admin_routes_require_authentication_by_default(): void
    {
        $this->getJson(route('modules.control.index'))->assertUnauthorized();
    }

    public function test_registry_reports_disk_metadata_database_overrides_and_dependencies(): void
    {
        $this->registry()->syncMissingStatuses();
        $this->assertDatabaseCount('module_statuses', 3);
        $platform = $this->registry()->find('platform');
        self::assertSame('Saved platform description', $platform['description']);
        self::assertSame('On-disk platform', $platform['disk_description']);
        self::assertSame('2.4.0', $platform['disk_version']);
        self::assertTrue($platform['has_update']);
        self::assertFalse($platform['can_disable']);
        self::assertSame(['Reports'], $platform['enabled_dependents']);
        self::assertSame('# Platform documentation', $platform['readme']);
        self::assertContains('Routes/web.php', $platform['routes']);
        self::assertSame(['Missing'], $this->registry()->find('Reports')['missing_dependencies']);
        self::assertSame('Jane', $this->registry()->find('External')['author']);
        self::assertSame('External\\', $this->registry()->find('External')['namespace']);
    }

    #[DataProvider('filters')]
    public function test_index_filters_and_sorts_visible_modules(string $filter, array $expected): void
    {
        $this->bypassAuthentication();
        $response = $this->get(route('modules.control.index', ['filter' => $filter, 'sort' => 'name']));
        $response->assertOk()->assertViewIs('modules-control::index');
        self::assertSame($expected, collect($response->viewData('modules')->items())->pluck('name')->all());
        self::assertSame(count($expected), $response->viewData('filteredCount'));
        self::assertSame(3, $response->viewData('stats')['installed']);
    }

    public static function filters(): array
    {
        return [
            'enabled' => ['enabled', ['Platform', 'Reports']],
            'disabled' => ['disabled', ['External']],
            'core' => ['core', ['Platform']],
            'optional' => ['optional', ['External', 'Reports']],
            'first party' => ['absdev', ['Platform', 'Reports']],
            'third party' => ['third-party', ['External']],
            'updates' => ['updates', ['Platform']],
            'dependencies' => ['missing-dependencies', ['Reports']],
            'invalid falls back to all' => ['unknown', ['External', 'Platform', 'Reports']],
        ];
    }

    #[DataProvider('sorts')]
    public function test_index_sorts_by_selected_field(string $sort, array $expected): void
    {
        $this->bypassAuthentication();
        $response = $this->get(route('modules.control.index', ['sort' => $sort]));
        $response->assertOk();
        self::assertSame($expected, collect($response->viewData('modules')->items())->pluck('name')->all());
    }

    public static function sorts(): array
    {
        return [
            'activation' => ['status', ['Reports', 'Platform', 'External']],
            'version' => ['version', ['External', 'Reports', 'Platform']],
        ];
    }

    public function test_invalid_sort_falls_back_to_the_default_order(): void
    {
        $this->bypassAuthentication();
        $default = $this->get(route('modules.control.index'))->assertOk();
        $fallback = $this->get(route('modules.control.index', ['sort' => 'unknown']))->assertOk();
        self::assertSame('order', $fallback->viewData('sort'));
        self::assertSame(
            collect($default->viewData('modules')->items())->pluck('name')->all(),
            collect($fallback->viewData('modules')->items())->pluck('name')->all(),
        );
    }

    public function test_recently_updated_module_is_sorted_first(): void
    {
        $this->bypassAuthentication();
        $this->travel(1)->hours();
        $this->registry()->update('Reports', ['notes' => 'Recently edited']);
        $response = $this->get(route('modules.control.index', ['sort' => 'updated']));
        $response->assertOk();
        self::assertSame('Reports', $response->viewData('modules')->items()[0]['name']);
    }

    public function test_search_and_pagination_preserve_query_parameters(): void
    {
        $this->bypassAuthentication();
        $this->module('Addon');
        $this->module('Widget');
        $response = $this->get(route('modules.control.index', ['sort' => 'name', 'page' => 2]));
        $response->assertOk();
        self::assertSame(['Widget'], collect($response->viewData('modules')->items())->pluck('name')->all());
        self::assertStringContainsString('sort=name', $response->viewData('modules')->previousPageUrl());

        $response = $this->get(route('modules.control.index', ['search' => '  ON-DISK  ']));
        $response->assertOk();
        self::assertSame(['Platform'], collect($response->viewData('modules')->items())->pluck('name')->all());
    }

    public function test_detail_and_edit_validate_and_persist_metadata(): void
    {
        $this->bypassAuthentication();
        $url = route('modules.control.show', 'Platform');
        $this->get($url)->assertOk()->assertSee('Platform documentation');
        $this->putJson($url, ['sort_order' => -1, 'version' => str_repeat('v', 51)])
            ->assertUnprocessable()->assertJsonValidationErrors(['sort_order', 'version']);
        $this->assertDatabaseHas('module_statuses', ['module' => 'Platform', 'version' => '2.0.0']);

        $this->put($url, ['description' => 'Edited', 'version' => '2.4.0', 'sort_order' => 12, 'notes' => 'Review'])
            ->assertRedirect($url)->assertSessionHas('status');
        $this->assertDatabaseHas('module_statuses', [
            'module' => 'Platform', 'enabled' => true, 'description' => 'Edited',
            'version' => '2.4.0', 'sort_order' => 12, 'notes' => 'Review',
        ]);
    }

    public function test_bulk_reports_partial_success_and_dependency_blocks(): void
    {
        $this->bypassAuthentication();
        $index = route('modules.control.index');
        $bulk = route('modules.control.bulk');
        $this->postJson($bulk, ['action' => 'remove', 'modules' => [42]])
            ->assertUnprocessable()->assertJsonValidationErrors(['action', 'modules.0']);
        $this->from($index)->post($bulk, ['action' => 'disable', 'modules' => ['Platform', 'Reports', 'Reports']])
            ->assertRedirect($index)
            ->assertSessionHas('warning', '1 module updated. Some modules were blocked: Platform cannot be disabled because it is required by: Reports.');
        $this->assertDatabaseHas('module_statuses', ['module' => 'Platform', 'enabled' => true]);
        $this->assertDatabaseHas('module_statuses', ['module' => 'Reports', 'enabled' => false]);

        $this->from($index)->post($bulk, ['action' => 'enable', 'modules' => ['Reports']])
            ->assertSessionHas('status', '1 module updated.');
        $this->assertDatabaseHas('module_statuses', ['module' => 'Reports', 'enabled' => true]);
    }

    public function test_single_actions_and_sync_update_real_statuses(): void
    {
        $this->bypassAuthentication();
        $index = route('modules.control.index');
        $this->from($index)->post(route('modules.control.disable', 'Platform'))->assertSessionHas('warning');
        $this->from($index)->post(route('modules.control.disable', 'Reports'))->assertSessionHas('status');
        $this->assertDatabaseHas('module_statuses', ['module' => 'Reports', 'enabled' => false]);
        $this->from($index)->post(route('modules.control.enable', 'Reports'))->assertSessionHas('status');
        $this->assertDatabaseHas('module_statuses', ['module' => 'Reports', 'enabled' => true]);
        $this->module('Addon');
        $this->post(route('modules.control.sync'))->assertRedirect($index)->assertSessionHas('status');
        $this->assertDatabaseHas('module_statuses', ['module' => 'Addon', 'enabled' => true]);
    }
}
