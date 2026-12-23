<?php

namespace MxBackup\Tests;

use MxBackup\Core\Masking\PersonalColumns;
use MxBackup\Core\Contract\DatabaseAdapterInterface;
use MxBackup\Core\Masking\DevMasking;
use MxBackup\Core\Masking\Masker;
use MxBackup\Core\Masking\RuleFactory;
use MxBackup\Core\Masking\StandardRules;
use MxBackup\Core\Report\RunReport;
use MxBackup\Core\Restore\DatabaseImporter;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class PersonalDataTest extends TestCase
{
    private function masker(array $custom = [])
    {
        return new Masker(array_merge(StandardRules::rules(), (new RuleFactory())->createMany($custom)), null, [], true);
    }

    public function testThirdPartyColumnsAreMaskedByName()
    {
        $row = $this->masker()->maskRow('modx_bookings', [
            'id' => 5, 'name' => 'Иванова Анна', 'customer_phone' => '+7 (912) 345-67-89', 'passport' => '4510 123456',
            'clientEmail' => 'anna@mail.test', 'api_token' => 'tok_live_1', 'note' => 'обычный текст', 'status' => 'new',
        ]);
        $all = json_encode($row, JSON_UNESCAPED_UNICODE);
        foreach (['Анна', '345-67', '4510', 'anna@', 'tok_live'] as $leak) {
            self::assertStringNotContainsString($leak, $all);
        }
        self::assertSame('обычный текст', $row['note']);
        self::assertSame('new', $row['status']);
    }

    public function testCatalogNamesStay()
    {
        $masker = $this->masker();
        self::assertSame('Доставка', $masker->maskRow('modx_t', ['id' => 1, 'name' => 'Доставка', 'price' => '10'])['name']);
        self::assertSame('Бренд', $masker->maskRow('modx_ms3_vendors', ['id' => 1, 'name' => 'Бренд', 'email' => 'a@b.test'])['name']);
        self::assertSame('Москва', $masker->maskRow('modx_cities', ['id' => 1, 'city' => 'Москва'])['city']);
        self::assertSame('sales@shop.test', $masker->maskRow('modx_site_content', ['id' => 1, 'introtext' => 'sales@shop.test'])['introtext']);
    }

    public function testFormValuesInsideJson()
    {
        $values = '{"name":"Анна","phone":"+79123456789","email":"anna@mail.test","size":"XL","nested":{"contact":"anna@mail.test"},"empty":{}}';
        $masker = $this->masker();
        $masked = $masker->maskRow('modx_formit_forms', ['id' => 1, 'values' => $values])['values'];
        self::assertSame([], $masker->getSuspects());
        self::assertStringNotContainsString('Анна', $masked);
        self::assertStringNotContainsString('anna@', $masked);
        self::assertStringNotContainsString('79123456789', $masked);
        self::assertStringContainsString('"size":"XL"', $masked);
        self::assertStringContainsString('"empty":{}', $masked);

        $plain = '{ "a": 1.0, "name": "Размер" }';
        self::assertSame($plain, $this->masker()->maskRow('modx_t', ['id' => 1, 'config' => $plain])['config']);
    }

    public function testSettingsWithAccounts()
    {
        $masker = $this->masker();
        foreach (['pay_merchant_id', 'smsc_login', 'crm_webhook', 'crm_webhook_url'] as $key) {
            self::assertSame('', $masker->maskRow('modx_system_settings', ['key' => $key, 'value' => 'real-1'])['value'], $key);
        }
        self::assertSame('1', $masker->maskRow('modx_system_settings', ['key' => 'allow_forgot_login', 'value' => '1'])['value']);
        self::assertStringEndsWith('@example.test', $masker->maskRow('modx_system_settings', ['key' => 'emailsender', 'value' => 'boss@shop.test'])['value']);
        self::assertTrue($masker->shouldTruncate('modx_manager_log'));
    }

    public function testUniqueColumnsStayUnique()
    {
        $meta = [
            'id' => ['Type' => 'int(10)', 'Null' => 'NO'],
            'token' => ['Type' => 'varchar(40)', 'Null' => 'NO', 'Unique' => true],
            'email' => ['Type' => 'varchar(191)', 'Null' => 'NO', 'Unique' => true],
        ];
        $masker = $this->masker();
        $tokens = $emails = [];
        for ($i = 1; $i <= 20000; $i++) {
            $row = $masker->maskRow('modx_customers', ['id' => $i, 'token' => 't' . $i, 'email' => 'c' . $i . '@mail.test'], $meta);
            $tokens[$row['token']] = true;
            $emails[$row['email']] = true;
        }
        self::assertCount(20000, $tokens);
        self::assertCount(20000, $emails);
        self::assertSame('{}', $masker->maskRow('modx_t', ['id' => 1, 'token' => '{"a":1}'], ['token' => ['Type' => 'json', 'Null' => 'NO']])['token']);
    }

    public function testLeftoversAreReportedAndKeepSilencesThem()
    {
        $row = ['id' => 1, 'message' => 'Перезвонить: anna@mail.test'];
        $masking = new DevMasking(['masking' => ['standard' => true, 'rules' => []]]);
        $masking->getMasker()->maskRow('modx_notes', $row);
        $report = new RunReport(1);
        self::assertSame('partial', $masking->conclude($report));
        self::assertStringContainsString('modx_notes.message (1)', $report->toArray()['warnings'][0]);

        $keep = ['target_type' => 'column', 'target' => 'modx_notes.message', 'action' => 'keep', 'priority' => 10, 'active' => 1];
        $masking = new DevMasking(['masking' => ['standard' => true, 'rules' => [$keep]]]);
        self::assertSame($row, $masking->getMasker()->maskRow('modx_notes', $row));
        self::assertSame([], $masking->getMasker()->getSuspects());
    }

    public function testDevWithoutRulesIsNotCalledMasked()
    {
        $masking = new DevMasking(['masking' => ['standard' => false, 'rules' => []]]);
        $report = new RunReport(1);
        $masking->plan(['modx_users'], static function () {
            return ['id' => [], 'username' => [], 'password' => []];
        }, $report);
        self::assertSame('not_applied', $masking->conclude($report));
        self::assertStringContainsString('не обезличена', $report->toArray()['warnings'][0]);
    }

    public function testOldDevCopyWithRepeatedKeysIsRestored()
    {
        $path = tempnam(sys_get_temp_dir(), 'mxb');
        file_put_contents($path, "INSERT INTO `t` (`a`) VALUES ('');\nINSERT INTO `t` (`a`) VALUES ('');\n");
        $count = 0;
        $database = $this->createMock(DatabaseAdapterInterface::class);
        $database->method('select')->willReturn([]);
        $database->method('executeRestoreStatement')->willReturnCallback(static function ($sql) use (&$count) {
            if (strpos($sql, 'INSERT') === 0 && ++$count > 1) {
                throw new RuntimeException("Duplicate entry '' for key 'a'");
            }
        });
        $result = (new DatabaseImporter($database))->import($path, null, true);
        self::assertStringContainsString('Таблица t: пропущено строк', $result['warnings'][0]);
        $this->expectException(RuntimeException::class);
        try {
            (new DatabaseImporter($database))->import($path);
        } finally {
            unlink($path);
        }
    }

    public function testLongTextIsScannedInLinearTime()
    {
        $text = str_repeat('0c44-ff19-11f1-a4fa-66ad859db91a77a8', 6000);
        $started = microtime(true);
        self::assertFalse(PersonalColumns::mentions($text));
        self::assertTrue(PersonalColumns::mentions($text . ' ivan@mail.test'));
        self::assertLessThan(1.0, microtime(true) - $started);
        self::assertSame('email', PersonalColumns::wholeValue(implode(', ', array_fill(0, 20000, 'ivan@mail.test'))));
    }
}
