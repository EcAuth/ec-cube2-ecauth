<?php

namespace EcAuthLogin2\Tests\Unit\Support;

/**
 * schema.php が使う範囲だけの、列・索引・表と会員を持つ SC_Query_Ex のフェイク。
 */
class FakeSchemaQuery
{
    /** @var array<string, array<int, string>> 表 => 列 */
    public $tables;

    /** @var array<string, string> 索引 => 表 */
    public $indexes = array();

    /** @var array<int, array{ecauth_subject: string|null, del_flg: int}> */
    public $customers = array();

    /** @var array<int, string> 発行された SQL */
    public $queries = array();

    public function __construct(array $tables)
    {
        $this->tables = $tables;
    }

    public function listTables()
    {
        return array_keys($this->tables);
    }

    public function listTableFields($table)
    {
        return $this->tables[$table];
    }

    public function query($sql)
    {
        $this->queries[] = $sql;
        if (preg_match('/^ALTER TABLE (\w+) ADD (\w+) /', $sql, $m)) {
            $this->tables[$m[1]][] = $m[2];
        } elseif (preg_match('/^CREATE TABLE (\w+) /', $sql, $m)) {
            $this->tables[$m[1]] = array();
        } elseif (preg_match('/^CREATE (UNIQUE )?INDEX (\w+) ON (\w+) /', $sql, $m)) {
            if ($m[2] === 'uk_dtb_customer_ecauth_subject' && $this->getAll('') !== array()) {
                throw new \RuntimeException('duplicate key');
            }
            $this->indexes[$m[2]] = $m[3];
        } elseif (preg_match('/^DROP INDEX (\w+)/', $sql, $m)) {
            unset($this->indexes[$m[1]]);
        } else {
            throw new \RuntimeException('unexpected SQL: '.$sql);
        }
    }

    public function getRow($col, $table, $where, $values)
    {
        return isset($this->indexes[$values[1]]) && $this->indexes[$values[1]] === $values[0]
            ? array('name' => $values[1])
            : null;
    }

    /** 重複している subject の一覧だけを返す */
    public function getAll($sql)
    {
        $counts = array_count_values(array_filter(array_column($this->customers, 'ecauth_subject')));
        $rows = array();
        foreach ($counts as $subject => $count) {
            if ($count > 1) {
                $rows[] = array('ecauth_subject' => $subject);
            }
        }

        return $rows;
    }

    public function update($table, $values, $where, $whereValues, $rawSql)
    {
        foreach ($this->customers as $i => $customer) {
            if ($customer['ecauth_subject'] === $whereValues[0] && $customer['del_flg'] === 1) {
                $this->customers[$i]['ecauth_subject'] = null;
            }
        }
    }
}
