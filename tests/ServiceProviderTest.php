<?php

namespace absdev\Modules\Tests;

use absdev\Modules\LaravelModulesServiceProvider;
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
}
