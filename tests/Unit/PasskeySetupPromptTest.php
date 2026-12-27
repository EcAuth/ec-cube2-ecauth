<?php

namespace EcAuthLogin2\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SC_Helper_EcAuthLogin2_PasskeySetupPrompt as Prompt;

require_once __DIR__.'/../../plugin/EcAuthLogin2/data/class/helper/SC_Helper_EcAuthLogin2_PasskeySetupPrompt.php';

/**
 * パスワードでログインした直後に、パスキーの設定を勧めるかどうか。
 *
 * 勧めるときは、同時にパスキーを作る許可も出す。条件が広がると、勧めていない会員の
 * ログインにまで許可を出すことになるので、判定表をここで固定する。
 */
class PasskeySetupPromptTest extends TestCase
{
    protected function tearDown(): void
    {
        $_SESSION = array();
    }

    /**
     * @dataProvider cases
     */
    public function testShouldPrompt($expected, $available, $supported, $toMypage, $linked, $postponed)
    {
        self::assertSame($expected, Prompt::shouldPrompt($available, $supported, $toMypage, $linked, $postponed));
    }

    public function cases()
    {
        return array(
            'パスキーを持たない会員が、対応したブラウザでマイページにログインした' => array(true, true, true, true, false, false),
            'お客様用の接続設定が済んでいない' => array(false, false, true, true, false, false),
            '対応していないブラウザ' => array(false, true, false, true, false, false),
            'ログインの後にマイページ以外へ進む（商品ページのログインブロックなど）' => array(false, true, true, false, false, false),
            'パスキーを作ったことがある' => array(false, true, true, true, true, false),
            '「今はしない」を選んでから 30 日が過ぎていない' => array(false, true, true, true, false, true),
        );
    }

    public function testTargetIsUsedOnce()
    {
        self::assertSame('mypage/', Prompt::takeTarget(), '覚えていなければマイページ');

        Prompt::rememberTarget('mypage/favorite.php');
        self::assertSame('mypage/favorite.php', Prompt::takeTarget());
        self::assertSame('mypage/', Prompt::takeTarget());
    }

    public function testLaterIsRememberedFor30Days()
    {
        self::assertSame(30 * 24 * 60 * 60, Prompt::LATER_SECONDS);
    }
}
