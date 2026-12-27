<?php

/*
 * EcAuthLogin2 会員のパスキー
 * Copyright (C) 2026 EcAuth
 *
 * This library is free software; you can redistribute it and/or
 * modify it under the terms of the GNU Lesser General Public
 * License as published by the Free Software Foundation; either
 * version 2.1 of the License, or (at your option) any later version.
 */

if (!class_exists('SC_Helper_EcAuthLogin2')) {
    require_once __DIR__ . '/SC_Helper_EcAuthLogin2.php';
}

/**
 * 会員のパスキー（お客様用の Client）によるログイン・本人確認・登録・一覧・削除。
 *
 * 規則は EC-CUBE 4 系プラグインの CustomerPasskeyService と揃える。
 *
 * HTTP の応答に使う結果は ['status' => int, 'body' => array] で返す。error の値は、EcAuth が
 * 返したものをそのまま渡す。auth-js を使う画面が unknown_credential を見分けて、端末に
 * 残ったパスキーを片付けるため。
 */
class SC_Helper_EcAuthLogin2_CustomerPasskey
{
    /** ログイン画面（マイページ） */
    public const SCREEN_MYPAGE = 'mypage';

    /** 購入手続き中のログイン画面 */
    public const SCREEN_SHOPPING = 'shopping';

    /** 本人確認をしてから、パスキーを作れる時間（秒） */
    public const GRANT_LIFETIME = 600;

    private const SESSION_LOGIN = 'ecauth_customer_login_ceremony';
    private const SESSION_CALLBACK = 'ecauth_customer_login_callback';
    private const SESSION_REAUTH = 'ecauth_customer_reauth_ceremony';
    private const SESSION_REGISTER = 'ecauth_customer_register_ceremony';
    private const SESSION_GRANT = 'ecauth_customer_passkey_grant';

    /** @var SC_Helper_EcAuthLogin2 */
    private $objHelper;

    /** @var SC_Query|null */
    private $objQuery;

    /**
     * @param SC_Helper_EcAuthLogin2|null $objHelper
     * @param SC_Query|null $objQuery 省略時はシングルトンを使う（テスト用の注入口）
     */
    public function __construct($objHelper = null, $objQuery = null)
    {
        $this->objHelper = $objHelper === null ? new SC_Helper_EcAuthLogin2() : $objHelper;
        $this->objQuery = $objQuery;
    }

    /**
     * お客様用の接続設定が済んでいるか。済むまでは店舗の画面に何も出さない。
     *
     * @return bool
     */
    public function isAvailable()
    {
        $config = $this->objHelper->getConfig();

        return !empty($config['ecauth_base_url'])
            && !empty($config['front_client_id'])
            && !empty($config['front_client_secret']);
    }

    // ------------------------------------------------------------------
    // ログイン
    // ------------------------------------------------------------------

    /**
     * @param string $rpId
     * @param mixed $screen ブラウザから受け取った画面の名前。知らない値はマイページとして扱う
     * @return array{status: int, body: array}
     */
    public function beginLogin($rpId, $screen)
    {
        $ceremony = $this->startCeremony($this->objHelper->customerAuthenticateOptions($rpId));
        if ($ceremony['session_id'] !== null) {
            $_SESSION[self::SESSION_LOGIN] = array(
                'session_id' => $ceremony['session_id'],
                'screen' => $screen === self::SCREEN_SHOPPING ? self::SCREEN_SHOPPING : self::SCREEN_MYPAGE,
            );
        }

        return $ceremony['result'];
    }

    /**
     * パスキーを検証し、コールバックの URL を返す。
     *
     * @param array $response WebAuthn assertion response
     * @param string $redirectUri
     * @return array{status: int, body: array}
     */
    public function verifyLogin(array $response, $redirectUri)
    {
        $ceremony = $this->takeSession(self::SESSION_LOGIN);
        if ($ceremony === null) {
            return $this->error(400, 'session_expired');
        }

        $state = bin2hex(random_bytes(32));
        $pkce = $this->objHelper->createPkcePair();
        $result = $this->verifyAssertion($ceremony['session_id'], $response, $redirectUri, $state, $pkce['challenge']);
        if ($result['status'] !== 200) {
            return $this->failure($result);
        }
        $_SESSION[self::SESSION_CALLBACK] = array(
            'state' => $state,
            'code_verifier' => $pkce['verifier'],
            'screen' => $ceremony['screen'],
        );

        return array('status' => 200, 'body' => array('redirect_url' => $result['data']['redirect_url']));
    }

    /**
     * コールバックの state が会員のログインのものなら、その途中経過を返す。1 回だけ取り出せる。
     *
     * コールバックの URL は管理者用と共通なので、state がここに保存した値と一致するかで見分ける。
     *
     * @param mixed $state
     * @return array{state: string, code_verifier: string, screen: string}|null
     */
    public function takeCallback($state)
    {
        $callback = isset($_SESSION[self::SESSION_CALLBACK]) ? $_SESSION[self::SESSION_CALLBACK] : null;
        if (!is_string($state) || $state === '' || !is_array($callback) || !hash_equals($callback['state'], $state)) {
            return null;
        }
        unset($_SESSION[self::SESSION_CALLBACK]);

        return $callback;
    }

    /**
     * 認可コードを検証し、ログインさせる会員を返す。
     *
     * @param string $code
     * @param string $redirectUri
     * @param string $codeVerifier
     * @return array|null dtb_customer の行
     */
    public function resolveCustomer($code, $redirectUri, $codeVerifier)
    {
        $subject = $this->exchangeForSubject($code, $redirectUri, $codeVerifier);
        if ($subject === null) {
            return null;
        }

        // 一意な索引があるので 2 件以上は起こらない見込みだが、重複が残ったまま更新した環境では
        // 一意にできていないことがある。他人のセッションを張らないよう、1 件に決まらなければ拒否する。
        $customers = $this->query()->select('*', 'dtb_customer', 'ecauth_subject = ?', array($subject));
        if (count($customers) !== 1 || !$this->isRegular($customers[0])) {
            $this->log('No active customer for ecauth_subject: count=' . count($customers));

            return null;
        }

        return $customers[0];
    }

    /**
     * 会員としてログインさせる。
     *
     * SC_Customer::setLogin() はメールアドレスで会員を引き、携帯メールアドレスにも一致するので、
     * 別の会員になり得る。確かめた会員の行をそのまま渡す。
     *
     * @param array $customer dtb_customer の行
     * @return void
     */
    public function login(array $customer)
    {
        $objCustomer = new SC_Customer_Ex();
        $objCustomer->customer_data = $customer;
        $objCustomer->startSession();
        // Session Fixation 対策。本体の SC_Customer::doLogin() と同じ順序
        SC_Session_Ex::regenerateSID();
    }

    // ------------------------------------------------------------------
    // 本人確認
    // ------------------------------------------------------------------

    /**
     * ログイン中の会員。パスキーを扱ってよい本会員でなければ null
     *
     * @return array|null dtb_customer の行
     */
    public function getLoggedInCustomer()
    {
        $objCustomer = new SC_Customer_Ex();
        if (!$objCustomer->isLoginSuccess(true)) {
            return null;
        }
        $customer = $this->query()->getRow(
            '*',
            'dtb_customer',
            'customer_id = ?',
            array($objCustomer->getValue('customer_id'))
        );

        return is_array($customer) && $this->isRegular($customer) ? $customer : null;
    }

    /**
     * パスワードでログインしようとしている会員。パスキーの設定を勧めるかを、ログインの前に決めるために使う。
     *
     * ここで見つかっても、ログインできたことにはならない。許可は grantAfterPasswordLogin() が出す。
     *
     * @param mixed $email ログインのフォームに入力されたメールアドレス
     *
     * @return array|null dtb_customer の行。本会員が 1 人に決まらなければ null
     */
    public function findCustomerByLoginEmail($email)
    {
        $email = is_string($email) ? strtolower(trim($email)) : '';
        if ($email === '') {
            return null;
        }
        $customers = $this->query()->select(
            '*',
            'dtb_customer',
            '(email = ? OR email_mobile = ?) AND status = 2 AND del_flg = 0',
            array($email, $email)
        );

        return is_array($customers) && count($customers) === 1 && $this->isRegular($customers[0]) ? $customers[0] : null;
    }

    /**
     * パスワードでログインした直後に、そのログインを本人確認として、パスキーを 1 つ作れるようにする。
     *
     * 本体のログイン処理が終わった後のフックは、ログインに失敗したときにも呼ばれる。別の会員で
     * ログイン済みの端末から、間違ったパスワードを送って許可だけを得ることができないよう、
     * 送られてきたパスワードがログイン中の会員のものであることを、ここでも確かめる。
     *
     * @param array|null $customer ログイン中の会員（getLoggedInCustomer()）
     * @param int $customerId ログインの前に、パスキーの設定を勧めると決めた会員
     * @param mixed $password ログインのフォームで送られてきたパスワード
     *
     * @return bool 許可を出したら true
     */
    public function grantAfterPasswordLogin($customer, $customerId, $password)
    {
        if (!is_array($customer) || (int) $customer['customer_id'] !== (int) $customerId) {
            return false;
        }
        // 本体のログイン処理は、入力の前後の空白を除いてから照合する
        $result = $this->verifyPassword($customer, is_string($password) ? trim($password) : null);

        return $result['status'] === 200;
    }

    /**
     * パスワードの再入力による本人確認
     *
     * @param mixed $password
     * @return array{status: int, body: array}
     */
    public function verifyPassword(array $customer, $password)
    {
        if (!is_string($password) || $password === ''
            || !SC_Utils_Ex::sfIsMatchHashPassword($password, $customer['password'], $customer['salt'])
        ) {
            return $this->error(403, 'invalid_password');
        }
        $this->grantCreation($customer);

        return array('status' => 200, 'body' => array('success' => true));
    }

    /**
     * @param string $rpId
     * @return array{status: int, body: array}
     */
    public function beginReauthentication($rpId)
    {
        $ceremony = $this->startCeremony($this->objHelper->customerAuthenticateOptions($rpId));
        if ($ceremony['session_id'] !== null) {
            $_SESSION[self::SESSION_REAUTH] = array('session_id' => $ceremony['session_id']);
        }

        return $ceremony['result'];
    }

    /**
     * 登録済みのパスキーで本人確認をする。ログイン中の会員のパスキーでなければ認めない。
     *
     * 認可コードはこの場でトークンに交換するので、ブラウザには渡さない。
     *
     * @param array $customer dtb_customer の行
     * @param array $response WebAuthn assertion response
     * @param string $redirectUri
     * @return array{status: int, body: array}
     */
    public function verifyReauthentication(array $customer, array $response, $redirectUri)
    {
        $ceremony = $this->takeSession(self::SESSION_REAUTH);
        if ($ceremony === null) {
            return $this->error(400, 'session_expired');
        }

        $pkce = $this->objHelper->createPkcePair();
        $result = $this->verifyAssertion(
            $ceremony['session_id'],
            $response,
            $redirectUri,
            bin2hex(random_bytes(32)),
            $pkce['challenge']
        );
        if ($result['status'] !== 200) {
            return $this->failure($result);
        }

        parse_str((string) parse_url($result['data']['redirect_url'], PHP_URL_QUERY), $query);
        $subject = isset($query['code']) && is_string($query['code'])
            ? $this->exchangeForSubject($query['code'], $redirectUri, $pkce['verifier'])
            : null;
        $expected = (string) $customer['ecauth_subject'];
        if ($subject === null || $expected === '' || !hash_equals($expected, $subject)) {
            $this->log('Customer passkey reauthentication rejected: customer_id=' . $customer['customer_id']);

            return $this->error(403, 'reauthentication_failed');
        }
        $this->grantCreation($customer);

        return array('status' => 200, 'body' => array('success' => true));
    }

    /**
     * パスキーを 1 つ作ってよい、という許可を出す。
     *
     * ログイン中のセッションだけでパスキーを作れると、離席中の端末を触られただけで
     * 恒久的なログイン手段を足されてしまう。本人確認をした直後にだけ許可を出し、
     * 会員を固定したうえで、10 分で失効、1 つ作ったら終わりにする。
     *
     * @param array $customer dtb_customer の行
     * @return void
     */
    public function grantCreation(array $customer)
    {
        $_SESSION[self::SESSION_GRANT] = array(
            'customer_id' => (int) $customer['customer_id'],
            'expires_at' => time() + self::GRANT_LIFETIME,
        );
    }

    /**
     * @param array $customer dtb_customer の行
     * @return bool
     */
    public function isCreationGranted(array $customer)
    {
        $grant = isset($_SESSION[self::SESSION_GRANT]) ? $_SESSION[self::SESSION_GRANT] : null;

        return is_array($grant)
            && $grant['customer_id'] === (int) $customer['customer_id']
            && $grant['expires_at'] > time();
    }

    /**
     * 許可を取り消す。ログアウトした後の端末を触った人に、パスキーを作らせない。
     *
     * @return void
     */
    public static function revokeCreation()
    {
        unset($_SESSION[self::SESSION_GRANT]);
    }

    /**
     * 会員登録の確認メールのリンクを開いた直後に、パスキーを 1 つ作れるようにする。
     *
     * まだログインしていないので、会員は許可から決める（findCustomerAfterEntry()）。本人確認で出した
     * 許可は、ログアウトした後に使えてはいけないので、token を持つものだけをログインなしで使わせる。
     * token は許可ごとに変わるので、先に開いた画面から、後で登録した別の会員のパスキーは作れない。
     *
     * @param array $customer dtb_customer の行
     * @return void
     */
    public function grantCreationAfterEntry(array $customer)
    {
        $this->grantCreation($customer);
        $_SESSION[self::SESSION_GRANT]['token'] = bin2hex(random_bytes(32));
    }

    /**
     * 会員登録の完了画面に渡す値。
     *
     * @return string|null 作る許可が無いか、期限が切れていれば null
     */
    public function getEntryToken()
    {
        $grant = isset($_SESSION[self::SESSION_GRANT]) ? $_SESSION[self::SESSION_GRANT] : null;

        return is_array($grant) && isset($grant['token']) && $grant['expires_at'] > time() ? $grant['token'] : null;
    }

    /**
     * @param mixed $token 会員登録の完了画面が送ってきた値
     * @return array|null dtb_customer の行。許可が無いか、本会員でなければ null
     */
    public function findCustomerAfterEntry($token)
    {
        $expected = $this->getEntryToken();
        if ($expected === null || !is_string($token) || !hash_equals($expected, $token)) {
            return null;
        }
        $customer = $this->query()->getRow(
            '*',
            'dtb_customer',
            'customer_id = ?',
            array($_SESSION[self::SESSION_GRANT]['customer_id'])
        );

        return is_array($customer) && $this->isRegular($customer) ? $customer : null;
    }

    // ------------------------------------------------------------------
    // 登録・一覧・削除
    // ------------------------------------------------------------------

    /**
     * @param array $customer dtb_customer の行
     * @param string $rpId
     * @return array{status: int, body: array}
     */
    public function beginRegistration(array $customer, $rpId)
    {
        if (!$this->isCreationGranted($customer)) {
            return $this->error(403, 'reauthentication_required');
        }

        $displayName = trim($customer['name01'] . ' ' . $customer['name02']);
        $result = $this->objHelper->customerRegisterOptions(
            $rpId,
            $customer['customer_id'],
            (string) $customer['email'],
            $this->isEmailVerified($customer),
            $displayName === '' ? null : $displayName
        );

        // EcAuth は、登録に使う subject を user.id に入れて返す。別の会員が使っている subject に
        // 登録すると、そのパスキーでは別の会員としてログインしてしまうので、作る前に止める。
        if ($result['status'] === 200) {
            $userId = isset($result['data']['options']['user']['id']) ? $result['data']['options']['user']['id'] : null;
            $subject = is_string($userId) ? base64_decode(strtr($userId, '-_', '+/'), true) : false;
            if ($subject === false || $subject === '' || !$this->canLink($customer, $subject)) {
                $this->log(
                    'EcAuth resolved the customer to an unusable subject: customer_id=' . $customer['customer_id']
                );

                return $this->error(409, 'subject_in_use');
            }
        }

        $ceremony = $this->startCeremony($result);
        if ($ceremony['session_id'] !== null) {
            $_SESSION[self::SESSION_REGISTER] = array(
                'session_id' => $ceremony['session_id'],
                'customer_id' => (int) $customer['customer_id'],
            );
        }

        return $ceremony['result'];
    }

    /**
     * @param array $customer dtb_customer の行
     * @param array $response WebAuthn attestation response
     * @param string $deviceName
     * @return array{status: int, body: array}
     */
    public function verifyRegistration(array $customer, array $response, $deviceName)
    {
        if (!$this->isCreationGranted($customer)) {
            return $this->error(403, 'reauthentication_required');
        }
        $ceremony = $this->takeSession(self::SESSION_REGISTER);
        if ($ceremony === null || $ceremony['customer_id'] !== (int) $customer['customer_id']) {
            return $this->error(400, 'session_expired');
        }

        $result = $this->objHelper->customerRegisterVerify($ceremony['session_id'], $response, $deviceName);
        if ($result['status'] !== 200) {
            // キャンセルや失敗では許可を残し、期限内なら本人確認なしでやり直せるようにする
            return $this->failure($result);
        }
        unset($_SESSION[self::SESSION_GRANT]);

        $subject = isset($result['data']['subject']) ? $result['data']['subject'] : null;
        $credentialId = isset($result['data']['credential_id']) ? $result['data']['credential_id'] : null;
        if (!is_string($subject) || $subject === '' || !$this->link($customer, $subject)) {
            // 登録を始めた後に別の会員が同じ subject に紐付いたか、保存できなかった。使えないパスキーを残さない。
            if (!is_string($credentialId) || !$this->deletePasskey($customer, $credentialId)) {
                $this->log(
                    'Could not delete a passkey that cannot be linked: customer_id=' . $customer['customer_id']
                );
            }

            return $this->error(409, 'subject_in_use');
        }

        return array('status' => 200, 'body' => array('success' => true, 'credential_id' => $credentialId));
    }

    /**
     * @param array $customer dtb_customer の行
     * @return array|null 取得できなければ null
     */
    public function listPasskeys(array $customer)
    {
        $result = $this->objHelper->customerListPasskeys($customer['customer_id']);
        if ($result['status'] !== 200) {
            return null;
        }

        // 登録の直後に保存できなかった場合や、お客様用 Client ID を元に戻した場合に、
        // 会員が登録し直さなくても使えるよう、EcAuth 側の紐付けに合わせる。
        $subject = isset($result['data']['subject']) ? $result['data']['subject'] : null;
        $passkeys = isset($result['data']['passkeys']) && is_array($result['data']['passkeys'])
            ? $result['data']['passkeys']
            : array();
        if (is_string($subject) && $subject !== '' && $passkeys !== array()) {
            $this->link($customer, $subject);
        }

        return $passkeys;
    }

    /**
     * 既に消えているものを消したときも成功とする。
     *
     * @param array $customer dtb_customer の行
     * @param string $credentialId
     * @return bool
     */
    public function deletePasskey(array $customer, $credentialId)
    {
        $result = $this->objHelper->customerDeletePasskey($customer['customer_id'], $credentialId);

        return in_array($result['status'], array(200, 204, 404), true);
    }

    // ------------------------------------------------------------------
    // Internal
    // ------------------------------------------------------------------

    /**
     * EcAuth の subject を会員に保存する。
     *
     * @param array $customer dtb_customer の行
     * @param string $subject
     * @return bool 別の有効な会員が使っているか、書き込みに失敗したら false
     */
    private function link(array $customer, $subject)
    {
        if ($customer['ecauth_subject'] === $subject) {
            return true;
        }
        if (!$this->canLink($customer, $subject)) {
            $this->log('ecauth_subject is linked to another customer: customer_id=' . $customer['customer_id']);

            return false;
        }

        // 退会して同じメールアドレスで登録し直すと、EcAuth では同じユーザーになる。
        // 一意制約に当たらないよう、退会した会員の側を先に外す。
        // 書き込みに失敗しても処理を終わらせず、呼び出し元が EcAuth 側のパスキーを消せるようにする。
        // getSingletonInstance() は複製を返すので、force_run は他の処理には影響しない。
        $objQuery = $this->query();
        $objQuery->force_run = true;
        $released = $objQuery->update(
            'dtb_customer',
            array(),
            'ecauth_subject = ? AND del_flg = 1',
            array($subject),
            array('ecauth_subject' => 'NULL')
        );
        $linked = $objQuery->update(
            'dtb_customer',
            array('ecauth_subject' => $subject),
            'customer_id = ?',
            array($customer['customer_id'])
        );
        // 失敗すると、件数ではなくオブジェクトが返る。索引を一意にできていない店舗では、退会した側を
        // 外せないまま紐付くと、ログインのときに 1 件に決まらなくなるので、両方を確かめる。
        if (!is_int($released) || !is_int($linked)) {
            $this->log('Could not save ecauth_subject: customer_id=' . $customer['customer_id']);

            return false;
        }
        $this->log('Linked ecauth_subject to customer: customer_id=' . $customer['customer_id']);

        return true;
    }

    /**
     * @param array $customer dtb_customer の行
     * @param string $subject
     * @return bool 別の有効な会員が使っていなければ true
     */
    private function canLink(array $customer, $subject)
    {
        return !$this->query()->exists(
            'dtb_customer',
            'ecauth_subject = ? AND customer_id <> ? AND del_flg = 0',
            array($subject, $customer['customer_id'])
        );
    }

    /**
     * @param array $customer dtb_customer の行
     * @return bool 退会していない本会員なら true
     */
    private function isRegular(array $customer)
    {
        return (int) $customer['status'] === 2 && (int) $customer['del_flg'] === 0;
    }

    /**
     * 会員が確認メールのリンクを開いて確かめたメールアドレスのままか。
     *
     * 確認済みとして EcAuth に送ると、同じメールアドレスの確認済みユーザーに統合される。
     * 他人のユーザーに統合されないよう、記録が無い会員やアドレスを変えた会員は未確認とする。
     *
     * @param array $customer dtb_customer の行
     * @return bool
     */
    private function isEmailVerified(array $customer)
    {
        $hash = (string) $customer['ecauth_verified_email_hash'];

        return $hash !== '' && hash_equals($hash, hash('sha256', (string) $customer['email']));
    }

    /**
     * @param string $code
     * @param string $redirectUri
     * @param string $codeVerifier
     * @return string|null 検証できた subject
     */
    private function exchangeForSubject($code, $redirectUri, $codeVerifier)
    {
        $result = $this->objHelper->exchangePasskeyToken(
            SC_Helper_EcAuthLogin2::CLIENT_FRONT,
            $code,
            $redirectUri,
            $codeVerifier
        );
        if ($result['status'] !== 200 || empty($result['data']['id_token'])) {
            return null;
        }

        return $this->objHelper->extractSubFromIdToken(
            SC_Helper_EcAuthLogin2::CLIENT_FRONT,
            $result['data']['id_token']
        );
    }

    /**
     * @param string $sessionId
     * @param array $response WebAuthn assertion response
     * @param string $redirectUri
     * @param string $state
     * @param string $codeChallenge
     * @return array{status: int, data: array} 200 なら data.redirect_url は必ず文字列
     */
    private function verifyAssertion($sessionId, array $response, $redirectUri, $state, $codeChallenge)
    {
        $result = $this->objHelper->customerAuthenticateVerify(
            $sessionId,
            $redirectUri,
            $state,
            $response,
            $codeChallenge
        );
        if ($result['status'] === 200
            && (!isset($result['data']['redirect_url']) || !is_string($result['data']['redirect_url']))
        ) {
            return array('status' => 502, 'data' => array());
        }

        return $result;
    }

    /**
     * options の応答から session_id を取り出し、ブラウザには options だけを返す。
     *
     * @return array{session_id: string|null, result: array{status: int, body: array}}
     */
    private function startCeremony(array $result)
    {
        if ($result['status'] !== 200) {
            return array('session_id' => null, 'result' => $this->failure($result));
        }
        $data = $result['data'];
        if (!isset($data['session_id'], $data['options'])
            || !is_string($data['session_id'])
            || !is_array($data['options'])
        ) {
            return array('session_id' => null, 'result' => $this->error(502, 'server_error'));
        }

        return array(
            'session_id' => $data['session_id'],
            'result' => array('status' => 200, 'body' => $data['options']),
        );
    }

    /**
     * @param string $key
     * @return array|null 1 回だけ取り出せる
     */
    private function takeSession($key)
    {
        $value = isset($_SESSION[$key]) ? $_SESSION[$key] : null;
        unset($_SESSION[$key]);

        return is_array($value) ? $value : null;
    }

    /**
     * @return array{status: int, body: array}
     */
    private function failure(array $result)
    {
        // 通信エラーでは、接続先を含む文が error に入ることがある。決まった形の値だけをブラウザに返す。
        $error = isset($result['data']['error']) ? $result['data']['error'] : null;

        return $this->error(
            $result['status'],
            is_string($error) && preg_match('/\A[a-z0-9_]{1,64}\z/', $error) ? $error : 'server_error'
        );
    }

    /**
     * @param int $status
     * @param string $error
     * @return array{status: int, body: array}
     */
    private function error($status, $error)
    {
        return array('status' => $status, 'body' => array('error' => $error));
    }

    /**
     * @param string $message
     * @return void
     */
    protected function log($message)
    {
        GC_Utils_Ex::gfPrintLog('[EcAuthLogin2] ' . $message);
    }

    /**
     * @return SC_Query
     */
    private function query()
    {
        return $this->objQuery === null ? SC_Query_Ex::getSingletonInstance() : $this->objQuery;
    }
}
