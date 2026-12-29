<?php

namespace EcAuthLogin2\Tests\Unit;

use EcAuthLogin2\Tests\Unit\Support\PasskeyHelper;
use EcAuthLogin2\Tests\Unit\Support\WithoutPageLifecycle;
use PHPUnit\Framework\TestCase;
use SC_Helper_EcAuthLogin2_CustomerEntry as Entry;
use SC_Helper_EcAuthLogin2_CustomerPasskey as Passkey;

require_once __DIR__.'/../../plugin/EcAuthLogin2/data/class/helper/SC_Helper_EcAuthLogin2_CustomerEntry.php';

class CustomerEntryTest extends TestCase
{
    /** @var PasskeyHelper */
    private $helper;

    /** @var object dtb_customer を 1 行だけ持つ */
    private $query;

    /** @var Entry */
    private $entry;

    public static function setUpBeforeClass(): void
    {
        // 本体のページクラスの読み込みに要る
        foreach (array('SITE_FRAME' => '', 'MAIN_FRAME' => '', 'PLUGIN_ACTIVATE_FLAG' => false, 'PASSWORD_MIN_LEN' => 8, 'PASSWORD_MAX_LEN' => 100) as $name => $value) {
            defined($name) || define($name, $value);
        }
    }

    protected function setUp(): void
    {
        $_SESSION = $_GET = $_POST = array();
        $this->helper = new PasskeyHelper();
        $this->query = new class {
            public $force_run = false;
            public $customer = array(
                'customer_id' => '5', 'email' => 'a@example.com', 'status' => '1', 'del_flg' => '0',
                'secret_key' => 'r1', 'ecauth_verified_email_hash' => null,
            );
            public $broken = false;

            public function getRow($cols, $table, $where, array $values)
            {
                $matches = strpos($where, 'secret_key = ?') === 0
                    ? array($this->customer['secret_key'], $this->customer['status'], $this->customer['del_flg']) === array($values[0], '1', '0')
                    : $this->customer['customer_id'] === (string) $values[0];

                return $matches ? $this->customer : array();
            }

            public function update($table, array $set, $where, array $values)
            {
                if ($this->broken) {
                    return new \stdClass();
                }
                if ((string) $values[0] !== $this->customer['customer_id']
                    || (isset($values[1]) && $values[1] !== $this->customer['email'])
                ) {
                    return 0;
                }
                $this->customer = array_merge($this->customer, $set);

                return 1;
            }
        };
        $this->entry = $this->createEntry();
    }

    protected function tearDown(): void
    {
        $_SESSION = $_GET = $_POST = array();
    }

    // 入力・確認

    public function testPasswordIsReplacedOnEachSubmit()
    {
        $passwords = array();
        foreach (array('confirm', 'complete') as $mode) {
            $_POST = array('mode' => $mode, Entry::FIELD => '1', 'password' => 'known123', 'password02' => 'known123');
            $this->entry->prepare($this->entryPage());
            self::assertTrue($this->entry->isSignup());
            self::assertSame($_POST['password'], $_POST['password02']);
            // 本体の PASSWORD_CHAR_CHECK と同じ条件
            self::assertMatchesRegularExpression('/\A(?=.*?[a-z])(?=.*?\d)[!-~]{8,100}+\z/i', $_POST['password']);
            $passwords[] = $_POST['password'];
        }
        self::assertCount(2, array_unique($passwords));
        self::assertNotContains('known123', $passwords);
    }

    public function testPasswordIsKeptWithoutSignup()
    {
        foreach (array(null, '', '0', array('1')) as $value) {
            $_POST = array('mode' => 'confirm', Entry::FIELD => $value, 'password' => 'known123', 'password02' => 'known123');
            $this->entry->prepare($this->entryPage());
            self::assertFalse($this->entry->isSignup());
            self::assertSame('known123', $_POST['password']);
        }
    }

    /**
     * @dataProvider unavailable
     */
    public function testSignupIsRejectedWhenUnavailable($confirmMail, $mobile, array $config)
    {
        $this->helper->config = array_merge($this->helper->config, $config);
        $entry = $this->createEntry($confirmMail, $mobile);
        $_POST = array('mode' => 'complete', Entry::FIELD => '1', 'password' => 'known123', 'password02' => 'known123');
        $entry->prepare($this->entryPage());

        self::assertFalse($entry->isSignupAvailable());
        self::assertFalse($entry->isSignup());
        self::assertSame('', $_POST['password'], '本体の必須チェックで止める');
        self::assertSame('', $_POST['password02']);
    }

    public function unavailable()
    {
        return array(
            '確認メールが無効' => array(false, false, array()),
            '携帯電話' => array(true, true, array()),
            'お客様用が未設定' => array(true, false, array('front_client_id' => '')),
        );
    }

    public function testPasswordIsNotShown()
    {
        $_POST = array('mode' => 'confirm', Entry::FIELD => '1');
        $page = $this->entryPage();
        $this->entry->prepare($page);
        $page->arrForm = array(
            'name01' => array('value' => '山田'),
            'password' => array('value' => $_POST['password']),
            'password02' => array('value' => $_POST['password']),
        );
        $page->passlen = '****';

        $page->tpl_mainpage = 'entry/index.tpl';
        $this->entry->finish($page);
        self::assertStringNotContainsString($_POST['password'], serialize($page->arrForm));
        self::assertArrayNotHasKey(Entry::FIELD, $page->arrForm);

        $page->tpl_mainpage = 'entry/confirm.tpl';
        $this->entry->finish($page);
        self::assertSame('1', $page->arrForm[Entry::FIELD]['value'], '次の送信に引き継ぐ');
        self::assertSame(Entry::CONFIRM_TEXT, $page->passlen);
        self::assertSame('山田', $page->arrForm['name01']['value']);
    }

    // 確認メールのリンク

    public function testActivationRecordsEmailAndGrantsCreation()
    {
        $this->activate();

        self::assertSame(hash('sha256', 'a@example.com'), $this->query->customer['ecauth_verified_email_hash']);
        $passkey = new Passkey($this->helper, $this->query);
        $token = $passkey->getEntryToken();
        self::assertSame('5', $passkey->findCustomerAfterEntry($token)['customer_id']);
        self::assertNull($passkey->findCustomerAfterEntry(null));
        self::assertNull($passkey->findCustomerAfterEntry('other'));

        // 同じブラウザで別の会員が登録すると、先に開いた画面の値は使えない
        $passkey->grantCreationAfterEntry(array('customer_id' => '6'));
        self::assertNull($passkey->findCustomerAfterEntry($token));
    }

    public function testGrantAfterEntryExpires()
    {
        $this->activate();
        $passkey = new Passkey($this->helper, $this->query);
        $token = $passkey->getEntryToken();
        $_SESSION['ecauth_customer_passkey_grant']['expires_at'] = time();

        self::assertNull($passkey->getEntryToken());
        self::assertNull($passkey->findCustomerAfterEntry($token));
    }

    public function testReauthenticationGrantIsNotUsableWithoutLogin()
    {
        $this->activate();
        $passkey = new Passkey($this->helper, $this->query);
        $token = $passkey->getEntryToken();
        $passkey->grantCreation(array('customer_id' => '5'));

        self::assertNull($passkey->getEntryToken());
        self::assertNull($passkey->findCustomerAfterEntry($token));
    }

    public function testLogoutRevokesGrant()
    {
        $page = new class extends \LC_Page_FrontParts_LoginCheck {
            use WithoutPageLifecycle;
        };
        $this->activate();
        $passkey = new Passkey($this->helper, $this->query);
        foreach (array(null, array('logout'), 'login') as $mode) {
            $_REQUEST['mode'] = $mode;
            self::assertNull(Entry::start($page));
            self::assertNotNull($passkey->getEntryToken());
        }
        $_REQUEST['mode'] = 'logout';
        Entry::start($page);
        unset($_REQUEST['mode']);

        self::assertNull($passkey->getEntryToken());
    }

    public function testWithdrawnCustomerCannotCreate()
    {
        $this->activate();
        $this->query->customer['del_flg'] = '1';
        $passkey = new Passkey($this->helper, $this->query);

        self::assertNull($passkey->findCustomerAfterEntry($passkey->getEntryToken()));
    }

    public function testNothingIsGrantedWhenActivationFails()
    {
        // 同じリンクを同時に開くと、後から処理した側では会員 ID が空になる
        foreach (array(null, '', '6') as $registered) {
            $this->activate($registered);
            self::assertNull($this->query->customer['ecauth_verified_email_hash']);
            self::assertSame(array('registered_customer_id' => $registered), $_SESSION);
            $this->query->customer['status'] = '1';
        }
    }

    public function testChangedEmailIsNotRecordedAsVerified()
    {
        $_GET = array('mode' => 'regist', 'id' => 'r1');
        $this->entry->prepare($this->registPage());
        $this->query->customer['email'] = 'b@example.com';
        $_SESSION['registered_customer_id'] = '5';
        $this->entry->onActivated();

        self::assertNull($this->query->customer['ecauth_verified_email_hash']);
    }

    public function testEmailIsRecordedWhileFrontClientIsCleared()
    {
        $this->helper->config['front_client_id'] = '';
        $this->activate();
        self::assertNull($this->query->customer['ecauth_verified_email_hash'], '一度も設定していない');

        $this->query->customer['status'] = '1';
        $this->helper->config['front_subject_client_id'] = 'front';
        $this->activate();
        self::assertNotNull($this->query->customer['ecauth_verified_email_hash']);
        self::assertArrayNotHasKey('ecauth_customer_passkey_grant', $_SESSION);
    }

    // 管理画面の会員編集

    /**
     * @dataProvider edits
     */
    public function testActivationLinkIsRenewedWhenEmailChanges(array $changes, $renewed)
    {
        $_POST = array('mode' => 'complete', 'customer_id' => '5');
        $page = $this->editPage();
        $this->entry->prepare($page);
        $this->query->customer = array_merge($this->query->customer, $changes);
        $key = $this->query->customer['secret_key'];
        $this->entry->finish($page);

        self::assertSame($renewed ? 'renewed' : $key, $this->query->customer['secret_key']);
        self::assertSame($renewed, strpos((string) $page->tpl_onload, 'window.alert(') === 0);
        self::assertFalse($this->entry->renewActivationLink(), '終わりの処理では、もう一度作り直さない');
    }

    public function edits()
    {
        return array(
            'メールアドレスを変えた' => array(array('email' => 'b@example.com'), true),
            'ほかの項目を変えた' => array(array(), false),
            '本会員にした' => array(array('email' => 'b@example.com', 'status' => '2'), false),
            '本体が作り直した' => array(array('email' => 'b@example.com', 'secret_key' => 'r2'), false),
        );
    }

    /**
     * 設定する前のリンクが残ると、設定した後に、変えた後のアドレスを確認済みにできてしまう
     */
    public function testActivationLinkIsRenewedBeforeFrontClientIsConfigured()
    {
        $this->helper->config = array_merge($this->helper->config, array('front_client_id' => '', 'front_subject_client_id' => ''));
        $_POST = array('mode' => 'complete', 'customer_id' => '5');
        $page = $this->editPage();
        $this->entry->prepare($page);
        $this->query->customer['email'] = 'b@example.com';
        $this->entry->finish($page);

        self::assertSame('renewed', $this->query->customer['secret_key']);
    }

    public function testAdminIsNotToldWhenRenewalFails()
    {
        $_POST = array('mode' => 'complete', 'customer_id' => '5');
        $page = $this->editPage();
        $this->entry->prepare($page);
        $this->query->customer['email'] = 'b@example.com';
        $this->query->broken = true;
        $this->entry->finish($page);

        self::assertSame('', (string) $page->tpl_onload);
    }

    public function testOtherPagesAreIgnored()
    {
        self::assertNull(Entry::start(new class extends \LC_Page {
            use WithoutPageLifecycle;
        }));
    }

    private function activate($registered = '5')
    {
        $_GET = array('mode' => 'regist', 'id' => 'r1');
        $this->query->customer['secret_key'] = 'r1';
        $this->entry->prepare($this->registPage());
        $this->query->customer = array_merge($this->query->customer, array('status' => '2', 'secret_key' => 'r2'));
        $_SESSION['registered_customer_id'] = $registered;
        $this->entry->onActivated();
    }

    private function createEntry($confirmMail = true, $mobile = false)
    {
        $entry = new class ($this->helper, $this->query) extends Entry {
            public $confirmMail;
            public $mobile;

            protected function hookActivation()
            {
            }

            protected function createSecretKey()
            {
                return 'renewed';
            }

            protected function isConfirmMailEnabled()
            {
                return $this->confirmMail;
            }

            protected function isMobile()
            {
                return $this->mobile;
            }

            protected function log($message)
            {
            }
        };
        $entry->confirmMail = $confirmMail;
        $entry->mobile = $mobile;

        return $entry;
    }

    private function entryPage()
    {
        return new class extends \LC_Page_Entry {
            use WithoutPageLifecycle;
            public $passlen;
        };
    }

    private function registPage()
    {
        return new class extends \LC_Page_Regist {
            use WithoutPageLifecycle;
        };
    }

    private function editPage()
    {
        return new class extends \LC_Page_Admin_Customer_Edit {
            use WithoutPageLifecycle;
        };
    }
}
