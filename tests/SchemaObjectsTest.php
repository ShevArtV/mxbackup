<?php

namespace MxBackup\Tests;

use MxBackup\Core\Database\SchemaObjects;
use MxBackup\Tests\Fake\ScriptedDatabase;
use PHPUnit\Framework\TestCase;

final class SchemaObjectsTest extends TestCase
{
    /** @dataProvider headers */
    public function testTriggerNameIsWrittenTheSameWayHoweverItWasTyped($head)
    {
        $body = ' AFTER INSERT ON items FOR EACH ROW SET @a = 1';
        $database = new ScriptedDatabase([
            'information_schema.TRIGGERS' => [['name' => 'on_add', 'tbl' => 'items']],
            'SHOW CREATE TRIGGER' => [['SQL Original Statement' => $head . $body, 'sql_mode' => '']],
        ]);

        $objects = (new SchemaObjects($database))->collect(['items']);

        self::assertCount(1, $objects);
        self::assertSame('CREATE TRIGGER `on_add`' . $body, $objects[0]['sql']);
    }

    public static function headers()
    {
        return [
            'без кавычек' => ['CREATE TRIGGER on_add'],
            'с владельцем' => ['CREATE DEFINER=`root`@`localhost` TRIGGER `on_add`'],
            'с базой' => ['CREATE DEFINER=root@localhost trigger shop.on_add'],
            'с базой в кавычках' => ['CREATE TRIGGER `shop` . `on_add`'],
        ];
    }

    public function testObjectWithoutReadableDefinitionIsReported()
    {
        $database = new ScriptedDatabase([
            'information_schema.TRIGGERS' => [['name' => 'on_add', 'tbl' => 'items']],
            'SHOW CREATE TRIGGER' => [['SQL Original Statement' => null]],
        ]);
        $objects = new SchemaObjects($database);

        self::assertSame([], $objects->collect(['items']));
        self::assertStringContainsString('on_add', implode(' ', $objects->getWarnings()));
    }
}
