<?php

namespace EcAuthLogin2\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SC_Helper_EcAuthLogin2_RateLimit as RateLimit;

class RateLimitTest extends TestCase
{
    public function testLimitsPerTargetWithinWindow()
    {
        $limit = new RateLimit($this->createQuery());

        for ($i = 0; $i < 10; $i++) {
            self::assertTrue($limit->consume('login', '192.0.2.1', 1000 + $i));
        }
        self::assertFalse($limit->consume('login', '192.0.2.1', 1059));
        self::assertTrue($limit->consume('login', '192.0.2.2', 1059), '相手ごとに数える');
        self::assertTrue($limit->consume('reauth', '192.0.2.1', 1059), '操作ごとに数える');
        self::assertTrue($limit->consume('login', '192.0.2.1', 1060), '最初の操作から 1 分で戻る');
    }

    public function testConcurrentInsertIsCounted()
    {
        $query = $this->createQuery();
        $query->raceOnInsert = true;

        self::assertTrue((new RateLimit($query))->consume('login', 'ip', 1000));
        self::assertSame(2, current($query->rows)['hits']);
    }

    public function testDeniesWhenCountIsUnavailable()
    {
        $query = $this->createQuery();
        $query->broken = true;

        self::assertFalse((new RateLimit($query))->consume('login', 'ip', 1000));
    }

    public function testDeniesWhenExistingCountCannotBeIncremented()
    {
        $query = $this->createQuery();
        $limit = new RateLimit($query);
        $limit->consume('login', 'ip', 1000);
        $query->broken = true;

        self::assertFalse($limit->consume('login', 'ip', 1001));
    }

    private function createQuery()
    {
        return new class {
            public $force_run = false;
            public $rows = array();
            public $raceOnInsert = false;
            public $broken = false;

            public function delete($table, $where, array $values)
            {
                $this->rows = array_filter($this->rows, function ($row) use ($values) {
                    return $row['expires_at'] > $values[0];
                });
            }

            public function update($table, array $set, $where, array $values, array $raw)
            {
                if ($this->broken || !isset($this->rows[$values[0]])) {
                    return 0;
                }

                return ++$this->rows[$values[0]]['hits'] ? 1 : 0;
            }

            public function insert($table, array $row)
            {
                if ($this->broken) {
                    return;
                }
                // 先に別のリクエストが追加し、こちらの追加は一意制約で失敗した状態
                $this->rows[$row['rate_key']] = array('hits' => $this->raceOnInsert ? 1 : $row['hits'], 'expires_at' => $row['expires_at']);
            }

            public function get($col, $table, $where, array $values)
            {
                return isset($this->rows[$values[0]]) ? (string) $this->rows[$values[0]]['hits'] : null;
            }
        };
    }
}
