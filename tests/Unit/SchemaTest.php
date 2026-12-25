<?php

namespace EcAuthLogin2\Tests\Unit;

use EcAuthLogin2\Tests\Unit\Support\FakeSchemaQuery;
use PHPUnit\Framework\TestCase;

/**
 * 新規導入、1.1.1 からの更新、再実行のどれでも同じ形になることを固定する。
 */
class SchemaTest extends TestCase
{
    private const NEW_INDEX = 'uk_dtb_customer_ecauth_subject';
    private const OLD_INDEX = 'idx_dtb_customer_ecauth_subject';

    /** @var string|false */
    private $originalErrorLog;

    protected function setUp(): void
    {
        $this->originalErrorLog = ini_set('error_log', '/dev/null');
    }

    protected function tearDown(): void
    {
        ini_set('error_log', (string) $this->originalErrorLog);
    }

    public function testFreshInstallAndUpdateReachTheSameShape()
    {
        $fresh = $this->freshDatabase();
        $updated = $this->version111Database();

        $this->apply($fresh);
        $this->apply($updated);

        self::assertEquals($fresh->tables, $updated->tables);
        self::assertEquals($fresh->indexes, $updated->indexes);
        self::assertContains('ecauth_subject', $fresh->tables['dtb_member']);
        self::assertContains('ecauth_subject', $fresh->tables['dtb_customer']);
        self::assertContains('ecauth_verified_email_hash', $fresh->tables['dtb_customer']);
        self::assertArrayHasKey('plg_ecauth_customer_sync', $fresh->tables);
        self::assertArrayHasKey('plg_ecauth_rate_limit', $fresh->tables);
        self::assertArrayHasKey(self::NEW_INDEX, $fresh->indexes);
        self::assertArrayNotHasKey(self::OLD_INDEX, $updated->indexes);
    }

    public function testSecondRunChangesNothing()
    {
        $query = $this->version111Database();
        $this->apply($query);
        $query->queries = array();

        $this->apply($query);

        self::assertSame(array(), $query->queries);
    }

    public function testDuplicateSubjectIsRemovedFromWithdrawnCustomerOnly()
    {
        $query = $this->version111Database();
        $query->customers = array(
            array('ecauth_subject' => 'a', 'del_flg' => 1),
            array('ecauth_subject' => 'a', 'del_flg' => 0),
            array('ecauth_subject' => 'b', 'del_flg' => 1),
        );

        $this->apply($query);

        self::assertSame(array(null, 'a', 'b'), array_column($query->customers, 'ecauth_subject'));
        self::assertArrayHasKey(self::NEW_INDEX, $query->indexes);
    }

    public function testActiveDuplicatesAreKeptWithoutUniqueIndex()
    {
        $query = $this->version111Database();
        $query->customers = array(
            array('ecauth_subject' => 'a', 'del_flg' => 0),
            array('ecauth_subject' => 'a', 'del_flg' => 0),
        );

        $this->apply($query);

        self::assertSame(array('a', 'a'), array_column($query->customers, 'ecauth_subject'));
        self::assertArrayNotHasKey(self::NEW_INDEX, $query->indexes);
        self::assertArrayHasKey(self::OLD_INDEX, $query->indexes);
        self::assertArrayHasKey('plg_ecauth_customer_sync', $query->tables);
    }

    private function apply(FakeSchemaQuery $query)
    {
        // アップデート中は旧版と新版を続けて読むことがあるので、何度読んでも使えることも兼ねて確かめる。
        $schema = require __DIR__.'/../../plugin/EcAuthLogin2/schema.php';
        $schema->apply($query);
    }

    private function freshDatabase()
    {
        return new FakeSchemaQuery(array('dtb_member' => array('member_id'), 'dtb_customer' => array('customer_id')));
    }

    private function version111Database()
    {
        $query = new FakeSchemaQuery(array(
            'dtb_member' => array('member_id', 'ecauth_subject'),
            'dtb_customer' => array('customer_id', 'ecauth_subject'),
        ));
        $query->indexes = array(
            'idx_dtb_member_ecauth_subject' => 'dtb_member',
            self::OLD_INDEX => 'dtb_customer',
        );

        return $query;
    }
}
