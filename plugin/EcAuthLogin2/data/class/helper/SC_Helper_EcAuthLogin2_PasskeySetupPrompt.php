<?php

/*
 * EcAuthLogin2 パスワードでログインした直後の、パスキーの設定の案内
 * Copyright (C) 2026 EcAuth
 *
 * This library is free software; you can redistribute it and/or
 * modify it under the terms of the GNU Lesser General Public
 * License as published by the Free Software Foundation; either
 * version 2.1 of the License, or (at your option) any later version.
 */

/**
 * パスワードでログインした直後に、パスキーの設定を勧めるかどうか。
 *
 * 勧めるのは、ログインの後にマイページへ進む会員で、まだパスキーを持たず、ブラウザが
 * パスキーに対応していて、「今はしない」を選んでいないときだけ。購入手続きの途中や、
 * 商品ページのログインブロックからのログインでは勧めない（買い物を止めない）。
 */
class SC_Helper_EcAuthLogin2_PasskeySetupPrompt
{
    /**
     * ログイン画面のスクリプトが、パスキーに対応したブラウザでだけ書く Cookie。
     *
     * スマートフォン用のテンプレートは、ログインのフォームから決まった項目だけを送るので、
     * フォームに項目を足しても届かない。
     */
    public const SUPPORT_COOKIE = 'ecauth_passkey_supported';

    /** 「今はしない」を覚えておく Cookie。端末ごとに覚えれば足りるので、DB には持たない */
    public const LATER_COOKIE = 'ecauth_passkey_setup_later';

    public const LATER_SECONDS = 2592000;

    /** 案内の画面。店舗の URL からの相対パス */
    public const SETUP_PATH = 'mypage/ecauth_passkey_setup.php';

    private const SESSION_TARGET = 'ecauth_customer_passkey_setup_target';

    /**
     * @param bool $available お客様用の接続設定が済んでいる
     * @param bool $supported ログイン画面のスクリプトが、対応しているブラウザだと知らせてきた
     * @param bool $toMypage ログインの後にマイページへ進む
     * @param bool $linked 会員が EcAuth に紐付いている（パスキーを作ったことがある）
     * @param bool $postponed 「今はしない」を選んでから 30 日が過ぎていない
     *
     * @return bool
     */
    public static function shouldPrompt($available, $supported, $toMypage, $linked, $postponed)
    {
        return $available && $supported && $toMypage && !$linked && !$postponed;
    }

    /**
     * 案内の後に進む、ログイン後に本来進むはずだった画面を覚える。
     *
     * @param string $path 店舗の URL からの相対パス
     *
     * @return void
     */
    public static function rememberTarget($path)
    {
        $_SESSION[self::SESSION_TARGET] = $path;
    }

    /**
     * 覚えた画面を取り出して忘れる。
     *
     * @return string 店舗の URL からの相対パス。覚えていなければマイページ
     */
    public static function takeTarget()
    {
        $path = isset($_SESSION[self::SESSION_TARGET]) ? $_SESSION[self::SESSION_TARGET] : null;
        unset($_SESSION[self::SESSION_TARGET]);

        return is_string($path) && $path !== '' ? $path : 'mypage/';
    }
}
