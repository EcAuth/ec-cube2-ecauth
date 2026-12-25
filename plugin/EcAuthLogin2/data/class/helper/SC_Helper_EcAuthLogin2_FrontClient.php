<?php

/*
 * EcAuthLogin2 お客様用 Client の入力の判定
 * Copyright (C) 2026 EcAuth
 *
 * This library is free software; you can redistribute it and/or
 * modify it under the terms of the GNU Lesser General Public
 * License as published by the Free Software Foundation; either
 * version 2.1 of the License, or (at your option) any later version.
 */

/**
 * 設定画面で入力された Client ID が、欄の用途と接続先に合っているかを判定する。
 *
 * EC-CUBE に依存しない純粋な判定のみを置く。規則は 4 系プラグイン（EcAuthLogin43 の
 * Service/FrontClientPolicy）と同じにする。
 */
class SC_Helper_EcAuthLogin2_FrontClient
{
    /** 管理者用と同じ接続先 */
    public const TENANT_MATCH = 'match';

    /** 管理者用とは別の接続先 */
    public const TENANT_MISMATCH = 'mismatch';

    /** EcAuth に存在しない Client ID */
    public const TENANT_NOT_FOUND = 'not_found';

    /** 確かめられなかった（URL を手動指定する開発環境や、通信の失敗） */
    public const TENANT_UNVERIFIED = 'unverified';

    /**
     * Client ID の形から用途を判定する。
     *
     * EcAuth は管理者用を `ec-{組織コード}-{32 桁の 16 進}`、お客様用を
     * `ec-{組織コード}-front-{32 桁の 16 進}` で採番する。組織コード自体が `-front` で
     * 終わるサイトの管理者用は後者と見分けが付かないので、組織コード（client-resolve の
     * tenant_name）が分かるときはそれを取り除いてから判定する。
     *
     * @param string|null $clientId
     * @param string|null $tenantName
     * @return string|null SC_Helper_EcAuthLogin2::CLIENT_ADMIN / CLIENT_FRONT。
     *                     どちらの形でもなければ null（手動で作った Client）
     */
    public static function detectPurpose($clientId, $tenantName = null)
    {
        $clientId = trim((string) $clientId);
        $prefix = 'ec-' . $tenantName . '-';
        if ((string) $tenantName !== '' && strpos($clientId, $prefix) === 0) {
            $suffix = substr($clientId, strlen($prefix));
            if (preg_match('/\Afront-[0-9a-f]{32}\z/', $suffix)) {
                return SC_Helper_EcAuthLogin2::CLIENT_FRONT;
            }
            if (preg_match('/\A[0-9a-f]{32}\z/', $suffix)) {
                return SC_Helper_EcAuthLogin2::CLIENT_ADMIN;
            }
        }

        if (!preg_match('/\Aec-.+-[0-9a-f]{32}\z/', $clientId)) {
            return null;
        }

        return preg_match('/-front-[0-9a-f]{32}\z/', $clientId)
            ? SC_Helper_EcAuthLogin2::CLIENT_FRONT
            : SC_Helper_EcAuthLogin2::CLIENT_ADMIN;
    }

    /**
     * お客様用の Client が、管理者用と同じ接続先かを判定する。
     *
     * 保存する Base URL ではなく client-resolve の結果どうしを比べるのは、URL を手動指定
     * している環境では、保存する URL と解決結果が元々一致しないため。
     *
     * @param array $adminResolved 管理者用の SC_Helper_EcAuthLogin2::resolveClient() の結果
     * @param array $frontResolved お客様用の同じ結果
     * @param string $baseUrl 保存する Base URL（正規化済み）
     * @return string TENANT_* の定数
     */
    public static function checkTenant(array $adminResolved, array $frontResolved, $baseUrl)
    {
        if ($frontResolved['success']) {
            $expected = $adminResolved['success'] ? $adminResolved['base_url'] : $baseUrl;

            return self::sameUrl($expected, $frontResolved['base_url'])
                ? self::TENANT_MATCH
                : self::TENANT_MISMATCH;
        }

        // 管理者用は見つかるのにお客様用だけ存在しない場合に限り、入力の誤りと断定できる。
        if ($adminResolved['success'] && $frontResolved['status'] === 404) {
            return self::TENANT_NOT_FOUND;
        }

        return self::TENANT_UNVERIFIED;
    }

    private static function sameUrl($a, $b)
    {
        return rtrim(strtolower(trim($a)), '/') === rtrim(strtolower(trim($b)), '/');
    }
}
