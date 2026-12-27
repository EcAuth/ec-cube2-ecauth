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

require_once CLASS_EX_REALDIR . 'page_extends/mypage/LC_Page_AbstractMypage_Ex.php';
require_once PLUGIN_UPLOAD_REALDIR . 'EcAuthLogin2/data/class/helper/SC_Helper_EcAuthLogin2.php';
require_once PLUGIN_UPLOAD_REALDIR . 'EcAuthLogin2/data/class/helper/SC_Helper_EcAuthLogin2_CustomerPasskey.php';
require_once PLUGIN_UPLOAD_REALDIR . 'EcAuthLogin2/data/class/helper/SC_Helper_EcAuthLogin2_PasskeySetupPrompt.php';

/**
 * ここへ進める条件は EcAuthLogin2::prepareSetupPrompt() が決め、パスキーを作る許可は
 * EcAuthLogin2::onCustomerLoginFinished() が出す。作成そのものは、マイページと同じ API を使う。
 */
class LC_Page_EcAuthLogin2_CustomerPasskeySetup extends LC_Page_AbstractMypage_Ex
{
    /** @var string */
    public $login_email;

    /** @var bool */
    public $is_smartphone;

    /** @var string */
    public $ecauth_auth_js_url;

    /** @var string */
    public $ecauth_auth_css_url;

    public function init()
    {
        // ページの配置は、マイページの最初の画面のものを使う（LC_Page_EcAuthLogin2_CustomerPasskey と同じ）
        $this->skip_load_page_layout = true;
        $device = SC_Display_Ex::detectDevice();
        $layout = new SC_Helper_PageLayout_Ex();
        $layout->sfGetPageLayout($this, false, ROOT_URLPATH . 'mypage/index.php', $device);

        parent::init();
        $this->tpl_subtitle = 'パスキーの設定';
        $this->tpl_mypageno = 'ecauth_passkey';
        $this->is_smartphone = $device === DEVICE_TYPE_SMARTPHONE;
        $this->httpCacheControl('nocache');
    }

    /**
     * ログインしていれば AbstractMypage::process() から呼ばれる。していなければ、本体がログイン画面を出す。
     */
    public function action()
    {
        $objPasskey = new SC_Helper_EcAuthLogin2_CustomerPasskey();
        $customer = class_exists('EcAuthLogin2', false) && $objPasskey->isAvailable()
            ? $objPasskey->getLoggedInCustomer()
            : null;
        if ($customer === null) {
            SC_Response_Ex::sendRedirect(DIR_INDEX_PATH);

            return;
        }

        // 「今はしない」。CSRF のトークンは、POST なら LC_Page::init() が確かめている
        if ($this->getMode() === 'later' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            setcookie(SC_Helper_EcAuthLogin2_PasskeySetupPrompt::LATER_COOKIE, '1', array(
                'expires' => time() + SC_Helper_EcAuthLogin2_PasskeySetupPrompt::LATER_SECONDS,
                'path' => ROOT_URLPATH,
                'secure' => SC_Utils_Ex::sfIsHTTPS(),
                'httponly' => true,
                'samesite' => 'Lax',
            ));
            $this->leave();

            return;
        }
        // パスキーを作り終えた後の「続ける」
        if ($this->getMode() === 'done') {
            // 作成の成功は案内の画面で伝えた。マイページのパスキー画面を次に開いたときに、もう一度出さない
            unset($_SESSION['ecauth_customer_passkey_notice']);
            $this->leave();

            return;
        }
        // 作成の許可が無い（期限切れ、URL を直接開いた）ときは、案内を出さずに先へ進める
        if (!$objPasskey->isCreationGranted($customer)) {
            $this->leave();

            return;
        }

        $this->tpl_mainpage = PLUGIN_UPLOAD_REALDIR . 'EcAuthLogin2/templates/front/plg_EcAuthLogin2_setup_passkey.tpl';
        $this->login_email = $customer['email'];
        $this->ecauth_auth_js_url = EcAuthLogin2::getAuthJsUrl();
        $this->ecauth_auth_css_url = EcAuthLogin2::getAuthCssUrl();
    }

    /**
     * ログイン後に本来進むはずだった画面へ進める。
     *
     * @return void
     */
    protected function leave()
    {
        SC_Response_Ex::sendRedirect(ROOT_URLPATH . SC_Helper_EcAuthLogin2_PasskeySetupPrompt::takeTarget());
    }
}
