<?php

/*
 * EcAuthLogin2 ヘルパークラス
 * Copyright (C) 2026 EcAuth
 *
 * This library is free software; you can redistribute it and/or
 * modify it under the terms of the GNU Lesser General Public
 * License as published by the Free Software Foundation; either
 * version 2.1 of the License, or (at your option) any later version.
 */

/**
 * EcAuthLogin2 共通ヘルパー
 *
 * - dtb_plugin.free_field1 に保存された設定の取得・保存
 * - B2C ソーシャルログイン用の認可 URL 生成・トークン交換・UserInfo 取得・JIT プロビジョニング
 * - B2B パスキー認証用の EcAuth API 呼び出し（authenticate-options/verify, register-options/verify, list/delete, token 交換）
 * - B2C パスキー（会員）用の EcAuth API 呼び出し。お客様用の Client を使う
 * - ClientResolveService 相当の Discovery 解決
 *
 * @package EcAuthLogin2
 */

// EC-CUBE 2 はプラグインのクラスを自動ロードしないため、依存クラスを明示的に読み込む。
// ユニットテストでは composer の classmap 経由で既にロード済みなので class_exists で分岐する。
if (!class_exists('SC_Helper_EcAuthLogin2_BaseUrl')) {
    require_once __DIR__ . '/SC_Helper_EcAuthLogin2_BaseUrl.php';
}
if (!class_exists('SC_Helper_EcAuthLogin2_FrontClient')) {
    require_once __DIR__ . '/SC_Helper_EcAuthLogin2_FrontClient.php';
}
if (!class_exists('SC_Helper_EcAuthLogin2_IdToken')) {
    require_once __DIR__ . '/SC_Helper_EcAuthLogin2_IdToken.php';
}
if (!class_exists('SC_Helper_EcAuthLogin2_Jwks')) {
    require_once __DIR__ . '/SC_Helper_EcAuthLogin2_Jwks.php';
}

class SC_Helper_EcAuthLogin2
{
    /** @var string プラグインコード */
    public const PLUGIN_CODE = 'EcAuthLogin2';

    /**
     * Client の用途: 管理画面のパスキー（B2B）
     *
     * 管理者用とお客様用は別の Client なので、トークン交換と ID トークンの検証では
     * 同じ用途を渡す。
     */
    public const CLIENT_ADMIN = 'admin';

    /** Client の用途: 会員のパスキー（B2C） */
    public const CLIENT_FRONT = 'front';

    /** @var int PKCE code_verifier の長さ */
    public const CODE_VERIFIER_LENGTH = 64;

    /** @var string Discovery エンドポイントのデフォルト Base URL */
    public const DEFAULT_DISCOVERY_URL = 'https://api.ec-auth.io';

    /** @var string Discovery のクライアント解決パス */
    public const CLIENT_RESOLVE_PATH = '/platform/v1/client-resolve';

    /**
     * 申込フォームのデフォルト URL
     *
     * Hugo 生成の実 URL に合わせて末尾スラッシュ付き（無いと 301 が挟まる）。
     *
     * @var string
     */
    public const DEFAULT_SIGNUP_URL = 'https://ec-auth.io/signup/';

    /** @var string マイページのデフォルト URL */
    public const DEFAULT_MYPAGE_URL = 'https://ec-auth.io/mypage/';

    /** @var string 導入ガイドのデフォルト URL */
    public const DEFAULT_GUIDE_URL = 'https://ec-auth.io/guide/';

    /**
     * register/options に渡す external_id の接頭辞
     *
     * 4 系プラグイン（EcAuthLogin43 / EcAuthLogin40）と共通。buildExternalId() を参照。
     *
     * @var string
     */
    public const EXTERNAL_ID_PREFIX = 'member:';

    /** @var int 接続を打ち切る秒数 */
    private $connectTimeout = 30;

    /** @var int 通信全体を打ち切る秒数 */
    private $requestTimeout = 30;

    /** @var array|null fixConfig() で読んだ設定 */
    private $fixedConfig;

    /**
     * EcAuth との通信を打ち切る時間を変える
     *
     * @param int $connect 接続までの秒数
     * @param int $request 通信全体の秒数
     */
    public function setTimeouts($connect, $request)
    {
        $this->connectTimeout = $connect;
        $this->requestTimeout = $request;
    }

    /**
     * プラグイン設定を取得
     *
     * @return array 設定配列（client_id, client_secret, ecauth_base_url, rp_id, ...）
     */
    public function getConfig()
    {
        if ($this->fixedConfig !== null) {
            return $this->fixedConfig;
        }
        $objQuery = SC_Query_Ex::getSingletonInstance();
        $plugin = $objQuery->getRow('*', 'dtb_plugin', 'plugin_code = ?', array(self::PLUGIN_CODE));

        return $this->decodeConfig($plugin);
    }

    /**
     * 今の設定を読み、このインスタンスでは次に呼ぶまでその値を使う。
     *
     * 確かめた Client と、API を呼ぶ Client が、間の設定変更で食い違わないようにする。
     *
     * @param SC_Query $objQuery force_run を立てたもの。読めなくても処理を止めない
     * @return bool 読めなければ false。前に読んだ値のままなので、使わずに中止する
     */
    public function fixConfig($objQuery)
    {
        $rows = $objQuery->getAll('SELECT free_field1 FROM dtb_plugin WHERE plugin_code = ?', array(self::PLUGIN_CODE));
        if (!is_array($rows)) {
            return false;
        }
        $this->fixedConfig = $this->decodeConfig($rows === array() ? array() : $rows[0]);

        return true;
    }

    /**
     * @param array|null $plugin dtb_plugin の行
     * @return array
     */
    private function decodeConfig($plugin)
    {
        if (empty($plugin['free_field1'])) {
            return array();
        }

        $config = json_decode($plugin['free_field1'], true);

        return is_array($config) ? $config : array();
    }

    /**
     * プラグイン設定を保存（既存設定にマージする）
     *
     * @param array $config 設定配列
     * @return bool
     */
    public function saveConfig($config)
    {
        $current = $this->getConfig();
        $merged = array_merge($current, $config);

        $objQuery = SC_Query_Ex::getSingletonInstance();
        $arrUpdate = array(
            'free_field1' => json_encode($merged, JSON_UNESCAPED_UNICODE),
            'update_date' => 'CURRENT_TIMESTAMP',
        );

        $objQuery->update('dtb_plugin', $arrUpdate, 'plugin_code = ?', array(self::PLUGIN_CODE));

        return true;
    }

    // ========================================================================
    // B2C ソーシャルログイン
    //
    // 注意: 本セクション (顧客向け OIDC フェデレーションログイン) は後続リリース
    // で正式提供予定であり、現時点では実運用での使用を想定していない。コードは
    // 実装済みでテスト目的では動作するが、本番環境向けの最終調整 (UI 文言・
    // 顧客プロビジョニング仕様・メール通知設計等) は次のフェーズで行う。
    // ========================================================================

    /**
     * 認可URLを生成
     *
     * @param string $redirectUri コールバックURL
     * @return array ['url', 'state', 'code_verifier']
     */
    public function getAuthorizationUrl($redirectUri)
    {
        $config = $this->getConfig();

        $state = $this->generateRandomString(32);
        $codeVerifier = $this->generateCodeVerifier();
        $codeChallenge = $this->generateCodeChallenge($codeVerifier);

        $_SESSION['ecauth_state'] = $state;
        $_SESSION['ecauth_code_verifier'] = $codeVerifier;

        $params = array(
            'response_type' => 'code',
            'client_id' => isset($config['client_id']) ? $config['client_id'] : '',
            'redirect_uri' => $redirectUri,
            'scope' => 'openid',
            'state' => $state,
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => 'S256',
        );

        if (!empty($config['provider_name'])) {
            $params['provider_name'] = $config['provider_name'];
        }

        $endpoint = isset($config['authorization_endpoint']) ? $config['authorization_endpoint'] : '';
        $url = $endpoint . '?' . http_build_query($params);

        return array(
            'url' => $url,
            'state' => $state,
            'code_verifier' => $codeVerifier,
        );
    }

    /**
     * 認可コードをトークンに交換（B2C: PKCE 経路）
     *
     * @param string $code
     * @param string $redirectUri
     * @param string $codeVerifier
     * @return array|false
     */
    public function exchangeCodeForTokens($code, $redirectUri, $codeVerifier)
    {
        $config = $this->getConfig();

        $params = array(
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $redirectUri,
            'client_id' => isset($config['client_id']) ? $config['client_id'] : '',
            'client_secret' => isset($config['client_secret']) ? $config['client_secret'] : '',
            'code_verifier' => $codeVerifier,
        );

        $endpoint = isset($config['token_endpoint'])
            ? $config['token_endpoint']
            : $this->buildEcAuthUrl('/v1/token');

        $response = $this->httpPostForm($endpoint, $params);
        if ($response === false) {
            return false;
        }

        $tokens = json_decode($response, true);
        if (!is_array($tokens) || isset($tokens['error'])) {
            $this->logSafely('Token exchange error', $tokens);

            return false;
        }

        return $tokens;
    }

    /**
     * UserInfo エンドポイントからユーザー情報を取得（subject のみ）
     *
     * @param string $accessToken
     * @return array|false
     */
    public function getUserInfo($accessToken)
    {
        $config = $this->getConfig();
        $endpoint = isset($config['userinfo_endpoint'])
            ? $config['userinfo_endpoint']
            : $this->buildEcAuthUrl('/v1/userinfo');

        $response = $this->httpGet($endpoint, array(
            'Authorization: Bearer ' . $accessToken,
        ));
        if ($response === false) {
            return false;
        }

        $userInfo = json_decode($response, true);
        if (!is_array($userInfo) || isset($userInfo['error'])) {
            return false;
        }

        return $userInfo;
    }

    /**
     * External UserInfo を取得
     *
     * @param string $accessToken
     * @param string $provider
     * @return array|false
     */
    public function getExternalUserInfo($accessToken, $provider)
    {
        $config = $this->getConfig();
        if (empty($config['external_userinfo_endpoint'])) {
            return false;
        }

        $url = $config['external_userinfo_endpoint'] . '?provider=' . urlencode($provider);
        $response = $this->httpGet($url, array(
            'Authorization: Bearer ' . $accessToken,
        ));
        if ($response === false) {
            return false;
        }

        $userInfo = json_decode($response, true);
        if (!is_array($userInfo) || isset($userInfo['error'])) {
            return false;
        }

        return $userInfo;
    }

    /**
     * 顧客を検索または作成（B2C JIT プロビジョニング）
     *
     * @param string $ecauthSubject
     * @param array $externalUserInfo
     * @return array|false
     */
    public function findOrCreateCustomer($ecauthSubject, $externalUserInfo = array())
    {
        $objQuery = SC_Query_Ex::getSingletonInstance();

        $customer = $objQuery->getRow(
            '*',
            'dtb_customer',
            'ecauth_subject = ? AND del_flg = 0',
            array($ecauthSubject)
        );

        if (!empty($customer)) {
            return $customer;
        }

        // ecauth_subject は一意なので、退会した会員に残っていると登録し直せない。
        $objQuery->update(
            'dtb_customer',
            array(),
            'ecauth_subject = ? AND del_flg = 1',
            array($ecauthSubject),
            array('ecauth_subject' => 'NULL')
        );

        $customerId = $objQuery->nextVal('dtb_customer_customer_id');

        $arrCustomer = array(
            'customer_id' => $customerId,
            'ecauth_subject' => $ecauthSubject,
            'status' => 2,
            'create_date' => 'CURRENT_TIMESTAMP',
            'update_date' => 'CURRENT_TIMESTAMP',
            'del_flg' => 0,
            'secret_key' => $this->generateRandomString(32),
            'point' => 0,
        );

        if (!empty($externalUserInfo['name'])) {
            $names = $this->splitName($externalUserInfo['name']);
            $arrCustomer['name01'] = $names['name01'];
            $arrCustomer['name02'] = $names['name02'];
        }
        if (!empty($externalUserInfo['email'])) {
            $arrCustomer['email'] = $externalUserInfo['email'];
        }

        if (empty($arrCustomer['name01'])) {
            $arrCustomer['name01'] = 'EcAuth';
        }
        if (empty($arrCustomer['name02'])) {
            $arrCustomer['name02'] = 'ユーザー';
        }
        if (empty($arrCustomer['email'])) {
            // 外部 IdP から email が来ない場合のフォールバック。
            // RFC 6761 で DNS 解決保証されない `.invalid` TLD を使い、
            // 誤って実メール送信したときに必ず NXDOMAIN で失敗するようにする
            // (本来この経路に流れるユーザーには別途 email 入力 UI を提供する想定)。
            $arrCustomer['email'] = 'ecauth_' . $customerId . '@example.invalid';
        }

        try {
            $objQuery->insert('dtb_customer', $arrCustomer);
        } catch (Exception $e) {
            // PII を漏らさないよう customer_id と例外型・メッセージのみログ出力する。
            // dtb_customer.email の UNIQUE 制約違反、DB 接続エラー、スキーマ不一致 等の
            // 切り分けに使う。
            GC_Utils_Ex::gfPrintLog(
                '[EcAuthLogin2] findOrCreateCustomer: dtb_customer insert failed: '
                . 'customer_id=' . $customerId
                . ' exception=' . get_class($e)
                . ' message=' . $e->getMessage()
            );

            return false;
        }

        return $objQuery->getRow(
            '*',
            'dtb_customer',
            'ecauth_subject = ? AND del_flg = 0',
            array($ecauthSubject)
        );
    }

    /**
     * 顧客としてログイン
     *
     * 注意: B2C OIDC フェデレーションは後続リリースで正式提供予定であり、
     * 現段階では実運用での使用を想定していない。
     *
     * @param array $customer
     * @return void
     */
    public function loginCustomer($customer)
    {
        $objCustomer = new SC_Customer_Ex();

        try {
            $objCustomer->setLogin($customer['email']);
        } catch (Exception $e) {
            $customerId = isset($customer['customer_id']) ? $customer['customer_id'] : 'unknown';
            GC_Utils_Ex::gfPrintLog(
                '[EcAuthLogin2] Customer login failed: customer_id=' . $customerId
                . ' exception=' . get_class($e)
                . ' message=' . $e->getMessage()
            );
        }

        if (function_exists('session_regenerate_id')) {
            session_regenerate_id(true);
        }
    }

    // ========================================================================
    // B2B パスキー
    // ========================================================================

    /**
     * RP ID を取得（設定 > リクエストホスト の優先順位）
     *
     * @return string
     */
    public function getRpId()
    {
        $config = $this->getConfig();
        if (!empty($config['rp_id'])) {
            return $config['rp_id'];
        }

        $host = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'localhost';
        // ポート部分は RP ID には含めない（WebAuthn 仕様）
        $host = preg_replace('/:\d+$/', '', $host);

        return $host;
    }

    /**
     * パスキー認証オプションを取得（client_id 認証のみ）
     *
     * @param string $rpId
     * @param string|null $b2bSubject
     * @return array ['status' => int, 'data' => array]
     */
    public function authenticateOptions($rpId, $b2bSubject = null)
    {
        $body = array(
            'client_id' => $this->getClientId(),
            'rp_id' => $rpId,
        );
        if ($b2bSubject !== null) {
            $body['b2b_subject'] = $b2bSubject;
        }

        return $this->callApi('POST', '/v1/b2b/passkey/authenticate/options', $body);
    }

    /**
     * パスキー認証を検証する
     *
     * @param string $sessionId
     * @param string $redirectUri
     * @param string|null $state
     * @param array $response WebAuthn assertion
     * @param string|null $codeChallenge PKCE (RFC 7636) の code_challenge。
     *                                   指定すると発行される認可コードに束縛され、
     *                                   トークン交換時に code_verifier が必須になる
     * @return array
     */
    public function authenticateVerify($sessionId, $redirectUri, $state, array $response, $codeChallenge = null)
    {
        $body = array(
            'session_id' => $sessionId,
            'client_id' => $this->getClientId(),
            'redirect_uri' => $redirectUri,
            'response' => $response,
        );
        if ($state !== null) {
            $body['state'] = $state;
        }
        if ($codeChallenge !== null) {
            $body['code_challenge'] = $codeChallenge;
            $body['code_challenge_method'] = 'S256';
        }

        return $this->callApi('POST', '/v1/b2b/passkey/authenticate/verify', $body);
    }

    /**
     * パスキー登録オプションを取得（client_id + client_secret）
     *
     * @param string $rpId
     * @param string $b2bSubject
     * @param string $externalId 発行元における不変キー（buildExternalId()）。EcAuth はハッシュ化して保持する
     * @param string|null $displayName
     * @param string|null $deviceName
     * @param string|null $userName WebAuthn の user.name（認証器に表示されるアカウント名）。省略時は EcAuth が external_id を使う
     * @return array
     */
    public function registerOptions($rpId, $b2bSubject, $externalId, $displayName = null, $deviceName = null, $userName = null)
    {
        $body = array(
            'client_id' => $this->getClientId(),
            'client_secret' => $this->getClientSecret(),
            'rp_id' => $rpId,
            'b2b_subject' => $b2bSubject,
            'external_id' => $externalId,
        );
        if ($userName !== null) {
            $body['user_name'] = $userName;
        }
        if ($displayName !== null) {
            $body['display_name'] = $displayName;
        }
        if ($deviceName !== null) {
            $body['device_name'] = $deviceName;
        }

        return $this->callApi('POST', '/v1/b2b/passkey/register/options', $body);
    }

    /**
     * パスキー登録検証
     *
     * @return array
     */
    public function registerVerify($sessionId, array $response, $deviceName = null)
    {
        $body = array(
            'session_id' => $sessionId,
            'client_id' => $this->getClientId(),
            'client_secret' => $this->getClientSecret(),
            'response' => $response,
        );
        if ($deviceName !== null) {
            $body['device_name'] = $deviceName;
        }

        return $this->callApi('POST', '/v1/b2b/passkey/register/verify', $body);
    }

    /**
     * パスキー一覧取得（Bearer Token 認証）
     */
    public function listPasskeys($accessToken)
    {
        return $this->callApi('GET', '/v1/b2b/passkey/list', null, array(
            'Authorization: Bearer ' . $accessToken,
        ));
    }

    /**
     * パスキー削除（Bearer Token 認証）
     */
    public function deletePasskey($accessToken, $credentialId)
    {
        return $this->callApi('DELETE', '/v1/b2b/passkey/' . urlencode($credentialId), null, array(
            'Authorization: Bearer ' . $accessToken,
        ));
    }

    /**
     * パスキー認証で得た認可コードをトークンに交換（client_secret 認証 + PKCE）
     *
     * @param string $purpose CLIENT_ADMIN / CLIENT_FRONT
     * @param string|null $codeVerifier PKCE (RFC 7636) の code_verifier。
     *                                  認証の検証で code_challenge を送った場合は必須
     * @return array
     */
    public function exchangePasskeyToken($purpose, $code, $redirectUri, $codeVerifier = null)
    {
        $endpoint = $this->buildEcAuthUrl('/v1/token');

        $params = array(
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $redirectUri,
            'client_id' => $this->getClientId($purpose),
            'client_secret' => $this->getClientSecret($purpose),
        );
        if ($codeVerifier !== null) {
            $params['code_verifier'] = $codeVerifier;
        }

        $response = $this->httpPostForm($endpoint, $params);
        if ($response === false) {
            return array('status' => 500, 'data' => array('error' => 'request_failed'));
        }

        $tokens = json_decode($response, true);
        if (!is_array($tokens)) {
            return array('status' => 502, 'data' => array('error' => 'invalid_response'));
        }

        $status = isset($tokens['error']) ? 400 : 200;

        return array('status' => $status, 'data' => $tokens);
    }

    /**
     * 設定画面に表示する申込 / マイページ / 導入ガイド導線の URL を返す
     *
     * 環境変数 ECAUTH_SIGNUP_URL / ECAUTH_MYPAGE_URL / ECAUTH_GUIDE_URL が設定されていれば
     * そちらを優先する（resolveClient() の ECAUTH_CLIENT_RESOLVE_URL と同じ解決順）。
     *
     * @return array{signup: string, mypage: string, guide: string}
     */
    public function getSignupUrls()
    {
        $signupUrl = getenv('ECAUTH_SIGNUP_URL');
        $mypageUrl = getenv('ECAUTH_MYPAGE_URL');
        $guideUrl = getenv('ECAUTH_GUIDE_URL');

        return array(
            'signup' => $signupUrl ? $signupUrl : self::DEFAULT_SIGNUP_URL,
            'mypage' => $mypageUrl ? $mypageUrl : self::DEFAULT_MYPAGE_URL,
            'guide' => $guideUrl ? $guideUrl : self::DEFAULT_GUIDE_URL,
        );
    }

    /**
     * Client ID から Base URL を解決する（Discovery）
     *
     * @return array{success: bool, status: int, base_url?: string, tenant_name?: string, error?: string}
     */
    public function resolveClient($clientId)
    {
        if ($clientId === '' || $clientId === null) {
            return array('success' => false, 'status' => 400, 'error' => 'client_id_empty');
        }

        $discoveryUrl = getenv('ECAUTH_CLIENT_RESOLVE_URL');
        if (!$discoveryUrl) {
            $discoveryUrl = self::DEFAULT_DISCOVERY_URL;
        }

        $url = rtrim($discoveryUrl, '/') . self::CLIENT_RESOLVE_PATH . '?' . http_build_query(array(
            'client_id' => $clientId,
        ));

        $statusCode = 0;
        $response = $this->httpRequest('GET', $url, array('Accept: application/json'), null, $statusCode);
        if ($response === false) {
            return array('success' => false, 'status' => 500, 'error' => 'request_failed');
        }
        // 一時的な障害や回数の制限を「存在しない Client ID」と扱わない
        if ($statusCode >= 400 && $statusCode !== 404) {
            return array('success' => false, 'status' => $statusCode, 'error' => 'request_failed');
        }

        $decoded = json_decode($response, true);
        if (!is_array($decoded)) {
            return array('success' => false, 'status' => 502, 'error' => 'invalid_response');
        }

        if (!empty($decoded['base_url'])) {
            return array(
                'success' => true,
                'status' => 200,
                'base_url' => rtrim($decoded['base_url'], '/'),
                'tenant_name' => isset($decoded['tenant_name']) ? $decoded['tenant_name'] : null,
            );
        }

        return array('success' => false, 'status' => 404, 'error' => 'not_found');
    }

    /**
     * dtb_member.ecauth_subject が未設定の管理者に UUID v4 を発番して保存する
     *
     * @param array $member dtb_member の行
     * @return string 確保された ecauth_subject
     */
    public function ensureB2BUser($member)
    {
        if (!empty($member['ecauth_subject'])) {
            return $member['ecauth_subject'];
        }

        $subject = $this->generateUuidV4();

        $objQuery = SC_Query_Ex::getSingletonInstance();
        $objQuery->update(
            'dtb_member',
            array(
                'ecauth_subject' => $subject,
                'update_date' => 'CURRENT_TIMESTAMP',
            ),
            'member_id = ?',
            array($member['member_id'])
        );

        return $subject;
    }

    /**
     * EcAuth の B2B パスキー登録（register/options）に渡す external_id を組み立てる。
     *
     * EcAuth は external_id の中身を解釈しない。発行元（client_id）ごとの名前空間の下で
     * ハッシュ化して保持し、同じ値が来れば同じ管理者として解決する。呼び出し側に要求されるのは
     * 不変性・一意性・再利用禁止の 3 点（EcAuthDocs#110）。
     *
     * 1.1.0 までは dtb_member.login_id を送っていたが、login_id は管理画面から変更できるため
     * 恒久的なキーにならない（変更すると EcAuth 側では別人になり、プラグイン再インストール時に
     * 既存の B2BUser へ戻る復旧経路が壊れる）。dtb_member.member_id は採番後に変わらず
     * 再利用もされないので、こちらを使う。
     *
     * 接頭辞 "member:" を付けるのは、旧バージョンが送った login_id のハッシュと衝突させないため。
     * EC-CUBE は数字のみの login_id を許すので、素の member_id を送ると「login_id = "7" の管理者」と
     * 「member_id = 7 の管理者」が EcAuth 上で同一の値になり、登録が 409 で弾かれたり、
     * 再インストール後に別人へ解決されたりする。
     *
     * 4 系プラグイン（EcAuthLogin43 / EcAuthLogin40 の Service/B2BExternalId）も同じ形式。
     * 形式を変えると EcAuth に保持済みの identity と一致しなくなり、再び移行が必要になる。
     *
     * 認証器に表示されるアカウント名はここでは扱わない。register/options の user_name に
     * login_id を別途渡す（EcAuth#544）。
     *
     * @param int|string $memberId dtb_member.member_id（SC_Query は文字列で返すことがある）
     * @return string
     * @throws InvalidArgumentException 正の整数でない場合
     */
    public static function buildExternalId($memberId)
    {
        if (!is_numeric($memberId) || (int) $memberId <= 0 || (string) (int) $memberId !== (string) $memberId) {
            throw new InvalidArgumentException('member_id must be a positive integer.');
        }

        return self::EXTERNAL_ID_PREFIX.(int) $memberId;
    }

    /**
     * 保存によって接続先の client_id が実質的に変わるかを判定する。
     *
     * 設定画面はこの判定を 3 つの用途に使う。
     *  1. ecauth_subject を一括クリアするか（#18）
     *  2. 新しい接続先の Client Secret の入力を必須にするか
     *  3. 事前入力のままの Base URL を捨てて再解決するか
     *
     * - 初回登録（保存前の値が無い）では false。まだどのテナントにも
     *   subject を登録しておらず、Secret も Base URL も新規入力のため。
     * - 前後で同じなら false。設定画面は client_id 以外の項目だけを変えて
     *   保存されることの方が多く、ここで true になると全管理者のパスキーを
     *   巻き添えにする。
     * - 前後の空白差だけの違いも false。保存側は trim 済みの値を渡すが、
     *   旧値は trim せず保存された可能性があるため、ここでも両方 trim する。
     *
     * @param string|null $previousClientId 保存前の client_id
     * @param string|null $newClientId 保存する client_id
     * @return bool
     */
    public static function hasClientIdChanged($previousClientId, $newClientId)
    {
        $previous = trim((string) $previousClientId);
        $new = trim((string) $newClientId);

        if ($previous === '') {
            return false;
        }

        return $previous !== $new;
    }

    /**
     * 設定画面の Base URL 欄の入力値を捨てて、client_id から解決し直すべきかを判定する。
     *
     * 設定画面は Base URL 欄に保存済みの値を事前入力する。そのため Client ID だけを
     * 別の接続先のものに書き換えて保存すると、欄には前の接続先の URL が残ったまま
     * 送信され、「入力があった」と見なされて再解決されない。結果として
     * 「新しい client_id + 前の接続先の Base URL」が保存され、API 呼び出しが
     * 前のテナントへ飛び続ける。
     *
     * 入力値が保存済みの値と同一なら「入力した」のではなく「事前入力を触っていない」
     * と解釈して捨てる。管理者が明示的に別の値を打った場合はその値を尊重する。
     *
     * @param bool $clientIdChanged hasClientIdChanged() の結果
     * @param string|null $inputBaseUrl フォームから送られてきた Base URL
     * @param string|null $savedBaseUrl 保存済みの Base URL
     * @return bool true なら入力値を採用せず client_id から解決し直す
     */
    public static function shouldDiscardBaseUrlInput($clientIdChanged, $inputBaseUrl, $savedBaseUrl)
    {
        if (!$clientIdChanged) {
            return false;
        }

        $input = trim((string) $inputBaseUrl);
        if ($input === '') {
            // もともと未入力。呼び出し側が従来どおり解決するので捨てるものが無い。
            return false;
        }

        return $input === trim((string) $savedBaseUrl);
    }

    /**
     * dtb_member.ecauth_subject を一括クリアする。
     *
     * 接続先テナント（client_id）を変更したときに使う。ecauth_subject は
     * EcAuth 側の B2BUser.Subject と 1:1 で、EcAuth では Subject が
     * Organization をまたいでグローバル一意なため、古いテナントで発番した
     * subject を新しいテナントに登録しようとすると一意制約に阻まれ、
     * register/options が必ず 400 になる（EcAuth/ec-cube2-ecauth#18）。
     * クリアすれば次回登録時に新しい UUID が発番され、正常に登録できる。
     *
     * 対象は dtb_member（B2B パスキー）のみ。会員はお客様用の Client に紐づくので、
     * そちらを変えたときに clearCustomerEcauthSubjects() で外す。
     *
     * @param SC_Query_Ex|null $objQuery 省略時はシングルトンを使う（テスト用の注入口）
     * @return int クリアした件数
     */
    public function clearMemberEcauthSubjects($objQuery = null)
    {
        if ($objQuery === null) {
            $objQuery = SC_Query_Ex::getSingletonInstance();
        }
        $count = (int) $objQuery->count('dtb_member', 'ecauth_subject IS NOT NULL');
        if ($count === 0) {
            return 0;
        }

        // NULL は $arrRawSql で渡す。$arrVal に null を入れると SC_Query::update() の
        // strcasecmp('Now()', $val) に null が渡り、PHP 8.1 以降で Deprecated になる。
        $objQuery->update(
            'dtb_member',
            array('update_date' => 'CURRENT_TIMESTAMP'),
            'ecauth_subject IS NOT NULL',
            array(),
            array('ecauth_subject' => 'NULL')
        );

        return $count;
    }

    /**
     * dtb_customer.ecauth_subject を一括クリアする。お客様用の Client を別のものに変えたときに使う。
     *
     * 会員は件数が多いので 1 回の UPDATE で行う。会員情報そのものは変わらないので、
     * 管理者と違って update_date は動かさない。
     *
     * @param SC_Query_Ex|null $objQuery 省略時はシングルトンを使う（テスト用の注入口）
     * @return int クリアした件数
     */
    public function clearCustomerEcauthSubjects($objQuery = null)
    {
        if ($objQuery === null) {
            $objQuery = SC_Query_Ex::getSingletonInstance();
        }
        $count = (int) $objQuery->count('dtb_customer', 'ecauth_subject IS NOT NULL');
        if ($count > 0) {
            $objQuery->update(
                'dtb_customer',
                array(),
                'ecauth_subject IS NOT NULL',
                array(),
                array('ecauth_subject' => 'NULL')
            );
        }

        return $count;
    }

    /**
     * EcAuth /register/options が返す user.id (base64url) を Member.ecauth_subject と
     * 突き合わせ、異なっていれば EcAuth 側の値で上書きする。
     * 詳細は ec-cube4-ecauth の PasskeyAuthService::reconcileEcauthSubjectFromOptions を参照。
     *
     * @param array $member dtb_member 行
     * @param array $options EcAuth が返した options
     * @return string 確定した ecauth_subject
     */
    public function reconcileEcauthSubjectFromOptions($member, array $options)
    {
        $current = isset($member['ecauth_subject']) ? $member['ecauth_subject'] : null;

        if (!isset($options['user']['id']) || !is_string($options['user']['id'])) {
            return $current;
        }
        $resolved = $this->base64UrlDecode($options['user']['id']);
        if ($resolved === null || $resolved === '') {
            return $current;
        }
        if (!preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/i', $resolved)) {
            return $current;
        }
        if ($current === $resolved) {
            return $current;
        }

        $objQuery = SC_Query_Ex::getSingletonInstance();
        $objQuery->update(
            'dtb_member',
            array(
                'ecauth_subject' => $resolved,
                'update_date' => 'CURRENT_TIMESTAMP',
            ),
            'member_id = ?',
            array($member['member_id'])
        );

        return $resolved;
    }

    /**
     * id_token (JWT) を検証し、sub を取り出す。
     *
     * sub はこの後 dtb_member の引き当てと管理者セッション確立に直結するため、
     * 署名・iss・aud・exp をすべて検証してからでなければ採用してはいけない
     * （EcAuthDocs #101）。
     *
     * 以前は OIDC Core 3.1.3.7.6 の "back-channel direct communication via TLS"
     * 例外を根拠に署名検証を省いていたが、その例外は「トークンエンドポイントが
     * 信頼できる」ことが前提であり、Base URL が無検証で採用される限り成立しない。
     * Base URL の許可リストと署名検証は対で機能する。
     *
     * @param string $purpose トークンを取得した Client の用途（CLIENT_ADMIN / CLIENT_FRONT）
     * @param string $idToken
     * @return string|null 検証に成功した場合の sub、失敗時は null
     */
    public function extractSubFromIdToken($purpose, $idToken)
    {
        $baseUrl = $this->getEcAuthBaseUrl();
        if ($baseUrl === '') {
            // 未設定・許可外のいずれか。詳細は getEcAuthBaseUrl() 側のログを見る。
            $this->logSafely('EcAuth Base URL is unavailable; refusing to verify ID token', array());

            return null;
        }

        $payload = $this->createIdTokenVerifier($baseUrl)->verify($idToken, $baseUrl, $this->getClientId($purpose));
        if ($payload === null) {
            return null;
        }

        return (string) $payload['sub'];
    }

    /**
     * id_token 検証器を組み立てる。
     *
     * JWKS の取得は curl / ファイルキャッシュに依存するため、ここで結線して
     * 検証ロジック本体 (SC_Helper_EcAuthLogin2_IdToken) は I/O から切り離しておく。
     *
     * @param string $baseUrl 許可リストを通過済みの Base URL
     * @return SC_Helper_EcAuthLogin2_IdToken
     */
    protected function createIdTokenVerifier($baseUrl)
    {
        $self = $this;
        $jwksHelper = new SC_Helper_EcAuthLogin2_Jwks(
            function ($url) use ($self) {
                return $self->fetchPublicJson($url);
            },
            null,
            function ($message, $context) use ($self) {
                $self->logPublic($message, $context);
            }
        );

        return new SC_Helper_EcAuthLogin2_IdToken(
            function ($forceRefresh) use ($jwksHelper, $baseUrl) {
                return $jwksHelper->getJwks($baseUrl, $forceRefresh);
            },
            function ($message, $context) use ($self) {
                $self->logPublic($message, $context);
            }
        );
    }

    /**
     * 認証不要の JSON エンドポイントを GET する（JWKS 取得用）。
     *
     * SC_Helper_EcAuthLogin2_Jwks から callable 経由で呼ばれるため public にしている。
     * 直接呼び出すことは想定していない。
     *
     * @param string $url
     * @return array{status: int, body: string|false}
     */
    public function fetchPublicJson($url)
    {
        $statusCode = 0;
        $body = $this->httpRequest('GET', $url, array('Accept: application/json'), null, $statusCode);

        return array('status' => $statusCode, 'body' => $body);
    }

    /**
     * ログ出力を callable 経由で使えるようにするためのラッパー。
     *
     * @param string $message
     * @return void
     */
    public function logPublic($message, array $context)
    {
        $this->logSafely($message, $context);
    }

    /**
     * State パラメータを検証
     */
    public function validateState($state)
    {
        if (empty($_SESSION['ecauth_state'])) {
            return false;
        }
        $valid = hash_equals($_SESSION['ecauth_state'], $state);
        unset($_SESSION['ecauth_state']);

        return $valid;
    }

    /**
     * Code Verifier をセッションから取得して削除
     */
    public function getAndClearCodeVerifier()
    {
        if (empty($_SESSION['ecauth_code_verifier'])) {
            return null;
        }
        $codeVerifier = $_SESSION['ecauth_code_verifier'];
        unset($_SESSION['ecauth_code_verifier']);

        return $codeVerifier;
    }

    /**
     * B2B: Code Verifier を生成してセッションに保存し、Code Challenge を返す。
     *
     * verifier はブラウザを一度も経由せず、コールバック時に PHP 側で
     * トークン交換に使う。セッションキーは B2C 経路（ecauth_code_verifier）と
     * 分離し、両フローが並行しても衝突しないようにする。
     *
     * @return string Code Challenge (S256)
     */
    public function beginB2BPkce()
    {
        $codeVerifier = $this->generateCodeVerifier();
        $_SESSION['ecauth_b2b_code_verifier'] = $codeVerifier;

        return $this->generateCodeChallenge($codeVerifier);
    }

    /**
     * B2B: Code Verifier をセッションから取得して削除
     *
     * @return string|null
     */
    public function getAndClearB2BCodeVerifier()
    {
        if (empty($_SESSION['ecauth_b2b_code_verifier'])) {
            return null;
        }
        $codeVerifier = $_SESSION['ecauth_b2b_code_verifier'];
        unset($_SESSION['ecauth_b2b_code_verifier']);

        return $codeVerifier;
    }

    // ========================================================================
    // B2C パスキー（会員）
    //
    // customer_id は EC-CUBE の会員 ID。EcAuth は文字列で受け取る。
    // ========================================================================

    /**
     * 会員のパスキーの登録オプションを取得する
     *
     * @param string $rpId
     * @param int|string $customerId
     * @param string $email
     * @param bool $emailVerified 会員が確認メールのリンクを開いて、このメールアドレスを確認済みのときだけ
     *                            true。true にすると EcAuth が同じメールアドレスの確認済みユーザーに統合する
     * @param string|null $displayName
     * @return array ['status' => int, 'data' => array]
     */
    public function customerRegisterOptions($rpId, $customerId, $email, $emailVerified, $displayName = null)
    {
        $body = array(
            'rp_id' => $rpId,
            'customer_id' => (string) $customerId,
            'email' => $email,
            'email_verified' => $emailVerified,
        );
        if ($displayName !== null) {
            $body['display_name'] = $displayName;
        }

        return $this->postAsFront('/v1/b2c/passkey/register/options', $body, true);
    }

    /**
     * 会員のパスキーの登録を完了する。成功時の data.subject を dtb_customer.ecauth_subject に保存する
     *
     * @param string $sessionId
     * @param array $response WebAuthn attestation response
     * @param string|null $deviceName
     * @return array ['status' => int, 'data' => array]
     */
    public function customerRegisterVerify($sessionId, array $response, $deviceName = null)
    {
        $body = array(
            'session_id' => $sessionId,
            'response' => $response,
        );
        if ($deviceName !== null) {
            $body['device_name'] = $deviceName;
        }

        return $this->postAsFront('/v1/b2c/passkey/register/verify', $body, true);
    }

    /**
     * 会員のパスキー認証のオプションを取得する
     *
     * @param string $rpId
     * @return array ['status' => int, 'data' => array]
     */
    public function customerAuthenticateOptions($rpId)
    {
        return $this->postAsFront('/v1/b2c/passkey/authenticate/options', array('rp_id' => $rpId), false);
    }

    /**
     * 会員のパスキー認証を検証する
     *
     * @param string $sessionId
     * @param string $redirectUri
     * @param string $state
     * @param array $response WebAuthn assertion response
     * @param string $codeChallenge PKCE (RFC 7636) の code_challenge
     * @return array ['status' => int, 'data' => array]
     */
    public function customerAuthenticateVerify($sessionId, $redirectUri, $state, array $response, $codeChallenge)
    {
        return $this->postAsFront('/v1/b2c/passkey/authenticate/verify', array(
            'session_id' => $sessionId,
            'redirect_uri' => $redirectUri,
            'state' => $state,
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => 'S256',
            'response' => $response,
        ), false);
    }

    /**
     * 会員の登録済みパスキーの一覧を取得する
     *
     * @param int|string $customerId
     * @return array ['status' => int, 'data' => array]
     */
    public function customerListPasskeys($customerId)
    {
        return $this->postAsFront('/v1/b2c/passkey/list', array('customer_id' => (string) $customerId), true);
    }

    /**
     * 会員のパスキーを削除する
     *
     * @param int|string $customerId
     * @param string $credentialId
     * @return array ['status' => int, 'data' => array]
     */
    public function customerDeletePasskey($customerId, $credentialId)
    {
        return $this->postAsFront('/v1/b2c/passkey/delete', array(
            'customer_id' => (string) $customerId,
            'credential_id' => $credentialId,
        ), true);
    }

    /**
     * 会員のメールアドレスの変更を EcAuth に反映する。変更後は未確認として扱われる
     *
     * @param int|string $customerId
     * @param string $email
     * @return array ['status' => int, 'data' => array]
     */
    public function customerChangeEmail($customerId, $email)
    {
        return $this->postAsFront('/v1/b2c/users/email', array(
            'customer_id' => (string) $customerId,
            'email' => $email,
        ), true);
    }

    /**
     * 退会した会員のデータを EcAuth から消す。何度呼んでも成功する
     *
     * @param int|string $customerId
     * @return array ['status' => int, 'data' => array]
     */
    public function customerDelete($customerId)
    {
        return $this->postAsFront('/v1/b2c/users/delete', array('customer_id' => (string) $customerId), true);
    }

    /**
     * お客様用の Client で POST する
     *
     * @param string $path
     * @param bool $withSecret
     * @return array ['status' => int, 'data' => array]
     */
    private function postAsFront($path, array $body, $withSecret)
    {
        $clientId = $this->getClientId(self::CLIENT_FRONT);
        if ($clientId === '') {
            return array('status' => 500, 'data' => array('error' => 'front_client_not_configured'));
        }

        $body['client_id'] = $clientId;
        if ($withSecret) {
            $body['client_secret'] = $this->getClientSecret(self::CLIENT_FRONT);
        }

        return $this->callApi('POST', $path, $body);
    }

    // ========================================================================
    // Internal: HTTP, Crypto, Helpers
    // ========================================================================

    private function getClientId($purpose = self::CLIENT_ADMIN)
    {
        return $this->getClientSetting($purpose, 'client_id');
    }

    private function getClientSecret($purpose = self::CLIENT_ADMIN)
    {
        return $this->getClientSetting($purpose, 'client_secret');
    }

    /**
     * @param string $purpose CLIENT_ADMIN / CLIENT_FRONT
     * @param string $name client_id / client_secret
     * @return string
     */
    private function getClientSetting($purpose, $name)
    {
        $key = $purpose === self::CLIENT_FRONT ? 'front_' . $name : $name;
        $config = $this->getConfig();

        return isset($config[$key]) ? (string) $config[$key] : '';
    }

    /**
     * 許可リストを通った Base URL のみを返す。許可されない場合は空文字を返し、
     * 呼び出し側でリクエストを中止させる。
     *
     * 設定画面での保存時にも検証しているが、DB を直接書き換えられた場合や
     * 許可リストを狭めた後に古い値が残っている場合に備え、実行時にも再検証する
     * （EcAuthDocs #101）。
     *
     * @return string
     */
    private function getEcAuthBaseUrl()
    {
        $config = $this->getConfig();

        // 未設定（プラグイン導入直後）と「設定されているが許可されていない」は
        // 運用上まったく別の事象なので、前者をここで警告にしない。
        $configured = isset($config['ecauth_base_url']) ? trim((string) $config['ecauth_base_url']) : '';
        if ($configured === '') {
            return '';
        }

        $validator = new SC_Helper_EcAuthLogin2_BaseUrl();
        $baseUrl = $validator->normalize($configured);
        if ($baseUrl === null) {
            $this->logSafely('EcAuth Base URL is not allowed', array());

            return '';
        }

        return $baseUrl;
    }

    private function buildEcAuthUrl($path)
    {
        return $this->getEcAuthBaseUrl() . $path;
    }

    /**
     * EcAuth API 呼び出し共通処理
     *
     * @param string $method
     * @param string $path
     * @param array|null $body
     * @return array{status: int, data: array}
     */
    private function callApi($method, $path, $body, array $extraHeaders = array())
    {
        $baseUrl = $this->getEcAuthBaseUrl();
        if ($baseUrl === '') {
            return array('status' => 500, 'data' => array('error' => 'ecauth_base_url_not_configured'));
        }
        $url = $baseUrl . $path;

        $headers = array_merge(array('Accept: application/json'), $extraHeaders);
        $payload = null;
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            $payload = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        $response = $this->httpRequest($method, $url, $headers, $payload, $statusCode);
        if ($response === false) {
            return array('status' => $statusCode > 0 ? $statusCode : 500, 'data' => array('error' => 'request_failed'));
        }

        $decoded = json_decode($response, true);
        $data = is_array($decoded) ? $decoded : array();

        if ($statusCode >= 400) {
            $this->logSafely('EcAuth API error path=' . $path . ' status=' . $statusCode, $data);
        }

        return array('status' => $statusCode, 'data' => $data);
    }

    /**
     * @param int $statusCode out
     * @return string|false
     */
    protected function httpRequest($method, $url, array $headers, $body, &$statusCode)
    {
        $ch = curl_init();

        curl_setopt_array($ch, array(
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeout,
            CURLOPT_TIMEOUT => $this->requestTimeout,
        ));
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }

        $response = curl_exec($ch);
        $err = curl_error($ch);
        $statusCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($err !== '' && $err !== '0') {
            GC_Utils_Ex::gfPrintLog('[EcAuthLogin2] curl error: ' . $err);

            return false;
        }

        return $response;
    }

    /**
     * application/x-www-form-urlencoded で POST
     *
     * @return string|false
     */
    private function httpPostForm($url, array $params)
    {
        $statusCode = 0;

        return $this->httpRequest('POST', $url, array(
            'Content-Type: application/x-www-form-urlencoded',
            'Accept: application/json',
        ), http_build_query($params), $statusCode);
    }

    /**
     * GET（任意ヘッダ）
     *
     * @return string|false
     */
    private function httpGet($url, array $headers)
    {
        $statusCode = 0;
        $headers = array_merge(array('Accept: application/json'), $headers);

        return $this->httpRequest('GET', $url, $headers, null, $statusCode);
    }

    /**
     * PKCE の組を作る。セッションには保存しない
     *
     * @return array{verifier: string, challenge: string}
     */
    public function createPkcePair()
    {
        $verifier = $this->generateCodeVerifier();

        return array('verifier' => $verifier, 'challenge' => $this->generateCodeChallenge($verifier));
    }

    /**
     * パスキーの一覧に出す端末の名前を User-Agent から決める。
     *
     * @param string|null $userAgent
     * @return string
     */
    public static function resolveDeviceName($userAgent)
    {
        if ($userAgent === null || $userAgent === '') {
            return 'Unknown device';
        }

        $browser = 'Browser';
        if (strpos($userAgent, 'Edg/') !== false || strpos($userAgent, 'Edge/') !== false) {
            $browser = 'Edge';
        } elseif (strpos($userAgent, 'OPR/') !== false || strpos($userAgent, 'Opera') !== false) {
            $browser = 'Opera';
        } elseif (strpos($userAgent, 'Firefox/') !== false) {
            $browser = 'Firefox';
        } elseif (strpos($userAgent, 'Chrome/') !== false) {
            $browser = 'Chrome';
        } elseif (strpos($userAgent, 'Safari/') !== false) {
            $browser = 'Safari';
        }

        $os = 'Unknown OS';
        if (strpos($userAgent, 'iPhone') !== false) {
            $os = 'iOS';
        } elseif (strpos($userAgent, 'iPad') !== false) {
            $os = 'iPadOS';
        } elseif (strpos($userAgent, 'Android') !== false) {
            $os = 'Android';
        } elseif (strpos($userAgent, 'Windows') !== false) {
            $os = 'Windows';
        } elseif (strpos($userAgent, 'Mac OS X') !== false || strpos($userAgent, 'Macintosh') !== false) {
            $os = 'macOS';
        } elseif (strpos($userAgent, 'Linux') !== false) {
            $os = 'Linux';
        }

        return $browser . ' on ' . $os;
    }

    private function generateCodeVerifier()
    {
        return $this->generateRandomString(self::CODE_VERIFIER_LENGTH);
    }

    private function generateCodeChallenge($codeVerifier)
    {
        return $this->base64UrlEncode(hash('sha256', $codeVerifier, true));
    }

    private function generateRandomString($length)
    {
        $characters = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-._~';
        $charactersLength = strlen($characters);
        $randomString = '';

        if (function_exists('random_bytes')) {
            $bytes = random_bytes($length);
            for ($i = 0; $i < $length; $i++) {
                $randomString .= $characters[ord($bytes[$i]) % $charactersLength];
            }

            return $randomString;
        }
        if (function_exists('openssl_random_pseudo_bytes')) {
            $bytes = openssl_random_pseudo_bytes($length);
            for ($i = 0; $i < $length; $i++) {
                $randomString .= $characters[ord($bytes[$i]) % $charactersLength];
            }

            return $randomString;
        }
        for ($i = 0; $i < $length; $i++) {
            $randomString .= $characters[mt_rand(0, $charactersLength - 1)];
        }

        return $randomString;
    }

    private function generateUuidV4()
    {
        // generateRandomString と揃えた三段階フォールバック。
        // mt_rand 経路は暗号学的には弱いが UUID v4 フォーマット要件は満たす。
        if (function_exists('random_bytes')) {
            $data = random_bytes(16);
        } elseif (function_exists('openssl_random_pseudo_bytes')) {
            $data = openssl_random_pseudo_bytes(16);
        } else {
            $data = '';
            for ($i = 0; $i < 16; $i++) {
                $data .= chr(mt_rand(0, 255));
            }
        }
        $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
        $data[8] = chr(ord($data[8]) & 0x3f | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }

    private function base64UrlEncode($data)
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    /**
     * @return string|null
     */
    private function base64UrlDecode($input)
    {
        $remainder = strlen($input) % 4;
        if ($remainder !== 0) {
            $input .= str_repeat('=', 4 - $remainder);
        }
        $decoded = base64_decode(strtr($input, '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }

    private function splitName($name)
    {
        $parts = preg_split('/\s+/', trim($name), 2);

        return array(
            'name01' => isset($parts[0]) ? $parts[0] : '',
            'name02' => isset($parts[1]) ? $parts[1] : '',
        );
    }

    /**
     * 機密フィールドをマスクしてログ出力
     *
     * @param string $message
     * @param mixed $context
     */
    protected function logSafely($message, $context)
    {
        if (is_array($context)) {
            foreach (array('access_token', 'id_token', 'refresh_token', 'client_secret') as $key) {
                if (isset($context[$key])) {
                    $context[$key] = '[REDACTED]';
                }
            }
        }
        GC_Utils_Ex::gfPrintLog('[EcAuthLogin2] ' . $message . ' ' . json_encode($context));
    }
}
