<?php

/*
 * EcAuthLogin2 パスキーだけの新規会員登録
 * Copyright (C) 2026 EcAuth
 *
 * This library is free software; you can redistribute it and/or
 * modify it under the terms of the GNU Lesser General Public
 * License as published by the Free Software Foundation; either
 * version 2.1 of the License, or (at your option) any later version.
 */

if (!class_exists('SC_Helper_EcAuthLogin2_CustomerPasskey')) {
    require_once __DIR__ . '/SC_Helper_EcAuthLogin2_CustomerPasskey.php';
}

/**
 * パスワードを決めない会員登録と、確認メールで確かめたメールアドレスの記録。
 *
 * 規則は EC-CUBE 4 系プラグインの CustomerEntryListener / CustomerChangeListener と揃える。
 *
 * パスキーは、確認メールのリンクを開いた後に作る。届くかどうか分からないメールアドレスのまま
 * パスキーを作ると、他人のメールアドレスで EcAuth のユーザーを作れてしまうため。
 */
class SC_Helper_EcAuthLogin2_CustomerEntry
{
    /** 「パスワードを決めずに、パスキーで登録する」の項目名 */
    public const FIELD = 'ecauth_passkey_signup';

    public const CONFIRM_TEXT = 'パスワードを決めずに登録します。確認メールのリンクを開いた後に、パスキーを作成してください。';

    public const LINK_RENEWED_TEXT = 'メールアドレスを変えたため、お送り済みの確認メールのリンクは使えなくなりました。'
        . '会員一覧の「仮会員メール再送」で、新しいアドレスに送ってください。';

    private const PASSWORD_LENGTH = 40;
    private const PASSWORD_CHARS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';

    private const CUSTOMER_COLUMNS = 'customer_id, email, status, del_flg, secret_key';

    /** @var SC_Helper_EcAuthLogin2 */
    private $objHelper;

    /** @var SC_Helper_EcAuthLogin2_CustomerPasskey */
    private $objPasskey;

    /** @var SC_Query */
    private $objQuery;

    /** @var bool このリクエストで、パスワードを決めない登録を受け付けたか */
    private $signup = false;

    /** @var array|null 確認メールのリンクを開いた仮会員（処理の前の行） */
    private $activating;

    /** @var array|null 管理画面で編集している会員（処理の前の行） */
    private $editing;

    /**
     * @param SC_Helper_EcAuthLogin2|null $objHelper
     * @param SC_Query|null $objQuery 省略時はシングルトンを使う（テスト用の注入口）
     */
    public function __construct($objHelper = null, $objQuery = null)
    {
        $this->objHelper = $objHelper === null ? new SC_Helper_EcAuthLogin2() : $objHelper;
        // getSingletonInstance() は複製を返すので、force_run は他の処理には影響しない。
        $this->objQuery = $objQuery === null ? SC_Query_Ex::getSingletonInstance() : $objQuery;
        // ここでの DB のエラーで、会員登録や会員の編集を止めない。
        $this->objQuery->force_run = true;
        $this->objPasskey = new SC_Helper_EcAuthLogin2_CustomerPasskey($this->objHelper, $this->objQuery);
    }

    /**
     * ページの処理の前に呼ぶ。
     *
     * @param object $objPage
     * @return self|null 関係の無い画面なら null
     */
    public static function start($objPage)
    {
        if ($objPage instanceof LC_Page_FrontParts_LoginCheck) {
            // 本体のログアウトは、プラグインのセッションの値を消さない
            if (isset($_REQUEST['mode']) && $_REQUEST['mode'] === 'logout') {
                SC_Helper_EcAuthLogin2_CustomerPasskey::revokeCreation();
            }

            return null;
        }
        if (!$objPage instanceof LC_Page_Entry
            && !$objPage instanceof LC_Page_Regist
            && !$objPage instanceof LC_Page_Admin_Customer_Edit
        ) {
            return null;
        }
        $objEntry = new self();
        $objEntry->prepare($objPage);

        return $objEntry;
    }

    /**
     * @param object $objPage
     * @return void
     */
    public function prepare($objPage)
    {
        if ($objPage instanceof LC_Page_Entry) {
            $this->replacePassword();
        } elseif ($objPage instanceof LC_Page_Regist) {
            $this->watchActivation();
        } elseif ($objPage instanceof LC_Page_Admin_Customer_Edit) {
            $this->watchEditing();
        }
    }

    /**
     * ページの処理が終わり、画面を描く前に呼ぶ。
     *
     * @param object $objPage
     * @return void
     */
    public function finish($objPage)
    {
        if ($objPage instanceof LC_Page_Entry && $this->signup) {
            $this->hidePassword($objPage);
        } elseif ($objPage instanceof LC_Page_Admin_Customer_Edit && $this->renewActivationLink()) {
            $objPage->tpl_onload .= 'window.alert(' . json_encode(self::LINK_RENEWED_TEXT, JSON_HEX_TAG) . ');';
        }
    }

    // ------------------------------------------------------------------
    // 会員登録の入力・確認
    // ------------------------------------------------------------------

    /**
     * パスワードを決めない会員登録を受け付けるか。
     *
     * 確認メールが無効だと、登録した直後に本会員になり、パスキーを作る前にメールアドレスを確かめられない。
     *
     * @return bool
     */
    public function isSignupAvailable()
    {
        return $this->isConfirmMailEnabled() && !$this->isMobile() && $this->objPasskey->isAvailable();
    }

    /**
     * @return bool
     */
    public function isSignup()
    {
        return $this->signup;
    }

    /**
     * パスワードを、誰も知らない値に置き換える。
     *
     * dtb_customer.password は必須なので、何かを入れる必要がある。値は画面にもメールにも出さず、
     * 送信のたびに作り直す。ブラウザから送られた値は使わない。
     *
     * 受け付けない設定のときは空にし、本体の必須チェックで止めてパスワードを入力してもらう。
     *
     * @return void
     */
    private function replacePassword()
    {
        if (!isset($_POST[self::FIELD]) || $_POST[self::FIELD] !== '1') {
            return;
        }
        $this->signup = $this->isSignupAvailable();
        $mode = isset($_POST['mode']) ? $_POST['mode'] : null;
        $password = $this->signup && ($mode === 'confirm' || $mode === 'complete') ? self::createPassword() : '';
        $_POST['password'] = $password;
        $_POST['password02'] = $password;
    }

    /**
     * 本体の規則（英字と数字を 1 つ以上、長さは PASSWORD_MIN_LEN 〜 PASSWORD_MAX_LEN）に合うものを作る。
     *
     * @return string
     */
    public static function createPassword()
    {
        $length = min(max(self::PASSWORD_LENGTH, PASSWORD_MIN_LEN), PASSWORD_MAX_LEN);
        do {
            $password = '';
            while (strlen($password) < $length) {
                $password .= self::PASSWORD_CHARS[random_int(0, strlen(self::PASSWORD_CHARS) - 1)];
            }
        } while (!preg_match('/[A-Z]/', $password)
            || !preg_match('/[a-z]/', $password)
            || !preg_match('/\d/', $password)
        );

        return $password;
    }

    /**
     * 本体の確認画面は、入力された値を hidden で持つ。作ったパスワードをそこに出さず、
     * パスワードを決めないことだけを引き継ぐ。
     *
     * @param object $objPage
     * @return void
     */
    private function hidePassword($objPage)
    {
        foreach (array('password', 'password02') as $key) {
            if (isset($objPage->arrForm[$key]['value'])) {
                $objPage->arrForm[$key]['value'] = '';
            }
        }
        if (preg_match('#(?:^|/)entry/confirm\.tpl$#', (string) $objPage->tpl_mainpage)) {
            $objPage->arrForm[self::FIELD] = array('value' => '1');
            // 決めていないパスワードを「********」と表示しない
            $objPage->passlen = self::CONFIRM_TEXT;
        }
    }

    // ------------------------------------------------------------------
    // 確認メールのリンク
    // ------------------------------------------------------------------

    /**
     * 確認メールのリンクで本会員になる会員を控える。
     *
     * 本体は処理の中でリンクの値（secret_key）を作り直すので、後からでは引けない。
     *
     * @return void
     */
    private function watchActivation()
    {
        $mode = isset($_GET['mode']) ? $_GET['mode'] : null;
        $key = isset($_GET['id']) ? $_GET['id'] : null;
        if ($mode !== 'regist' || !is_string($key) || $key === '' || !$this->isConfigured()) {
            return;
        }
        $this->activating = $this->findCustomer('secret_key = ? AND status = 1 AND del_flg = 0', $key);
        if ($this->activating !== null) {
            $this->hookActivation();
        }
    }

    /**
     * 本体は登録の後にリダイレクトして終わるので、画面を描く前のフック（finish()）は呼ばれない。
     *
     * フックポイントの一覧（EcAuthLogin2::$HOOK_POINTS）に足すと、アップデート直後に OPcache に残った
     * 旧版のクラスで落ち得るので、必要なときにだけ登録する。
     *
     * @return void
     */
    protected function hookActivation()
    {
        SC_Helper_Plugin_Ex::getSingletonInstance()->addAction(
            'LC_Page_Regist_action_regist',
            array($this, 'onActivated')
        );
    }

    /**
     * 本会員になった直後に呼ばれる。確かめたメールアドレスを記録し、パスキーを 1 つ作れるようにする。
     *
     * 許可を出すだけで、ログインはさせない。
     *
     * @return void
     */
    public function onActivated()
    {
        $before = $this->activating;
        $this->activating = null;
        // 同じリンクを同時に開いたときや、処理が失敗したときは、本体が別の値か空を入れる
        if ($before === null
            || !isset($_SESSION['registered_customer_id'])
            || (string) $_SESSION['registered_customer_id'] !== (string) $before['customer_id']
        ) {
            return;
        }

        // リンクを開いてから変わったメールアドレスは、確かめたことにしない
        $this->objQuery->update(
            'dtb_customer',
            array('ecauth_verified_email_hash' => hash('sha256', (string) $before['email'])),
            'customer_id = ? AND email = ?',
            array($before['customer_id'], $before['email'])
        );
        if ($this->objPasskey->isAvailable()) {
            // 他人が用意したセッションでリンクを開かせて、許可を横取りできないようにする
            SC_Session_Ex::regenerateSID();
            $this->objPasskey->grantCreationAfterEntry($before);
        }
    }

    // ------------------------------------------------------------------
    // 管理画面の会員編集
    // ------------------------------------------------------------------

    /**
     * @return void
     */
    private function watchEditing()
    {
        $mode = isset($_POST['mode']) ? $_POST['mode'] : null;
        $customerId = isset($_POST['customer_id']) ? $_POST['customer_id'] : null;
        if ($mode !== 'complete'
            || !is_string($customerId)
            || !preg_match('/\A[1-9]\d{0,9}\z/', $customerId)
            || !$this->isConfigured()
        ) {
            return;
        }
        $this->editing = $this->findCustomer('customer_id = ?', $customerId);
        if ($this->editing !== null) {
            // 保存した後に別の画面へ移るように作り替えた店舗では、finish() が呼ばれない
            register_shutdown_function(array($this, 'renewActivationLink'));
        }
    }

    /**
     * 仮会員のメールアドレスが変わったら、前のメールアドレスに届いた確認リンクを使えなくする。
     *
     * リンクを開くと、その時点のメールアドレスを確認済みとする。リンクが古いままだと、変えた後の
     * メールアドレスを、受け取っていない人が確認済みにできる。
     * 会員状態を変えたときは、本体が作り直す。
     *
     * @return bool 作り直したか
     */
    public function renewActivationLink()
    {
        $before = $this->editing;
        $this->editing = null;
        if ($before === null) {
            return false;
        }
        $after = $this->findCustomer('customer_id = ?', $before['customer_id']);
        if ($after === null
            || (int) $after['status'] !== 1
            || (int) $after['del_flg'] !== 0
            || (string) $after['email'] === (string) $before['email']
            || (string) $after['secret_key'] !== (string) $before['secret_key']
        ) {
            return false;
        }

        $updated = $this->objQuery->update(
            'dtb_customer',
            array('secret_key' => $this->createSecretKey()),
            'customer_id = ?',
            array($before['customer_id'])
        );
        if (!is_int($updated)) {
            $this->log('Could not renew the activation link: customer_id=' . $before['customer_id']);

            return false;
        }

        return true;
    }

    // ------------------------------------------------------------------
    // Internal
    // ------------------------------------------------------------------

    /**
     * お客様用の Client を設定しているか。
     *
     * 一時的に空にしている間も、同じ Client ID に戻したときのために扱う。一度も設定していない店舗では、
     * 会員の行に触れない。
     *
     * @return bool
     */
    private function isConfigured()
    {
        $config = $this->objHelper->getConfig();

        return !empty($config['front_client_id']) || !empty($config['front_subject_client_id']);
    }

    /**
     * @param string $where
     * @param int|string $value
     * @return array|null 無いか、読めなければ null
     */
    private function findCustomer($where, $value)
    {
        $customer = $this->objQuery->getRow(self::CUSTOMER_COLUMNS, 'dtb_customer', $where, array($value));

        return is_array($customer) && $customer !== array() ? $customer : null;
    }

    /**
     * @return string
     */
    protected function createSecretKey()
    {
        return SC_Helper_Customer_Ex::sfGetUniqSecretKey();
    }

    /**
     * @return bool
     */
    protected function isConfirmMailEnabled()
    {
        return defined('CUSTOMER_CONFIRM_MAIL') && CUSTOMER_CONFIRM_MAIL;
    }

    /**
     * @return bool
     */
    protected function isMobile()
    {
        return SC_Display_Ex::detectDevice() === DEVICE_TYPE_MOBILE;
    }

    /**
     * @param string $message
     * @return void
     */
    protected function log($message)
    {
        GC_Utils_Ex::gfPrintLog('[EcAuthLogin2] ' . $message);
    }
}
