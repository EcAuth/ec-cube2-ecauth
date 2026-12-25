<?php

namespace EcAuthLogin2\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SC_Helper_EcAuthLogin2 as Helper;
use SC_Helper_EcAuthLogin2_FrontClient as FrontClient;

/**
 * お客様用 Client の入力の判定。4 系プラグインの FrontClientPolicy と同じ規則であることを固定する。
 */
class FrontClientTest extends TestCase
{
    private const HEX = '0123456789abcdef0123456789abcdef';

    /**
     * @dataProvider clientIds
     */
    public function testDetectPurpose($clientId, $tenantName, $expected)
    {
        self::assertSame($expected, FrontClient::detectPurpose($clientId, $tenantName));
    }

    public function clientIds()
    {
        return array(
            '管理者用' => array('ec-shop-'.self::HEX, null, Helper::CLIENT_ADMIN),
            'お客様用' => array('ec-shop-front-'.self::HEX, null, Helper::CLIENT_FRONT),
            '前後の空白は無視する' => array(' ec-shop-front-'.self::HEX."\n", null, Helper::CLIENT_FRONT),
            '-front で終わる組織の管理者用' => array('ec-my-front-'.self::HEX, 'my-front', Helper::CLIENT_ADMIN),
            '-front で終わる組織のお客様用' => array('ec-my-front-front-'.self::HEX, 'my-front', Helper::CLIENT_FRONT),
            '組織コードが違っていても形で判定する' => array('ec-shop-front-'.self::HEX, 'other', Helper::CLIENT_FRONT),
            '手動で作った Client' => array('778c0db5b651d779dbf1139507591c41', null, null),
            '桁数が違う' => array('ec-shop-front-0123', null, null),
            '空' => array('', null, null),
            'null' => array(null, null, null),
        );
    }

    /**
     * @dataProvider tenants
     */
    public function testCheckTenant(array $admin, array $front, $baseUrl, $expected)
    {
        self::assertSame($expected, FrontClient::checkTenant($admin, $front, $baseUrl));
    }

    public function tenants()
    {
        $shop = array('success' => true, 'status' => 200, 'base_url' => 'https://shop.ec-auth.io');
        $shopVariant = array('success' => true, 'status' => 200, 'base_url' => 'https://SHOP.ec-auth.io/');
        $other = array('success' => true, 'status' => 200, 'base_url' => 'https://other.ec-auth.io');
        $notFound = array('success' => false, 'status' => 404);
        $failed = array('success' => false, 'status' => 500);

        return array(
            '同じ接続先' => array($shop, $shop, 'https://shop.ec-auth.io', FrontClient::TENANT_MATCH),
            '表記ゆれは同じとみなす' => array($shop, $shopVariant, 'https://shop.ec-auth.io', FrontClient::TENANT_MATCH),
            '保存する URL が違っても解決結果どうしを比べる' => array($shop, $shop, 'https://dev.example', FrontClient::TENANT_MATCH),
            '別の接続先' => array($shop, $other, 'https://shop.ec-auth.io', FrontClient::TENANT_MISMATCH),
            '管理者用を解決できなければ URL と比べる' => array($failed, $other, 'https://shop.ec-auth.io', FrontClient::TENANT_MISMATCH),
            'お客様用だけ見つからない' => array($shop, $notFound, 'https://shop.ec-auth.io', FrontClient::TENANT_NOT_FOUND),
            'どちらも見つからない' => array($notFound, $notFound, 'https://dev.example', FrontClient::TENANT_UNVERIFIED),
            '通信の失敗' => array($shop, $failed, 'https://shop.ec-auth.io', FrontClient::TENANT_UNVERIFIED),
        );
    }
}
