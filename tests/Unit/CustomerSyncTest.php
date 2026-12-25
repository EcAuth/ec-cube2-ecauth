<?php

namespace EcAuthLogin2\Tests\Unit;

use EcAuthLogin2\Tests\Unit\Support\PasskeyHelper;
use EcAuthLogin2\Tests\Unit\Support\SqliteQuery;
use EcAuthLogin2\Tests\Unit\Support\WithoutPageLifecycle;
use PHPUnit\Framework\TestCase;
use SC_Helper_EcAuthLogin2_CustomerSync as Sync;

/**
 * @requires extension pdo_sqlite
 */
class CustomerSyncTest extends TestCase
{
    private const EMAIL_API = '/v1/b2c/users/email';
    private const DELETE_API = '/v1/b2c/users/delete';

    /** @var PasskeyHelper */
    private $helper;

    /** @var SqliteQuery */
    private $query;

    /** @var Sync */
    private $sync;

    protected function setUp(): void
    {
        $this->helper = new class extends PasskeyHelper {
            public function getConfig()
            {
                return \SC_Helper_EcAuthLogin2::getConfig();
            }
        };
        $this->query = new SqliteQuery();
        $this->query->insert('dtb_plugin', array('plugin_code' => 'EcAuthLogin2'));
        $this->configure(array('front_subject_client_id' => 'front-id'));
        $this->query->insert('dtb_customer', array('customer_id' => 1, 'email' => 'a@example.com', 'ecauth_subject' => 'sub-1'));
        $this->query->insert('dtb_customer', array('customer_id' => 2, 'email' => 'b@example.com'));
        $this->sync = $this->createSync();
    }

    protected function tearDown(): void
    {
        $_POST = array();
        $_REQUEST = array();
        $_SESSION = array();
    }

    public function testEmailChangeIsSentAndRemoved()
    {
        $this->sync->watch(1);
        $this->updateCustomer(1, array('email' => 'new@example.com'));
        $this->sync->finish();

        $body = $this->helper->lastBody(self::EMAIL_API);
        self::assertSame(array('1', 'new@example.com', 'front-id'), array($body['customer_id'], $body['email'], $body['client_id']));
        self::assertSame(array(), $this->pending());
    }

    public function testWithdrawalIsSentAndUnlinked()
    {
        $this->sync->watch(1);
        // 退会と同時にメールアドレスも変わっていたら、退会だけを送る
        $this->updateCustomer(1, array('del_flg' => 1, 'email' => 'x@example.com'));
        $this->sync->finish();

        self::assertCount(1, $this->helper->requests);
        self::assertSame('1', $this->helper->lastBody(self::DELETE_API)['customer_id']);
        self::assertSame(array(), $this->pending());
        self::assertNull($this->customer(1)['ecauth_subject']);
    }

    public function testNothingIsRecordedWithoutRelevantChange()
    {
        $this->sync->watch(1);
        $this->sync->watch(2);
        // パスキーを使っていない会員のメールアドレスは送らない
        $this->updateCustomer(2, array('email' => 'new@example.com'));
        $this->sync->finish();

        self::assertSame(array(), $this->helper->requests);
        self::assertSame(array(), $this->pending());
    }

    public function testWithdrawalWithoutSubjectIsSent()
    {
        $this->sync->watch(2);
        $this->updateCustomer(2, array('del_flg' => 1));
        $this->sync->finish();

        self::assertSame('2', $this->helper->lastBody(self::DELETE_API)['customer_id']);
    }

    public function testMissedWithdrawalIsPickedUpOnce()
    {
        $this->updateCustomer(1, array('del_flg' => 1));
        $this->helper->responses[self::DELETE_API] = array(503, array());
        $this->sync->finish();
        $this->sync->finish();

        self::assertCount(1, $this->helper->requests, '次の時刻までは送り直さない');
        self::assertCount(1, $this->pending(), '送れていない間に、同じ退会を重ねて記録しない');
        self::assertSame('sub-1', $this->customer(1)['ecauth_subject']);

        $this->helper->responses[self::DELETE_API] = array(200, array());
        $this->query->update('plg_ecauth_customer_sync', array('next_attempt_at' => time()), 'customer_id = ?', array(1));
        $this->sync->finish();
        $this->sync->finish();
        self::assertCount(2, $this->helper->requests);
        self::assertSame(array(), $this->pending());
    }

    public function testMissedWithdrawalOfAnotherClientIsNotSent()
    {
        $this->updateCustomer(1, array('del_flg' => 1));
        $this->configure(array('front_subject_client_id' => 'old-id'));
        $this->sync->finish();

        self::assertSame(array(), $this->pending());
    }

    public function testFailureIsScheduledAndStopsTheRest()
    {
        $this->helper->responses[self::EMAIL_API] = array(500, array());
        $this->record(1, Sync::ACTION_EMAIL);
        $this->record(2, Sync::ACTION_EMAIL);
        $this->sync->finish();

        self::assertCount(1, $this->helper->requests);
        $attempts = array_column($this->pending(), 'attempts');
        sort($attempts);
        self::assertSame(array(0, 1), array_map('intval', $attempts));

        $this->helper->responses[self::EMAIL_API] = array(200, array());
        $this->sync->finish();
        self::assertCount(2, $this->helper->requests, '次の機会には残りが先に送られる');
        self::assertCount(1, $this->pending());
    }

    public function testStateIsCheckedUnderLock()
    {
        $this->updateCustomer(1, array('del_flg' => 1));
        $this->query->onLock = function () {
            $this->updateCustomer(1, array('del_flg' => 0));
        };
        $this->sync->finish();

        self::assertSame(array(), $this->helper->requests, '退会を取り消された会員のパスキーを消さない');
        self::assertSame(array(), $this->pending());
        self::assertSame('sub-1', $this->customer(1)['ecauth_subject']);
    }

    public function testClientChangedWhileWaitingForLock()
    {
        $this->record(1, Sync::ACTION_EMAIL);
        $this->query->onLock = function () {
            $this->configure(array('front_client_id' => 'other-id'));
        };
        $this->sync->finish();

        self::assertSame(array(), $this->helper->requests);
        self::assertCount(1, $this->pending());
    }

    public function testClientChangedAfterCheckIsNotUsed()
    {
        $this->record(1, Sync::ACTION_EMAIL);
        $this->query->onLock = function () {
            $this->query->onConfigRead = function () {
                $this->configure(array('front_client_id' => 'other-id', 'front_client_secret' => 'other-secret'));
            };
        };
        $this->sync->finish();

        $body = $this->helper->lastBody(self::EMAIL_API);
        self::assertSame(array('front-id', 'front-secret'), array($body['client_id'], $body['client_secret']));
    }

    public function testMissedWithdrawalIsRecordedForTheClientItWasFoundFor()
    {
        $this->updateCustomer(1, array('del_flg' => 1));
        $this->query->onConfigRead = function () {
            $this->configure(array('front_client_id' => 'other-id', 'front_subject_client_id' => 'other-id'));
        };
        $this->sync->finish();

        self::assertSame(array('front-id'), array_column($this->pending(), 'front_client_id'));
        self::assertSame(array(), $this->helper->requests);
    }

    public function testInterruptedResponseIsNotSuccess()
    {
        $this->updateCustomer(1, array('del_flg' => 1));
        $this->helper->responses[self::DELETE_API] = array(200, array('error' => 'request_failed'));
        $this->sync->finish();

        self::assertCount(1, $this->pending());
        self::assertSame('sub-1', $this->customer(1)['ecauth_subject']);
    }

    public function testChangesAreKeptWhileFrontClientIsEmpty()
    {
        $this->configure(array('front_client_id' => ''));
        $this->sync->watch(1);
        $this->updateCustomer(1, array('email' => 'new@example.com'));
        $this->sync->finish();
        self::assertSame(array(), $this->helper->requests);
        self::assertSame(array('front-id'), array_column($this->pending(), 'front_client_id'));

        $this->configure(array('front_client_id' => 'front-id'));
        $this->sync->finish();
        self::assertSame(array(), $this->pending());
    }

    public function testNothingIsRecordedInShopThatNeverConfigured()
    {
        $this->configure(array('front_client_id' => ''));
        $this->configure(array('front_subject_client_id' => null));
        $this->sync->watch(1);
        $this->updateCustomer(1, array('del_flg' => 1));
        $this->sync->finish();

        self::assertSame(array(), $this->pending());
    }

    public function testUncommittedChangeIsIgnored()
    {
        $this->sync->watch(1);
        $this->query->begin();
        $this->updateCustomer(1, array('del_flg' => 1));
        $this->sync->finish();
        $this->query->rollback();

        self::assertSame(array(), $this->helper->requests);
        self::assertSame(array(), $this->pending());
    }

    /**
     * @dataProvider brokenSql
     */
    public function testDatabaseFailureLeavesTheRecord($sql)
    {
        $this->record(1, Sync::ACTION_DELETE);
        $this->updateCustomer(1, array('del_flg' => 1));
        $this->query->broken = $sql;
        $this->sync->finish();
        $this->query->broken = null;

        self::assertCount(1, $this->pending());
        self::assertSame('sub-1', $this->customer(1)['ecauth_subject']);
        self::assertFalse($this->query->inTransaction());
    }

    public function brokenSql()
    {
        return array(
            '設定を読めない' => array('SELECT free_field1'),
            '会員を読めない' => array('SELECT email'),
            '紐付けを外せない' => array('UPDATE dtb_customer'),
            '記録を消せない' => array('DELETE FROM plg_ecauth_customer_sync'),
            '次の時刻を書けない' => array('UPDATE plg_ecauth_customer_sync'),
        );
    }

    public function testRetryDelay()
    {
        self::assertSame(
            array(60, 240, 960, 3840, 15360, 61440, 86400, 86400),
            array_map(array(Sync::class, 'retryDelay'), array(1, 2, 3, 4, 5, 6, 7, 1000))
        );
    }

    /**
     * @dataProvider targets
     */
    public function testResolveTarget($objPage, array $post, $expected)
    {
        $_SESSION = array('customer' => array('customer_id' => '7'));
        $_POST = $post;
        $_REQUEST = $post;

        self::assertSame($expected, Sync::resolveTarget($objPage));
    }

    /**
     * 対象でない画面では、mode が配列でも落ちない。
     */
    public function testResolveTargetIgnoresArrayModeOnOtherPages()
    {
        $_REQUEST = array('mode' => array('x'));
        $objPage = $this->targets()['関係の無い画面'][0];

        self::assertNull(Sync::resolveTarget($objPage));
    }

    public function targets()
    {
        // 本体のページクラスの読み込みに要る
        defined('SITE_FRAME') || define('SITE_FRAME', '');
        defined('MAIN_FRAME') || define('MAIN_FRAME', '');
        defined('PLUGIN_ACTIVATE_FLAG') || define('PLUGIN_ACTIVATE_FLAG', false);
        $refusal = new class extends \LC_Page_Mypage_Refusal {
            use WithoutPageLifecycle;
        };
        $change = new class extends \LC_Page_Mypage_Change {
            use WithoutPageLifecycle;
        };
        $edit = new class extends \LC_Page_Admin_Customer_Edit {
            use WithoutPageLifecycle;
        };
        $list = new class extends \LC_Page_Admin_Customer {
            use WithoutPageLifecycle;
        };
        $other = new class extends \LC_Page {
            use WithoutPageLifecycle;
        };

        return array(
            '退会' => array($refusal, array('mode' => 'complete'), 7),
            '退会の確認画面' => array($refusal, array('mode' => 'confirm'), null),
            '会員情報の変更' => array($change, array('mode' => 'complete'), 7),
            '管理画面の編集' => array($edit, array('mode' => 'complete', 'customer_id' => '5'), 5),
            '管理画面の新規登録' => array($edit, array('mode' => 'complete', 'customer_id' => ''), null),
            '管理画面の削除' => array($list, array('mode' => 'delete', 'edit_customer_id' => '5'), 5),
            '管理画面の検索' => array($list, array('mode' => 'search', 'edit_customer_id' => '5'), null),
            '数でない ID' => array($list, array('mode' => 'delete', 'edit_customer_id' => array('5')), null),
            '関係の無い画面' => array($other, array('mode' => 'complete', 'customer_id' => '5'), null),
        );
    }

    private function createSync()
    {
        return new class ($this->helper, $this->query) extends Sync {
            protected function finishResponse()
            {
            }

            protected function limitLockWait()
            {
            }

            protected function log($message)
            {
            }
        };
    }

    private function configure(array $values)
    {
        $this->helper->config = array_merge($this->helper->config, $values);
        $this->query->update('dtb_plugin', array('free_field1' => json_encode($this->helper->config)), 'plugin_code = ?', array('EcAuthLogin2'));
    }

    private function record($customerId, $action)
    {
        $this->query->insert('plg_ecauth_customer_sync', array(
            'sync_id' => 'id'.$customerId,
            'front_client_id' => 'front-id',
            'customer_id' => $customerId,
            'action' => $action,
        ));
    }

    private function updateCustomer($customerId, array $set)
    {
        $this->query->update('dtb_customer', $set, 'customer_id = ?', array($customerId));
    }

    private function customer($customerId)
    {
        return $this->query->getAll('SELECT * FROM dtb_customer WHERE customer_id = ?', array($customerId))[0];
    }

    private function pending()
    {
        return $this->query->getAll('SELECT * FROM plg_ecauth_customer_sync');
    }
}
