<?php

namespace EcAuthLogin2\Tests\Unit;

use EcAuthLogin2;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../../plugin/EcAuthLogin2/EcAuthLogin2.php';

defined('ROOT_URLPATH') || define('ROOT_URLPATH', '/shop/');

/**
 * 店舗の画面へ差し込む部品のうち、本体に触れずに確かめられるもの。
 */
class CustomerPasskeyScreenTest extends TestCase
{
    public function testNaviItemIsAddedToEachTemplate()
    {
        $item = '<li class="nav_ecauth_passkey"><a href="'.ROOT_URLPATH.'mypage/ecauth_passkey.php" class="" rel="external">パスキー</a></li>';

        // PC と、スマートフォン
        foreach (array('<ul class="mynavi_list clearfix">', "<nav id=\"mypage_nav\">\n<ul>") as $open) {
            self::assertStringEndsWith(
                $open.'<li>1</li>'.$item.'</ul><ul></ul>',
                EcAuthLogin2::insertMypageNaviItem('<ul><li>他</li></ul>'.$open.'<li>1</li></ul><ul></ul>', false)
            );
        }
        self::assertStringContainsString('class="selected"', EcAuthLogin2::insertMypageNaviItem($open.'</ul>', true));
        self::assertSame('<ul></ul>', EcAuthLogin2::insertMypageNaviItem('<ul></ul>', false), 'ナビが無ければ変えない');
    }

    /**
     * @dataProvider requestUris
     */
    public function testReturnPathStaysInMypage($path, $expected)
    {
        self::assertSame($expected, EcAuthLogin2::toReturnPath($path));
    }

    public function requestUris()
    {
        return array(
            '購入履歴の詳細' => array(ROOT_URLPATH.'mypage/history.php?order_id=1', 'mypage/history.php?order_id=1'),
            'マイページ以外' => array(ROOT_URLPATH.'cart/', 'mypage/'),
            '別のホスト' => array('//evil.example/mypage/', 'mypage/'),
            'URL' => array('https://evil.example/mypage/', 'mypage/'),
            'バックスラッシュ' => array(ROOT_URLPATH.'mypage/\\evil', 'mypage/'),
            '改行' => array(ROOT_URLPATH."mypage/\r\nX: 1", 'mypage/'),
            '空' => array('', 'mypage/'),
        );
    }

    /**
     * 会員登録の確認メールは、画面と同じ $objPage で本文と件名が描画される。
     *
     * @dataProvider mailSources
     */
    public function testMailIsNotChanged($source, $filename)
    {
        $objPage = new \stdClass();
        $objPage->tpl_mainpage = 'entry/index.tpl';
        $actual = $source;
        (new EcAuthLogin2(array()))->outputfilterTransform($actual, $objPage, $filename);

        self::assertSame($source, $actual);
    }

    /**
     * @testWith ["<!DOCTYPE html>\n<title>店舗</title><p>本文"]
     *           ["<HTML lang=\"ja\"><p>本文"]
     *           ["<body class=\"a\"><p>本文</body>"]
     */
    public function testThemeMayOmitTags($source)
    {
        self::assertTrue(EcAuthLogin2::isScreen($source, 'site_frame.tpl'));
    }

    public function mailSources()
    {
        return array(
            '本文' => array("下記URLにアクセスしてください。\n", 'mail_templates/customer_mail.tpl'),
            '件名' => array('【店舗】会員登録のご確認', 'mail_templates/mail_title.tpl'),
            'ほかのプラグインのメール' => array("本文\n", 'plg_other_mail.tpl'),
            'HTML メール' => array('<html><body>本文</body></html>', 'mail_templates/customer_mail.tpl'),
        );
    }

    /**
     * @testWith ["login"]
     *           ["entry"]
     *           ["regist"]
     */
    public function testSettingsCannotBreakOutOfScript($name)
    {
        $html = EcAuthLogin2::renderFrontPart($name, array('csrfToken' => '</script><b>\''));

        self::assertStringNotContainsString(EcAuthLogin2::PLACEHOLDER_FRONT_SETTINGS, $html);
        self::assertStringNotContainsString('</script><b>', $html);
        self::assertSame(1, preg_match('/var SETTINGS = (.+);/', $html, $matches));
        self::assertSame(array('csrfToken' => '</script><b>\''), json_decode($matches[1], true));
    }
}
