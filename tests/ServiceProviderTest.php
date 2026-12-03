<?php

namespace absdev\Modules\Tests;

use absdev\Modules\LaravelModulesServiceProvider;
use Illuminate\Support\ServiceProvider;
use Orchestra\Testbench\TestCase;

class ServiceProviderTest extends TestCase
{
    protected function getPackageProviders($app)
    {
        return [
            LaravelModulesServiceProvider::class,
        ];
    }

    public function test_service_provider_is_registered(): void
    {
        $this->assertTrue(
            $this->app->providerIsLoaded(
                LaravelModulesServiceProvider::class
            )
        );
    }

    public function test_only_the_package_configuration_can_be_published(): void
    {
        $this->assertSame(
            [config_path('modules.php')],
            array_values(ServiceProvider::pathsToPublish(LaravelModulesServiceProvider::class)),
        );
    }
}
