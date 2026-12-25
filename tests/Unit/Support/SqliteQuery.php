<?php

namespace EcAuthLogin2\Tests\Unit\Support;

use PDO;

/**
 * SQL をそのまま SQLite で動かす SC_Query のフェイク。
 */
class SqliteQuery
{
    /** @var bool */
    public $force_run = false;

    /** @var callable|null 会員の行をロックするときに呼ぶ。その間に起きた変更を再現する */
    public $onLock;

    /** @var callable|null プラグインの設定を読んだ直後に呼ぶ。その後に起きた変更を再現する */
    public $onConfigRead;

    /** @var string|null この文字列を含む SQL を失敗させる */
    public $broken;

    /** @var PDO */
    private $pdo;

    public function __construct()
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('CREATE TABLE dtb_plugin (plugin_code TEXT, free_field1 TEXT)');
        $this->pdo->exec('CREATE TABLE dtb_customer (customer_id INT, email TEXT, del_flg INT DEFAULT 0, ecauth_subject TEXT)');
        $this->pdo->exec(
            'CREATE TABLE plg_ecauth_customer_sync (sync_id TEXT, front_client_id TEXT, customer_id INT, action TEXT,'
            .' attempts INT DEFAULT 0, next_attempt_at INT DEFAULT 0, create_date TEXT DEFAULT CURRENT_TIMESTAMP)'
        );
    }

    public function getAll($sql, array $values = array())
    {
        if (substr($sql, -11) === ' FOR UPDATE') {
            $sql = substr($sql, 0, -11);
            if ($this->onLock !== null) {
                call_user_func($this->onLock);
            }
        }
        $statement = $this->run($sql, $values);

        $rows = $statement === null ? null : $statement->fetchAll(PDO::FETCH_ASSOC);
        if ($this->onConfigRead !== null && strpos($sql, 'dtb_plugin') !== false) {
            call_user_func($this->onConfigRead);
        }

        return $rows;
    }

    public function insert($table, array $row)
    {
        return $this->write(
            "INSERT INTO $table (".implode(', ', array_keys($row)).') VALUES ('.implode(', ', array_fill(0, count($row), '?')).')',
            array_values($row)
        );
    }

    public function update($table, array $set, $where, array $values, array $raw = array())
    {
        $columns = array();
        foreach (array_keys($set) as $column) {
            $columns[] = "$column = ?";
        }
        foreach ($raw as $column => $expression) {
            $columns[] = "$column = $expression";
        }

        return $this->write("UPDATE $table SET ".implode(', ', $columns)." WHERE $where", array_merge(array_values($set), $values));
    }

    public function delete($table, $where, array $values)
    {
        return $this->write("DELETE FROM $table WHERE $where", $values);
    }

    public function begin()
    {
        $this->pdo->beginTransaction();
    }

    public function commit()
    {
        $this->pdo->commit();
    }

    public function rollback()
    {
        $this->pdo->rollBack();
    }

    public function inTransaction()
    {
        return $this->pdo->inTransaction();
    }

    private function write($sql, array $values)
    {
        $statement = $this->run($sql, $values);

        // 本体は force_run のとき、失敗すると件数ではなくオブジェクトを返す
        return $statement === null ? new \stdClass() : $statement->rowCount();
    }

    private function run($sql, array $values)
    {
        if ($this->broken !== null && strpos($sql, $this->broken) !== false) {
            return null;
        }
        $statement = $this->pdo->prepare($sql);
        $statement->execute($values);

        return $statement;
    }
}
