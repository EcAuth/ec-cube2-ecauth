<?php

namespace EcAuthLogin2\Tests\Unit;

use EcAuthLogin2\Tests\Unit\Support\RecordingHelper;
use PHPUnit\Framework\TestCase;
use SC_Helper_EcAuthLogin2 as Helper;

/**
 * 会員の API が、お客様用の Client で正しい内容を送ることを固定する。
 */
class CustomerApiTest extends TestCase
{
    /**
     * @dataProvider customerCalls
     */
    public function testCustomerCallsUseFrontClient($method, array $args, $path, array $expected, $withSecret)
    {
        $helper = new RecordingHelper();

        $result = call_user_func_array(array($helper, $method), $args);

        self::assertSame(array('status' => 200, 'data' => array('ok' => true)), $result);
        self::assertCount(1, $helper->requests);
        self::assertSame('POST', $helper->requests[0]['method']);
        self::assertSame('https://shop.ec-auth.io'.$path, $helper->requests[0]['url']);

        $expected['client_id'] = 'front-id';
        if ($withSecret) {
            $expected['client_secret'] = 'front-secret';
        }
        self::assertEquals($expected, json_decode($helper->requests[0]['body'], true));
    }

    public function customerCalls()
    {
        return array(
            '登録の開始' => array(
                'customerRegisterOptions',
                array('shop.example', 12, 'a@example.com', false, '山田 花子'),
                '/v1/b2c/passkey/register/options',
                array(
                    'rp_id' => 'shop.example',
                    'customer_id' => '12',
                    'email' => 'a@example.com',
                    'email_verified' => false,
                    'display_name' => '山田 花子',
                ),
                true,
            ),
            '登録の完了' => array(
                'customerRegisterVerify',
                array('s1', array('id' => 'c1'), 'PC'),
                '/v1/b2c/passkey/register/verify',
                array('session_id' => 's1', 'response' => array('id' => 'c1'), 'device_name' => 'PC'),
                true,
            ),
            '認証の開始' => array(
                'customerAuthenticateOptions',
                array('shop.example'),
                '/v1/b2c/passkey/authenticate/options',
                array('rp_id' => 'shop.example'),
                false,
            ),
            '認証の検証' => array(
                'customerAuthenticateVerify',
                array('s1', 'https://shop.example/ecauth/callback.php', 'st', array('id' => 'c1'), 'ch'),
                '/v1/b2c/passkey/authenticate/verify',
                array(
                    'session_id' => 's1',
                    'redirect_uri' => 'https://shop.example/ecauth/callback.php',
                    'state' => 'st',
                    'code_challenge' => 'ch',
                    'code_challenge_method' => 'S256',
                    'response' => array('id' => 'c1'),
                ),
                false,
            ),
            '一覧' => array(
                'customerListPasskeys', array('12'), '/v1/b2c/passkey/list', array('customer_id' => '12'), true,
            ),
            '削除' => array(
                'customerDeletePasskey',
                array('12', 'c1'),
                '/v1/b2c/passkey/delete',
                array('customer_id' => '12', 'credential_id' => 'c1'),
                true,
            ),
            'メールアドレスの変更' => array(
                'customerChangeEmail',
                array('12', 'b@example.com'),
                '/v1/b2c/users/email',
                array('customer_id' => '12', 'email' => 'b@example.com'),
                true,
            ),
            '退会' => array(
                'customerDelete', array('12'), '/v1/b2c/users/delete', array('customer_id' => '12'), true,
            ),
        );
    }

    public function testCustomerCallIsNotSentWithoutFrontClient()
    {
        $helper = new RecordingHelper();
        unset($helper->config['front_client_id']);

        $result = $helper->customerListPasskeys('12');

        self::assertSame('front_client_not_configured', $result['data']['error']);
        self::assertSame(array(), $helper->requests);
    }

    /**
     * @dataProvider purposes
     */
    public function testTokenExchangeUsesClientOfPurpose($purpose, $clientId, $clientSecret)
    {
        $helper = new RecordingHelper();

        $helper->exchangePasskeyToken($purpose, 'code', 'https://shop.example/cb', 'verifier');

        parse_str($helper->requests[0]['body'], $params);
        self::assertSame('https://shop.ec-auth.io/v1/token', $helper->requests[0]['url']);
        self::assertSame($clientId, $params['client_id']);
        self::assertSame($clientSecret, $params['client_secret']);
        self::assertSame('verifier', $params['code_verifier']);
    }

    public function purposes()
    {
        return array(
            '管理者用' => array(Helper::CLIENT_ADMIN, 'admin-id', 'admin-secret'),
            'お客様用' => array(Helper::CLIENT_FRONT, 'front-id', 'front-secret'),
        );
    }

    /**
     * 一時的な障害を「存在しない Client ID」と扱うと、正しい入力を誤りとして止めてしまう。
     *
     * @dataProvider resolveFailures
     */
    public function testResolveClientKeepsFailureStatus($status, $expected)
    {
        $helper = new RecordingHelper();
        $helper->responseStatus = $status;
        $helper->responseBody = '{"error":"x"}';

        $result = $helper->resolveClient('ec-shop-1');

        self::assertFalse($result['success']);
        self::assertSame($expected, $result['status']);
    }

    public function resolveFailures()
    {
        return array(array(404, 404), array(429, 429), array(503, 503));
    }
}
