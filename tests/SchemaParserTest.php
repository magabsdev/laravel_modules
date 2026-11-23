<?php

namespace absdev\Modules\Tests;

use absdev\Modules\Support\Migrations\NameParser;
use absdev\Modules\Support\Migrations\SchemaParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SchemaParserTest extends TestCase
{
    #[DataProvider('migrationNames')]
    public function test_recognizes_aliases_and_extracts_table_names(string $name, string $predicate): void
    {
        $parser = new NameParser($name);
        self::assertTrue($parser->{$predicate}());
        self::assertSame('order_items', $parser->getTableName());
    }

    public static function migrationNames(): array
    {
        return [
            ['make_order_items_table', 'isCreate'],
            ['append_price_to_order_items_table', 'isAdd'],
            ['remove_price_from_order_items_table', 'isDelete'],
            ['destroy_order_items_table', 'isDrop'],
        ];
    }

    public function test_renders_column_modifiers_custom_attributes_and_foreign_keys(): void
    {
        $parser = new SchemaParser("title:string:nullable:default('draft'), remember_token, soft_delete, belongsTo:Order:id:orders:cascadeOnDelete");
        $up = $parser->up();

        self::assertStringContainsString("->string('title')->nullable()->default('draft')", $up);
        self::assertStringContainsString('->rememberToken()', $up);
        self::assertStringContainsString('->softDeletes()', $up);
        self::assertStringContainsString("->integer('order_id')->unsigned()", $up);
        self::assertStringContainsString("->foreign('order_id')->references('id')->on('orders')->cascadeOnDelete()", $up);
        self::assertSame("\t\t\t".'$table->dropColumn(\'title\');'.PHP_EOL, (new SchemaParser('title:string:nullable'))->down());
        self::assertSame('', (new SchemaParser)->render());
    }
}
