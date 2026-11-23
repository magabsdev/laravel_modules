<?php

namespace absdev\Modules\Tests;

use absdev\Modules\Exceptions\InvalidJsonException;
use absdev\Modules\Json;
use Orchestra\Testbench\TestCase;

class JsonTest extends TestCase
{
    private string $filename;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app['config']->set('modules.cache.enabled', false);

        $filename = tempnam(sys_get_temp_dir(), 'absdev-');

        if ($filename === false) {
            throw new \RuntimeException('Unable to create test file');
        }

        $this->filename = $filename;
    }

    protected function tearDown(): void
    {
        if (isset($this->filename) && is_file($this->filename)) {
            unlink($this->filename);
        }

        parent::tearDown();
    }

    public function test_reads_module_json(): void
    {
        file_put_contents(
            $this->filename,
            '{"name":"Example","enabled":true}'
        );

        $json = new Json($this->filename);

        $this->assertSame('Example', $json->get('name'));
        $this->assertTrue($json->get('enabled'));
    }

    public function test_updates_and_saves_manifest_while_preserving_unrelated_attributes(): void
    {
        file_put_contents($this->filename, '{"name":"Example","enabled":true,"nested":{"count":2}}');
        $json = Json::make($this->filename);
        self::assertSame('Example', $json->name);
        self::assertSame('fallback', $json->get('missing', 'fallback'));
        self::assertTrue($json->has('nested'));
        self::assertGreaterThan(0, $json->update(['enabled' => false]));
        self::assertGreaterThan(0, $json->set('version', '1.2.0')->save());
        self::assertSame([
            'name' => 'Example', 'enabled' => false, 'nested' => ['count' => 2], 'version' => '1.2.0',
        ], json_decode((string) $json, true, flags: JSON_THROW_ON_ERROR));
    }

    public function test_rejects_invalid_json(): void
    {
        file_put_contents($this->filename, '{invalid');

        $this->expectException(InvalidJsonException::class);

        new Json($this->filename);
    }
}
