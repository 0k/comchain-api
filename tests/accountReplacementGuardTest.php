<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../includes/topup_guard.inc';
require_once __DIR__ . '/support/SignedTx.php';
require_once __DIR__ . '/support/FakeCurrency.php';
require_once __DIR__ . '/support/ApiSubmission.php';

/**
 * ``allowReplaceBy``/``CancelReplaceBy`` make the contract top up fresh
 * addresses in a loop: they must only be forwarded when their signer is
 * an active administrator (``accountType`` 2) of the called currency.
 */
class AccountReplacementGuardTest extends TestCase
{
    const CURRENCY = '0x00000000000000000000000000000000000000cc';
    const SIGNER_KEY = '2222222222222222222222222222222222222222222222222222222222222222';
    const FRESH = '0x00000000000000000000000000000000000000fe';

    const ALLOW_REPLACE_BY = 'ae39c511';
    const CANCEL_REPLACE_BY = '7bd204d2';
    const ACCEPT_REPLACE_ACCOUNT = '7b41a781';

    public function testActiveAdminMayRequestAndCancelAReplacement()
    {
        $signer = SignedTx::address(self::SIGNER_KEY);
        $currency = (new FakeCurrency())->account(self::CURRENCY, $signer, true, 2);
        foreach (self::replacementCalls() as $raw) {
            assertAccountReplacementByAdmin($raw, $currency->readers());
        }
        $this->assertContains(['accountType', $signer, self::CURRENCY], $currency->reads);
        $this->assertContains(['accountStatus', $signer, self::CURRENCY], $currency->reads);
    }

    public function testActiveNonAdminIsRefused()
    {
        $signer = SignedTx::address(self::SIGNER_KEY);
        foreach ([0, 1, 3, 4] as $type) {
            $currency = (new FakeCurrency())->account(self::CURRENCY, $signer, true, $type);
            foreach (self::replacementCalls() as $raw) {
                $this->assertRefused($raw, $currency->readers());
            }
        }
    }

    public function testDisabledAdminIsRefused()
    {
        $currency = (new FakeCurrency())->account(self::CURRENCY, SignedTx::address(self::SIGNER_KEY), false, 2);
        foreach (self::replacementCalls() as $raw) {
            $this->assertRefused($raw, $currency->readers());
        }
    }

    public function testUnrecoverableSignerIsRefused()
    {
        $currency = (new FakeCurrency())->account(self::CURRENCY, SignedTx::address(self::SIGNER_KEY), true, 2);
        $unrecoverable = function () { throw new Exception('Invalid signature v value'); };
        foreach (self::replacementCalls() as $raw) {
            $this->assertRefused($raw, $currency->readers(['recoverSender' => $unrecoverable]));
        }
    }

    public function testRevertingReadsAreRefused()
    {
        // empty type and status
        $currency = (new FakeCurrency())->reverting(self::CURRENCY);
        foreach (self::replacementCalls() as $raw) {
            $this->assertRefused($raw, $currency->readers());
        }
    }

    public function testAcceptingAReplacementReadsNothing()
    {
        $currency = new FakeCurrency();
        assertAccountReplacementByAdmin(SignedTx::call(self::SIGNER_KEY, self::CURRENCY,
            self::ACCEPT_REPLACE_ACCOUNT, [SignedTx::addressWord(self::FRESH)]), $currency->readers());
        $this->assertSame([], $currency->reads);
    }

    public function testApiDoesNotForwardAReplacementRequestByANonAdmin()
    {
        $result = $this->submit(self::replacementCalls()[0], self::apiState(1));

        $this->assertTrue($result['response']['error']);
        $this->assertSame('AccountReplacementNotAuthorized', $result['response']['data']);
        $this->assertNotContains('eth_sendRawTransaction', nodeMethods($result));
    }

    public function testApiForwardsAReplacementCancelByAnActiveAdmin()
    {
        $result = $this->submit(self::replacementCalls()[1], self::apiState(2));

        $this->assertContains('eth_sendRawTransaction', nodeMethods($result));
    }

    /** allowReplaceBy(fresh address) and CancelReplaceBy(), signed by the signer. */
    private static function replacementCalls()
    {
        return [
            SignedTx::call(self::SIGNER_KEY, self::CURRENCY, self::ALLOW_REPLACE_BY,
                [SignedTx::addressWord(self::FRESH)]),
            SignedTx::call(self::SIGNER_KEY, self::CURRENCY, self::CANCEL_REPLACE_BY),
        ];
    }

    /** Contract state where the signer is active, with account type $type. */
    private static function apiState($type)
    {
        $signer = SignedTx::address(self::SIGNER_KEY);
        return [self::CURRENCY => [
            ethCallData('ba99af70', $signer) => '0x' . SignedTx::intWord($type),  // accountType
            ethCallData('9f8a13d7', $signer) => '0x' . SignedTx::intWord(1),      // isActive
        ]];
    }

    private function submit($raw, array $state)
    {
        if (!canSubmitToApi()) {
            $this->markTestSkipped('Submitting to the API needs PHP >= 8');
        }
        return submitToApi($raw, $state);
    }

    private function assertRefused($raw, array $readers)
    {
        try {
            assertAccountReplacementByAdmin($raw, $readers);
            $this->fail('The submission was accepted');
        } catch (TopUpRefusal $e) {
            $this->assertSame('AccountReplacementNotAuthorized', $e->reason);
        }
    }
}
