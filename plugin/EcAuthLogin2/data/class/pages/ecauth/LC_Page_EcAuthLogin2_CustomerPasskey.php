<?php

/*
 * EcAuthLogin2 マイページのパスキー画面
 * Copyright (C) 2026 EcAuth
 *
 * This library is free software; you can redistribute it and/or
 * modify it under the terms of the GNU Lesser General Public
 * License as published by the Free Software Foundation; either
 * version 2.1 of the License, or (at your option) any later version.
 */

require_once __DIR__ . '/../../helper/SC_Helper_EcAuthLogin2_CustomerPasskey.php';

/**
 * マイページの「パスキー」。一覧と削除はここで行い、追加は JavaScript から
 * LC_Page_EcAuthLogin2_CustomerPasskeyApi を呼ぶ。
 */
class LC_Page_EcAuthLogin2_CustomerPasskey extends LC_Page_AbstractMypage_Ex
{
    /** @var array|null 取得できなければ null */
    public $passkeys;

    /** @var string|null 直前の操作の結果。added / deleted / delete_failed */
    public $passkey_notice;

    /** @var string */
    public $login_email;

    /** @var bool */
    public $is_smartphone;

    /** @var string */
    public $ecauth_auth_js_url;

    /** @var string 同梱した画面部品のスタイルシートの URL */
    public $ecauth_auth_css_url;

    public function init()
    {
        // ページの配置（dtb_pagelayout）は、マイページの最初の画面のものを使う。プラグインの行を
        // 足すと、テンプレートを本体のディレクトリに置く必要があり、店舗が変えた配置とも別になる。
        // 本体に任せると、行が無いので開くたびに警告が記録される。
        $this->skip_load_page_layout = true;
        $device = SC_Display_Ex::detectDevice();
        $layout = new SC_Helper_PageLayout_Ex();
        $layout->sfGetPageLayout($this, false, ROOT_URLPATH . 'mypage/index.php', $device);

        parent::init();
        $this->tpl_subtitle = 'パスキー';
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

        // CSRF のトークンは、POST なら LC_Page::init() が確かめている
        if ($this->getMode() === 'delete' && $_SERVER['REQUEST_METHOD'] === 'POST') {
            $deleted = isset($_POST['credential_id'])
                && is_string($_POST['credential_id'])
                && $objPasskey->deletePasskey($customer, $_POST['credential_id']);
            $_SESSION['ecauth_customer_passkey_notice'] = $deleted ? 'deleted' : 'delete_failed';
            SC_Response_Ex::sendRedirect('ecauth_passkey.php');

            return;
        }

        $this->tpl_mainpage = PLUGIN_UPLOAD_REALDIR . 'EcAuthLogin2/templates/front/plg_EcAuthLogin2_mypage_passkey.tpl';
        $this->login_email = $customer['email'];
        $this->ecauth_auth_js_url = EcAuthLogin2::getAuthJsUrl();
        $this->ecauth_auth_css_url = EcAuthLogin2::getAuthCssUrl();
        $this->passkeys = $this->formatDates($objPasskey->listPasskeys($customer));
        if (isset($_SESSION['ecauth_customer_passkey_notice'])) {
            $this->passkey_notice = $_SESSION['ecauth_customer_passkey_notice'];
            unset($_SESSION['ecauth_customer_passkey_notice']);
        }
    }

    /**
     * EcAuth の日時（ISO 8601、UTC）を、EC-CUBE のタイムゾーンの表示にする。
     *
     * @param array|null $passkeys
     * @return array|null
     */
    protected function formatDates($passkeys)
    {
        if ($passkeys === null) {
            return null;
        }
        foreach ($passkeys as &$passkey) {
            foreach (array('created_at', 'last_used_at') as $key) {
                $time = isset($passkey[$key]) ? strtotime($passkey[$key]) : false;
                $passkey[$key] = $time === false ? '' : date('Y/m/d H:i', $time);
            }
        }
        unset($passkey);

        return $passkeys;
    }
}
