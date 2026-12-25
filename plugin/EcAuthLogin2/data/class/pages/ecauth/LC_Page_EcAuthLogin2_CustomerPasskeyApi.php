<?php

/*
 * EcAuthLogin2 会員のパスキー API（公開エンドポイント）
 * Copyright (C) 2026 EcAuth
 *
 * This library is free software; you can redistribute it and/or
 * modify it under the terms of the GNU Lesser General Public
 * License as published by the Free Software Foundation; either
 * version 2.1 of the License, or (at your option) any later version.
 */

require_once __DIR__ . '/LC_Page_EcAuthLogin2_PasskeyApi.php';
require_once __DIR__ . '/../../helper/SC_Helper_EcAuthLogin2_CustomerPasskey.php';
require_once __DIR__ . '/../../helper/SC_Helper_EcAuthLogin2_RateLimit.php';

/**
 * 会員のパスキーの操作。店舗の画面の JavaScript（auth-js）から呼ばれ、JSON だけを返す。
 *
 * login-* はログイン前に、entry-* は会員登録の完了画面で、それ以外はログイン中の会員が使う。
 */
class LC_Page_EcAuthLogin2_CustomerPasskeyApi extends LC_Page_EcAuthLogin2_PasskeyApi
{
    public function action()
    {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->respond(405, array('error' => 'method_not_allowed'));

            return;
        }

        $objHelper = new SC_Helper_EcAuthLogin2();
        $objPasskey = new SC_Helper_EcAuthLogin2_CustomerPasskey($objHelper);
        // プラグインを無効にすると本体はこのクラスを読み込まない。配置したファイルは残るので、ここで止める。
        $isEntry = strpos($this->endpoint, 'entry-') === 0;
        if (!class_exists('EcAuthLogin2', false)
            || !$objPasskey->isAvailable()
            || (!$isEntry && !$this->isValidCsrfToken())
        ) {
            $this->respond(403, array('error' => 'forbidden'));

            return;
        }

        if ($isEntry) {
            $result = $this->handleEntry($objHelper, $objPasskey);
        } else {
            $result = strpos($this->endpoint, 'login-') === 0
                ? $this->handleLogin($objHelper, $objPasskey)
                : $this->handleCustomer($objHelper, $objPasskey);
        }
        $this->respond($result['status'], $result['body']);
    }

    /**
     * @return array{status: int, body: array}
     */
    protected function handleLogin(
        SC_Helper_EcAuthLogin2 $objHelper,
        SC_Helper_EcAuthLogin2_CustomerPasskey $objPasskey
    ) {
        if ($this->endpoint === 'login-options') {
            if (!$this->consume('login', isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '')) {
                return $this->tooManyRequests();
            }

            return $objPasskey->beginLogin($objHelper->getRpId(), isset($_GET['screen']) ? $_GET['screen'] : null);
        }

        $response = $this->readWebAuthnResponse();

        return $response === null
            ? $this->invalidRequest()
            : $objPasskey->verifyLogin($response, $this->getRedirectUri());
    }

    /**
     * 会員登録の完了画面からの登録。許可ごとに変わる値で確かめるので、画面のトークンは使わない。
     *
     * @return array{status: int, body: array}
     */
    protected function handleEntry(
        SC_Helper_EcAuthLogin2 $objHelper,
        SC_Helper_EcAuthLogin2_CustomerPasskey $objPasskey
    ) {
        $customer = $objPasskey->findCustomerAfterEntry(
            isset($_SERVER['HTTP_X_CSRF_TOKEN']) ? $_SERVER['HTTP_X_CSRF_TOKEN'] : null
        );
        if ($customer === null) {
            return array('status' => 403, 'body' => array('error' => 'grant_expired'));
        }

        return $this->endpoint === 'entry-options'
            ? $this->beginRegistration($objHelper, $objPasskey, $customer)
            : $this->verifyRegistration($objPasskey, $customer);
    }

    /**
     * @return array{status: int, body: array}
     */
    protected function handleCustomer(
        SC_Helper_EcAuthLogin2 $objHelper,
        SC_Helper_EcAuthLogin2_CustomerPasskey $objPasskey
    ) {
        $customer = $objPasskey->getLoggedInCustomer();
        if ($customer === null) {
            return array('status' => 403, 'body' => array('error' => 'forbidden'));
        }
        $customerId = $customer['customer_id'];

        switch ($this->endpoint) {
            case 'verify-password':
                if (!$this->consume('verify_password', $customerId)) {
                    return $this->tooManyRequests();
                }
                $body = $this->readJsonBody();

                return $objPasskey->verifyPassword(
                    $customer,
                    is_array($body) && isset($body['password']) ? $body['password'] : null
                );
            case 'reauth-options':
                return $this->consume('reauth', $customerId)
                    ? $objPasskey->beginReauthentication($objHelper->getRpId())
                    : $this->tooManyRequests();
            case 'register-options':
                return $this->beginRegistration($objHelper, $objPasskey, $customer);
            case 'reauth-verify':
                $response = $this->readWebAuthnResponse();

                return $response === null
                    ? $this->invalidRequest()
                    : $objPasskey->verifyReauthentication($customer, $response, $this->getRedirectUri());
        }

        $result = $this->verifyRegistration($objPasskey, $customer);
        if ($result['status'] === 200) {
            // 画面は登録の後に読み込み直す。そのときに出す
            $_SESSION['ecauth_customer_passkey_notice'] = 'added';
        }

        return $result;
    }

    /**
     * @param array $customer dtb_customer の行
     * @return array{status: int, body: array}
     */
    private function beginRegistration(
        SC_Helper_EcAuthLogin2 $objHelper,
        SC_Helper_EcAuthLogin2_CustomerPasskey $objPasskey,
        array $customer
    ) {
        return $this->consume('register', $customer['customer_id'])
            ? $objPasskey->beginRegistration($customer, $objHelper->getRpId())
            : $this->tooManyRequests();
    }

    /**
     * @param array $customer dtb_customer の行
     * @return array{status: int, body: array}
     */
    private function verifyRegistration(SC_Helper_EcAuthLogin2_CustomerPasskey $objPasskey, array $customer)
    {
        $response = $this->readWebAuthnResponse();

        return $response === null
            ? $this->invalidRequest()
            : $objPasskey->verifyRegistration(
                $customer,
                $response,
                SC_Helper_EcAuthLogin2::resolveDeviceName(
                    isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : null
                )
            );
    }

    /**
     * SC_Helper_Session::isValidToken() は、一致しないと画面のトークンごと消す。他の画面で
     * 入力中の会員まで巻き込むので、ここでは値だけを比べる。
     *
     * @return bool
     */
    protected function isValidCsrfToken()
    {
        $expected = isset($_SESSION[TRANSACTION_ID_NAME]) ? $_SESSION[TRANSACTION_ID_NAME] : null;
        $actual = isset($_SERVER['HTTP_X_CSRF_TOKEN']) ? $_SERVER['HTTP_X_CSRF_TOKEN'] : null;

        return is_string($expected) && $expected !== '' && is_string($actual) && hash_equals($expected, $actual);
    }

    /**
     * @param string $action
     * @param int|string $target
     * @return bool
     */
    protected function consume($action, $target)
    {
        $objRateLimit = new SC_Helper_EcAuthLogin2_RateLimit();

        return $objRateLimit->consume($action, $target);
    }

    /**
     * @return array|null 本文が不正なら null
     */
    protected function readWebAuthnResponse()
    {
        $body = $this->readJsonBody();
        if (!is_array($body) || !isset($body['response']) || !is_array($body['response'])) {
            return null;
        }
        $this->fixWebAuthnEmptyObjects($body['response']);

        return $body['response'];
    }

    /**
     * @return string
     */
    protected function getRedirectUri()
    {
        return HTTPS_URL . 'ecauth/callback.php';
    }

    /**
     * @return array{status: int, body: array}
     */
    private function tooManyRequests()
    {
        return array('status' => 429, 'body' => array('error' => 'too_many_requests'));
    }

    /**
     * @return array{status: int, body: array}
     */
    private function invalidRequest()
    {
        return array('status' => 400, 'body' => array('error' => 'invalid_request'));
    }
}
