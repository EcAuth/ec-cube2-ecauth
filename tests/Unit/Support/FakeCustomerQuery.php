<?php

namespace EcAuthLogin2\Tests\Unit\Support;

use PHPUnit\Framework\Assert;

/**
 * dtb_customer をメモリに持つ SC_Query のフェイク。会員のパスキーが使う条件だけを解釈する。
 */
class FakeCustomerQuery
{
    /** @var array<int, array<string, mixed>> */
    public $customers;

    /** @var bool */
    public $force_run = false;

    /** @var string|null この条件の書き込みを失敗させる */
    public $brokenWhere;

    public function __construct(array $customers)
    {
        $this->customers = $customers;
    }

    public function select($cols, $from, $where, array $values)
    {
        if ($where === '(email = ? OR email_mobile = ?) AND status = 2 AND del_flg = 0') {
            return array_values(array_filter($this->customers, function ($row) use ($values) {
                return $row['email'] === $values[0] && $row['status'] === '2' && $row['del_flg'] === '0';
            }));
        }
        Assert::assertSame('ecauth_subject = ?', $where);

        return array_values(array_filter($this->customers, function ($row) use ($values) {
            return $row['ecauth_subject'] === $values[0];
        }));
    }

    public function exists($table, $where, array $values)
    {
        Assert::assertSame('ecauth_subject = ? AND customer_id <> ? AND del_flg = 0', $where);
        foreach ($this->customers as $row) {
            if ($row['ecauth_subject'] === $values[0] && $row['customer_id'] !== $values[1] && $row['del_flg'] === '0') {
                return true;
            }
        }

        return false;
    }

    public function update($table, array $set, $where, array $values, array $raw = array())
    {
        if ($where === $this->brokenWhere) {
            // 本体は force_run でなければここで処理を終わらせ、force_run ならステートメントを返す
            Assert::assertTrue($this->force_run);

            return new \stdClass();
        }
        foreach ($this->customers as &$row) {
            if ($where === 'customer_id = ?' && $row['customer_id'] === $values[0]) {
                $row = array_merge($row, $set);
            }
            if ($where === 'ecauth_subject = ? AND del_flg = 1'
                && $row['ecauth_subject'] === $values[0]
                && $row['del_flg'] === '1'
            ) {
                Assert::assertSame(array('ecauth_subject' => 'NULL'), $raw);
                $row['ecauth_subject'] = null;
            }
        }

        return 1;
    }
}
