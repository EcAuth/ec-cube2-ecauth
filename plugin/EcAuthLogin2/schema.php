<?php

/*
 * EcAuthLogin2 データベースの列・索引・表
 * Copyright (C) 2026 EcAuth
 *
 * This library is free software; you can redistribute it and/or
 * modify it under the terms of the GNU Lesser General Public
 * License as published by the Free Software Foundation; either
 * version 2.1 of the License, or (at your option) any later version.
 *
 * インストール（EcAuthLogin2::doInstall()）とアップデート（plugin_update::update()）の
 * 両方から呼ぶ。何度実行しても同じ結果になる。
 *
 * 名前のあるクラスにせず、無名クラスのオブジェクトを返しているのは filemap.php と同じ理由。
 * アップデート中は旧バージョンのクラスが読み込まれていて、同じ名前では新しい定義を使えない。
 */

return new class () {
    /**
     * @param SC_Query_Ex|null $objQuery 省略時はシングルトンを使う（テスト用の注入口）
     */
    public function apply($objQuery = null)
    {
        if ($objQuery === null) {
            $objQuery = SC_Query_Ex::getSingletonInstance();
        }

        $this->ensureColumn($objQuery, 'dtb_member', 'ecauth_subject', 'VARCHAR(255)');
        $this->ensureIndex($objQuery, 'dtb_member', 'idx_dtb_member_ecauth_subject', 'ecauth_subject', true);

        $this->ensureColumn($objQuery, 'dtb_customer', 'ecauth_subject', 'VARCHAR(255)');
        $this->ensureCustomerSubjectIsUnique($objQuery);
        // 会員が確認メールのリンクを開いて確かめたメールアドレスの SHA-256
        $this->ensureColumn($objQuery, 'dtb_customer', 'ecauth_verified_email_hash', 'VARCHAR(64)');

        // EcAuth にまだ伝えていない、会員の退会とメールアドレスの変更。送り終えたら行を消す。
        // front_client_id は変更があったときのお客様用 Client ID。設定を別の Client に変えた後に、
        // 前の Client の分を新しい Client に送らないために持つ。next_attempt_at は UNIX 時間。
        $this->ensureTable(
            $objQuery,
            'plg_ecauth_customer_sync',
            'sync_id VARCHAR(32) NOT NULL,'
            . ' front_client_id VARCHAR(255) NOT NULL,'
            . ' customer_id INT NOT NULL,'
            . ' action VARCHAR(16) NOT NULL,'
            . ' attempts INT DEFAULT 0 NOT NULL,'
            . ' next_attempt_at BIGINT DEFAULT 0 NOT NULL,'
            . ' create_date TIMESTAMP DEFAULT CURRENT_TIMESTAMP NOT NULL,'
            . ' PRIMARY KEY (sync_id)'
        );
        $this->ensureIndex(
            $objQuery,
            'plg_ecauth_customer_sync',
            'idx_plg_ecauth_customer_sync_next',
            'next_attempt_at',
            false
        );

        // 会員のパスキーの操作の回数。rate_key は操作と IP や会員 ID から作ったハッシュ。
        $this->ensureTable(
            $objQuery,
            'plg_ecauth_rate_limit',
            'rate_key VARCHAR(64) NOT NULL,'
            . ' hits INT DEFAULT 0 NOT NULL,'
            . ' expires_at BIGINT NOT NULL,'
            . ' PRIMARY KEY (rate_key)'
        );
        $this->ensureIndex(
            $objQuery,
            'plg_ecauth_rate_limit',
            'idx_plg_ecauth_rate_limit_expires',
            'expires_at',
            false
        );
    }

    /**
     * 会員の subject を一意にする。1.1.1 までは一意でない索引だった。
     *
     * 重複があると一意な索引を作れず、本体は SQL のエラーで処理ごと終了する。先に調べ、
     * 退会済みの会員の分だけを外す。有効な会員どうしの重複は、どちらが正しいか決められない
     * ので触らず、一意でない索引のまま残して記録する。
     */
    private function ensureCustomerSubjectIsUnique($objQuery)
    {
        $table = 'dtb_customer';
        $uniqueIndex = 'uk_dtb_customer_ecauth_subject';
        $oldIndex = 'idx_dtb_customer_ecauth_subject';

        if (!$this->indexExists($objQuery, $table, $uniqueIndex)) {
            foreach ($this->findDuplicateSubjects($objQuery) as $subject) {
                $objQuery->update(
                    $table,
                    array(),
                    'ecauth_subject = ? AND del_flg = 1',
                    array($subject),
                    array('ecauth_subject' => 'NULL')
                );
            }

            $remaining = count($this->findDuplicateSubjects($objQuery));
            if ($remaining > 0) {
                $this->ensureIndex($objQuery, $table, $oldIndex, 'ecauth_subject', false);
                error_log(
                    '[EcAuthLogin2] ' . $remaining . ' ecauth_subject value(s) are shared by active customers;'
                    . ' kept the non-unique index on ' . $table
                );

                return;
            }
            $this->ensureIndex($objQuery, $table, $uniqueIndex, 'ecauth_subject', true);
        }

        if ($this->indexExists($objQuery, $table, $oldIndex)) {
            $objQuery->query('DROP INDEX ' . $oldIndex . ($this->isPostgres() ? '' : ' ON ' . $table));
        }
    }

    /**
     * @return array<int, string>
     */
    private function findDuplicateSubjects($objQuery)
    {
        $rows = $objQuery->getAll(
            'SELECT ecauth_subject FROM dtb_customer WHERE ecauth_subject IS NOT NULL'
            . ' GROUP BY ecauth_subject HAVING COUNT(*) > 1'
        );

        return array_column($rows, 'ecauth_subject');
    }

    private function ensureColumn($objQuery, $table, $column, $type)
    {
        if (in_array($column, $objQuery->listTableFields($table))) {
            return;
        }
        $objQuery->query('ALTER TABLE ' . $table . ' ADD ' . $column . ' ' . $type);
        error_log('[EcAuthLogin2] Added ' . $column . ' column to ' . $table);
    }

    private function ensureTable($objQuery, $table, $definition)
    {
        if (in_array($table, $objQuery->listTables())) {
            return;
        }
        // MySQL は既定のエンジンがサーバーの設定で変わる。行のロックを使うので InnoDB にする。
        $objQuery->query(
            'CREATE TABLE ' . $table . ' (' . $definition . ')' . ($this->isPostgres() ? '' : ' ENGINE=InnoDB')
        );
        error_log('[EcAuthLogin2] Created table ' . $table);
    }

    /**
     * 列だけがあって索引が無い環境（途中での失敗、手動での追加等）でも索引を補う。
     */
    private function ensureIndex($objQuery, $table, $indexName, $column, $unique)
    {
        if ($this->indexExists($objQuery, $table, $indexName)) {
            return;
        }
        $objQuery->query(
            'CREATE ' . ($unique ? 'UNIQUE ' : '') . 'INDEX ' . $indexName . ' ON ' . $table . ' (' . $column . ')'
        );
        error_log('[EcAuthLogin2] Created index ' . $indexName . ' on ' . $table);
    }

    private function indexExists($objQuery, $table, $indexName)
    {
        if ($this->isPostgres()) {
            $row = $objQuery->getRow(
                'indexname',
                'pg_indexes',
                'schemaname = CURRENT_SCHEMA() AND tablename = ? AND indexname = ?',
                array($table, $indexName)
            );
        } else {
            $row = $objQuery->getRow(
                'INDEX_NAME',
                'INFORMATION_SCHEMA.STATISTICS',
                'TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?',
                array($table, $indexName)
            );
        }

        return !empty($row);
    }

    private function isPostgres()
    {
        return defined('DB_TYPE') && DB_TYPE === 'pgsql';
    }
};
