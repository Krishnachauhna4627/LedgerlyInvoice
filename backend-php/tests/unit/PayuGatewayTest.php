<?php

use App\Libraries\PayuGateway;
use CodeIgniter\Test\CIUnitTestCase;
use Config\Payu;

/**
 * @internal
 */
final class PayuGatewayTest extends CIUnitTestCase
{
    private const KEY  = 'testkey';
    private const SALT = 'testsalt';

    private function gateway(): PayuGateway
    {
        $config       = new Payu();
        $config->key  = self::KEY;
        $config->salt = self::SALT;

        return new PayuGateway($config);
    }

    public function testRequestHashFollowsPayuFormula(): void
    {
        $fields = $this->gateway()->formFields([
            'txnid' => 'LGP1TABC', 'amount' => '49.00', 'productinfo' => 'Plan', 'firstname' => 'Asha',
            'email' => 'a@example.com', 'phone' => '9876543210', 'surl' => 'https://x/s', 'furl' => 'https://x/f',
        ]);

        $expected = hash('sha512', 'testkey|LGP1TABC|49.00|Plan|Asha|a@example.com|||||||||||testsalt');
        $this->assertSame($expected, $fields['hash']);
        $this->assertSame(self::KEY, $fields['key']);
    }

    public function testVerifiesResponseHash(): void
    {
        $post = [
            'key' => self::KEY, 'txnid' => 'LGP1TABC', 'amount' => '49.00', 'productinfo' => 'Plan',
            'firstname' => 'Asha', 'email' => 'a@example.com', 'status' => 'success', 'mihpayid' => '123',
        ];
        $post['hash'] = hash('sha512', 'testsalt|success|||||||||||a@example.com|Asha|Plan|49.00|LGP1TABC|testkey');
        $this->assertTrue($this->gateway()->verifyResponse($post));

        $withCharges         = $post;
        $withCharges['additional_charges'] = '2.00';
        $withCharges['hash'] = hash('sha512', '2.00|testsalt|success|||||||||||a@example.com|Asha|Plan|49.00|LGP1TABC|testkey');
        $this->assertTrue($this->gateway()->verifyResponse($withCharges));
    }

    public function testRejectsTamperedResponse(): void
    {
        $post = [
            'key' => self::KEY, 'txnid' => 'LGP1TABC', 'amount' => '49.00', 'productinfo' => 'Plan',
            'firstname' => 'Asha', 'email' => 'a@example.com', 'status' => 'failure',
        ];
        $post['hash'] = hash('sha512', 'testsalt|failure|||||||||||a@example.com|Asha|Plan|49.00|LGP1TABC|testkey');
        $post['status'] = 'success';
        $this->assertFalse($this->gateway()->verifyResponse($post));

        $this->assertFalse($this->gateway()->verifyResponse(['key' => self::KEY, 'status' => 'success']));
        $this->assertFalse($this->gateway()->verifyResponse(['key' => 'other', 'hash' => 'x']));
    }

    public function testDemoModeOnlyWhilePayuIsNotSetUp(): void
    {
        $config       = new Payu();
        $config->key  = '';
        $config->salt = '';
        $config->demo = true;
        $this->assertTrue($config->demoEnabled());

        $config->demo = false;
        $this->assertFalse($config->demoEnabled());

        $config->demo = true;
        $config->key  = self::KEY;
        $config->salt = self::SALT;
        $this->assertFalse($config->demoEnabled());
    }
}
