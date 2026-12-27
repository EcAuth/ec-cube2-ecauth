<?php

namespace EcAuthLogin2\Tests\Unit;

use EcAuthLogin2\Tests\Unit\Support\FakeCustomerQuery;
use EcAuthLogin2\Tests\Unit\Support\PasskeyHelper;
use PHPUnit\Framework\TestCase;
use SC_Helper_EcAuthLogin2_CustomerPasskey as Passkey;

class CustomerPasskeyTest extends TestCase
{
    private const REDIRECT_URI = 'https://shop.example/ecauth/callback.php';

    /** @var PasskeyHelper */
    private $helper;

    /** @var FakeCustomerQuery */
    private $query;

    /** @var Passkey */
    private $passkey;

    protected function setUp(): void
    {
        $_SESSION = array();
        $this->helper = new PasskeyHelper();
        $this->helper->responses = array(
            '/v1/b2c/passkey/authenticate/options' => array(200, array('session_id' => 's1', 'options' => array('challenge' => 'c'))),
            '/v1/b2c/passkey/authenticate/verify' => array(200, array('redirect_url' => self::REDIRECT_URI.'?code=code1')),
            '/v1/b2c/passkey/register/options' => $this->registerOptions('sub-1'),
            '/v1/b2c/passkey/register/verify' => array(200, array('subject' => 'sub-1', 'credential_id' => 'cred-1')),
            '/v1/token' => array(200, array('id_token' => 'sub-1')),
        );
        $this->query = new FakeCustomerQuery(array(
            $this->customer('1', 'sub-1'),
            $this->customer('2', null),
        ));
        $this->passkey = new class ($this->helper, $this->query) extends Passkey {
            protected function log($message)
            {
            }
        };
    }

    protected function tearDown(): void
    {
        $_SESSION = array();
    }

    public function testIsAvailableOnlyWithAllFrontSettings()
    {
        self::assertTrue($this->passkey->isAvailable());
        foreach (array('ecauth_base_url', 'front_client_id', 'front_client_secret') as $key) {
            $helper = new PasskeyHelper();
            $helper->config[$key] = '';
            self::assertFalse((new Passkey($helper, $this->query))->isAvailable(), $key);
        }
    }

    public function testLoginFlow()
    {
        $options = $this->passkey->beginLogin('shop.example', 'shopping');
        self::assertSame(array('status' => 200, 'body' => array('challenge' => 'c')), $options, 'session_id は渡さない');

        $result = $this->passkey->verifyLogin(array('id' => 'c1'), self::REDIRECT_URI);
        self::assertSame(200, $result['status']);
        $sent = $this->helper->lastBody('/v1/b2c/passkey/authenticate/verify');
        self::assertSame('s1', $sent['session_id']);

        self::assertNull($this->passkey->takeCallback('other'), 'state が違えば取り出せない');
        self::assertNull($this->passkey->takeCallback(array($sent['state'])));
        $callback = $this->passkey->takeCallback($sent['state']);
        self::assertSame('shopping', $callback['screen']);
        self::assertSame(
            $sent['code_challenge'],
            rtrim(strtr(base64_encode(hash('sha256', $callback['code_verifier'], true)), '+/', '-_'), '=')
        );
        self::assertNull($this->passkey->takeCallback($sent['state']), '1 回だけ使える');

        $customer = $this->passkey->resolveCustomer('code1', self::REDIRECT_URI, $callback['code_verifier']);
        self::assertSame('1', $customer['customer_id']);
    }

    public function testUnknownScreenFallsBackToMypage()
    {
        $this->passkey->beginLogin('shop.example', array('shopping'));
        $this->passkey->verifyLogin(array(), self::REDIRECT_URI);
        $sent = $this->helper->lastBody('/v1/b2c/passkey/authenticate/verify');

        self::assertSame('mypage', $this->passkey->takeCallback($sent['state'])['screen']);
    }

    public function testLoginCeremonyIsUsedOnce()
    {
        self::assertSame('session_expired', $this->passkey->verifyLogin(array(), self::REDIRECT_URI)['body']['error']);
        $this->passkey->beginLogin('shop.example', null);
        $this->passkey->verifyLogin(array(), self::REDIRECT_URI);
        self::assertSame('session_expired', $this->passkey->verifyLogin(array(), self::REDIRECT_URI)['body']['error']);
    }

    public function testEcAuthErrorsAreSanitized()
    {
        $this->helper->responses['/v1/b2c/passkey/authenticate/verify'] = array(400, array('error' => 'unknown_credential'));
        $this->passkey->beginLogin('shop.example', null);
        self::assertSame(
            array('status' => 400, 'body' => array('error' => 'unknown_credential')),
            $this->passkey->verifyLogin(array(), self::REDIRECT_URI)
        );

        $this->helper->responses['/v1/b2c/passkey/authenticate/options'] = array(500, array('error' => 'Could not connect: shop'));
        self::assertSame(
            array('status' => 500, 'body' => array('error' => 'server_error')),
            $this->passkey->beginLogin('shop.example', null)
        );
    }

    public function testVerifyWithoutRedirectUrlIsAnError()
    {
        $this->helper->responses['/v1/b2c/passkey/authenticate/verify'] = array(200, array());
        $this->passkey->beginLogin('shop.example', null);
        self::assertSame(502, $this->passkey->verifyLogin(array(), self::REDIRECT_URI)['status']);
    }

    /**
     * @dataProvider customersThatCannotLogIn
     */
    public function testResolveCustomerRejects(array $customers)
    {
        $this->query->customers = $customers;
        self::assertNull($this->passkey->resolveCustomer('code1', self::REDIRECT_URI, 'v'));
    }

    public function customersThatCannotLogIn()
    {
        return array(
            '該当なし' => array(array($this->customer('1', 'sub-9'))),
            '仮会員' => array(array($this->customer('1', 'sub-1', array('status' => '1')))),
            '退会済み' => array(array($this->customer('1', 'sub-1', array('del_flg' => '1')))),
            '1 件に決まらない' => array(array($this->customer('1', 'sub-1'), $this->customer('2', 'sub-1'))),
        );
    }

    public function testReauthenticationGrantsOnlyOwnPasskey()
    {
        $own = $this->query->customers[0];
        $other = $this->customer('2', 'sub-2');

        $this->passkey->beginReauthentication('shop.example');
        self::assertSame(
            array('status' => 403, 'body' => array('error' => 'reauthentication_failed')),
            $this->passkey->verifyReauthentication($other, array(), self::REDIRECT_URI)
        );
        self::assertFalse($this->passkey->isCreationGranted($other));

        $this->passkey->beginReauthentication('shop.example');
        self::assertSame(200, $this->passkey->verifyReauthentication($own, array(), self::REDIRECT_URI)['status']);
        self::assertTrue($this->passkey->isCreationGranted($own));
        self::assertFalse($this->passkey->isCreationGranted($other), '会員を固定する');
    }

    public function testCustomerWithoutSubjectCannotReauthenticate()
    {
        $this->helper->responses['/v1/token'] = array(200, array('id_token' => ''));
        $this->passkey->beginReauthentication('shop.example');
        self::assertSame(
            403,
            $this->passkey->verifyReauthentication($this->query->customers[1], array(), self::REDIRECT_URI)['status']
        );
    }

    public function testGrantExpires()
    {
        $customer = $this->query->customers[0];
        $this->passkey->grantCreation($customer);
        $_SESSION['ecauth_customer_passkey_grant']['expires_at'] = time();
        self::assertFalse($this->passkey->isCreationGranted($customer));
        self::assertSame('reauthentication_required', $this->passkey->beginRegistration($customer, 'shop.example')['body']['error']);
    }

    public function testRegistrationLinksSubjectAndUsesUpGrant()
    {
        $this->helper->responses['/v1/b2c/passkey/register/options'] = $this->registerOptions('sub-2');
        $this->helper->responses['/v1/b2c/passkey/register/verify'] = array(200, array('subject' => 'sub-2', 'credential_id' => 'cred-2'));
        $customer = $this->query->customers[1];
        $this->passkey->grantCreation($customer);

        self::assertSame(200, $this->passkey->beginRegistration($customer, 'shop.example')['status']);
        $sent = $this->helper->lastBody('/v1/b2c/passkey/register/options');
        self::assertSame('2', $sent['customer_id']);
        self::assertSame('山田 花子', $sent['display_name']);
        self::assertFalse($sent['email_verified']);

        self::assertSame(200, $this->passkey->verifyRegistration($customer, array(), 'PC')['status']);
        self::assertSame('sub-2', $this->query->customers[1]['ecauth_subject']);
        self::assertFalse($this->passkey->isCreationGranted($customer));
    }

    public function testFailedRegistrationKeepsGrant()
    {
        $this->helper->responses['/v1/b2c/passkey/register/verify'] = array(400, array('error' => 'invalid_request'));
        $customer = $this->query->customers[0];
        $this->passkey->grantCreation($customer);
        $this->passkey->beginRegistration($customer, 'shop.example');
        self::assertSame(400, $this->passkey->verifyRegistration($customer, array(), 'PC')['status']);
        self::assertTrue($this->passkey->isCreationGranted($customer));
    }

    public function testEmailIsVerifiedOnlyWhileUnchanged()
    {
        $customer = $this->customer('1', 'sub-1', array('ecauth_verified_email_hash' => hash('sha256', 'a1@example.com')));
        $this->passkey->grantCreation($customer);

        $this->passkey->beginRegistration($customer, 'shop.example');
        self::assertTrue($this->helper->lastBody('/v1/b2c/passkey/register/options')['email_verified']);

        $customer['email'] = 'changed@example.com';
        $this->passkey->beginRegistration($customer, 'shop.example');
        self::assertFalse($this->helper->lastBody('/v1/b2c/passkey/register/options')['email_verified']);
    }

    public function testRegistrationStopsWhenAnotherCustomerUsesSubject()
    {
        $customer = $this->query->customers[1];
        $this->passkey->grantCreation($customer);

        self::assertSame(
            array('status' => 409, 'body' => array('error' => 'subject_in_use')),
            $this->passkey->beginRegistration($customer, 'shop.example')
        );
    }

    public function testPasskeyIsDeletedWhenSubjectIsTakenDuringRegistration()
    {
        $this->helper->responses['/v1/b2c/passkey/register/options'] = $this->registerOptions('sub-2');
        $customer = $this->query->customers[1];
        $this->passkey->grantCreation($customer);
        $this->passkey->beginRegistration($customer, 'shop.example');

        // 検証の応答は、会員 1 が使っている sub-1
        self::assertSame(409, $this->passkey->verifyRegistration($customer, array(), 'PC')['status']);
        self::assertSame('cred-1', $this->helper->lastBody('/v1/b2c/passkey/delete')['credential_id']);
        self::assertNull($this->query->customers[1]['ecauth_subject']);
    }

    /**
     * @dataProvider writesOfLink
     */
    public function testPasskeyIsDeletedWhenSubjectCannotBeSaved($where)
    {
        $this->helper->responses['/v1/b2c/passkey/register/options'] = $this->registerOptions('sub-1');
        $this->query->customers[0]['ecauth_subject'] = null;
        $customer = $this->query->customers[1];
        $this->passkey->grantCreation($customer);
        $this->passkey->beginRegistration($customer, 'shop.example');
        $this->query->brokenWhere = $where;

        self::assertSame(409, $this->passkey->verifyRegistration($customer, array(), 'PC')['status']);
        self::assertSame('cred-1', $this->helper->lastBody('/v1/b2c/passkey/delete')['credential_id']);
    }

    public function writesOfLink()
    {
        return array(
            '退会した会員から外す' => array('ecauth_subject = ? AND del_flg = 1'),
            '会員に保存する' => array('customer_id = ?'),
        );
    }

    public function testSubjectOfWithdrawnCustomerIsTakenOver()
    {
        $this->query->customers[0]['del_flg'] = '1';
        $customer = $this->query->customers[1];
        $this->passkey->grantCreation($customer);

        self::assertSame(200, $this->passkey->beginRegistration($customer, 'shop.example')['status']);
        self::assertSame(200, $this->passkey->verifyRegistration($customer, array(), 'PC')['status']);
        self::assertNull($this->query->customers[0]['ecauth_subject']);
        self::assertSame('sub-1', $this->query->customers[1]['ecauth_subject']);
    }

    public function testListRestoresLinkAndReportsFailure()
    {
        $customer = $this->query->customers[1];
        $passkeys = array(array('credential_id' => 'c'));
        $this->helper->responses['/v1/b2c/passkey/list'] = array(200, array('subject' => 'sub-2', 'passkeys' => array()));
        self::assertSame(array(), $this->passkey->listPasskeys($customer));
        self::assertNull($this->query->customers[1]['ecauth_subject']);

        $this->helper->responses['/v1/b2c/passkey/list'] = array(200, array('subject' => 'sub-2', 'passkeys' => $passkeys));
        self::assertSame($passkeys, $this->passkey->listPasskeys($customer));
        self::assertSame('sub-2', $this->query->customers[1]['ecauth_subject']);

        $this->helper->responses['/v1/b2c/passkey/list'] = array(500, array());
        self::assertNull($this->passkey->listPasskeys($customer));
    }

    public function testDeleteTreatsMissingPasskeyAsDeleted()
    {
        foreach (array(200 => true, 204 => true, 404 => true, 500 => false) as $status => $expected) {
            $this->helper->responses['/v1/b2c/passkey/delete'] = array($status, array());
            self::assertSame($expected, $this->passkey->deletePasskey($this->query->customers[0], 'c'), (string) $status);
        }
    }

    private function registerOptions($subject)
    {
        return array(200, array(
            'session_id' => 'r1',
            'options' => array('user' => array('id' => rtrim(strtr(base64_encode($subject), '+/', '-_'), '='))),
        ));
    }

    public function testFindCustomerByLoginEmail()
    {
        $found = $this->passkey->findCustomerByLoginEmail(' A2@Example.com ');
        self::assertSame('2', $found['customer_id'], '本体と同じく、前後の空白と大文字小文字を区別しない');

        self::assertNull($this->passkey->findCustomerByLoginEmail('nobody@example.com'));
        self::assertNull($this->passkey->findCustomerByLoginEmail(''));
        self::assertNull($this->passkey->findCustomerByLoginEmail(array('a2@example.com')));

        $this->query->customers[] = $this->customer('3', null, array('email' => 'a2@example.com'));
        self::assertNull($this->passkey->findCustomerByLoginEmail('a2@example.com'), '1 人に決まらなければ勧めない');
    }

    /**
     * ログインの後のフックは、ログインに失敗したときにも呼ばれる。
     */
    public function testPasswordLoginGrantsOnlyTheCustomerWhoLoggedIn()
    {
        $customer = $this->customer('2', null);

        self::assertFalse($this->passkey->grantAfterPasswordLogin(null, 2, 'password'), 'ログインしていない');
        self::assertFalse(
            $this->passkey->grantAfterPasswordLogin($this->customer('1', 'sub-1'), 2, 'password'),
            '別の会員でログイン済みの端末から、間違ったパスワードを送った'
        );
        self::assertFalse($this->passkey->grantAfterPasswordLogin($customer, 2, ''));
        self::assertFalse($this->passkey->grantAfterPasswordLogin($customer, 2, array('password')));
        self::assertFalse($this->passkey->isCreationGranted($customer));
        self::assertFalse($this->passkey->isCreationGranted($this->customer('1', 'sub-1')));
    }

    private function customer($id, $subject, array $override = array())
    {
        return array_merge(array(
            'customer_id' => $id,
            'name01' => '山田',
            'name02' => '花子',
            'email' => 'a'.$id.'@example.com',
            'status' => '2',
            'del_flg' => '0',
            'ecauth_subject' => $subject,
            'ecauth_verified_email_hash' => null,
        ), $override);
    }
}
