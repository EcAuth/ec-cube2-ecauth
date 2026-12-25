<?php

/*
 * EcAuthLogin2 会員のパスキーの操作の回数制限
 * Copyright (C) 2026 EcAuth
 *
 * This library is free software; you can redistribute it and/or
 * modify it under the terms of the GNU Lesser General Public
 * License as published by the Free Software Foundation; either
 * version 2.1 of the License, or (at your option) any later version.
 */

/**
 * EcAuth からは全員が店舗のサーバーの IP に見えるので、会員や IP ごとの制限はここで行う。
 *
 * 最初の操作から一定の時間に受け付ける回数を数える。上限は EC-CUBE 4 系プラグインと揃える。
 */
class SC_Helper_EcAuthLogin2_RateLimit
{
    /** @var array<string, array{0: int, 1: int}> 操作 => [回数, 秒] */
    public const LIMITS = array(
        // IP ごと
        'login' => array(10, 60),
        // 会員ごと
        'reauth' => array(10, 60),
        'register' => array(10, 60),
        // ログイン中の端末を触った人に、パスワードを総当たりさせない
        'verify_password' => array(10, 1800),
    );

    private const TABLE = 'plg_ecauth_rate_limit';

    /** @var SC_Query */
    private $objQuery;

    /**
     * @param SC_Query|null $objQuery 省略時はシングルトンを使う（テスト用の注入口）
     */
    public function __construct($objQuery = null)
    {
        // getSingletonInstance() は複製を返すので、ここで変えても他の処理には影響しない。
        $this->objQuery = $objQuery === null ? SC_Query_Ex::getSingletonInstance() : $objQuery;
        // 同時に最初の操作が来ると、片方の追加が一意制約で失敗する。処理ごと終わらせずに数え直す。
        $this->objQuery->force_run = true;
    }

    /**
     * 操作を 1 回数え、上限を超えていないかを返す。
     *
     * @param string $action LIMITS のキー
     * @param int|string $target IP アドレスか会員 ID
     * @param int|null $now UNIX 時間（テスト用の注入口）
     * @return bool 操作してよければ true
     */
    public function consume($action, $target, $now = null)
    {
        list($limit, $seconds) = self::LIMITS[$action];
        $now = $now === null ? time() : $now;
        $key = hash('sha256', $action . ':' . $target);

        // 期限の切れた行は、他の人の分もまとめて片付ける
        $this->objQuery->delete(self::TABLE, 'expires_at <= ?', array($now));
        if (!$this->increment($key)) {
            $this->objQuery->insert(
                self::TABLE,
                array('rate_key' => $key, 'hits' => 0, 'expires_at' => $now + $seconds)
            );
            // 書き込めない間は回数が増えず、古い値で通してしまうので拒否する
            if (!$this->increment($key)) {
                return false;
            }
        }
        $hits = $this->objQuery->get('hits', self::TABLE, 'rate_key = ?', array($key));

        // 数えられないときは、制限なしで通さない
        return is_numeric($hits) && (int) $hits <= $limit;
    }

    /**
     * @param string $key
     * @return bool 行があり、書き込めたら true
     * @phpstan-impure
     */
    private function increment($key)
    {
        $affected = $this->objQuery->update(
            self::TABLE,
            array(),
            'rate_key = ?',
            array($key),
            array('hits' => 'hits + 1')
        );

        return is_int($affected) && $affected > 0;
    }
}
