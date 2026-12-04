<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../includes/topup_guard.inc';
require_once __DIR__ . '/support/SignedTx.php';
require_once __DIR__ . '/support/FakeCurrency.php';
require_once __DIR__ . '/support/ApiSubmission.php';

/**
 * ``approve``/``delegate`` make the contract top up ``_spender`` with
 * ETH: they must only be forwarded towards active accounts, except to
 * remove an existing entry.
 */
class TopupGuardTest extends TestCase
{
    const CURRENCY = '0x00000000000000000000000000000000000000cc';
    const STATE_CONTRACT = '0x00000000000000000000000000000000000000c1';
    const MEMBER_KEY = '1111111111111111111111111111111111111111111111111111111111111111';
    const SPENDER = '0x00000000000000000000000000000000000000bb';

    const APPROVE = 'd4e12f2e';
    const DELEGATE = '75741c79';
    const TRANSFER = 'a5f7c148';
    const TRANSFER_ON_BEHALF = '1b6b1ee5';

    public function testApproveToAnActiveSpenderIsAccepted()
    {
        $currency = (new FakeCurrency())->account(self::CURRENCY, self::SPENDER, true);

        assertTopUpBeneficiaryActive(self::member(self::APPROVE, self::SPENDER, 10), $currency->readers());

        $this->assertContains(['accountStatus', self::SPENDER, self::CURRENCY], $currency->reads);
    }

    public function testApproveOrDelegateToAnInactiveSpenderIsRefused()
    {
        // disabled, and never registered
        $currency = (new FakeCurrency())->account(self::CURRENCY, self::SPENDER, false);
        foreach ([$currency, new FakeCurrency()] as $currency) {
            foreach ([self::APPROVE => [0, 10], self::DELEGATE => [10]] as $selector => $amounts) {
                foreach ($amounts as $amount) {
                    $this->assertRefused(self::member($selector, self::SPENDER, $amount), $currency->readers());
                }
            }
        }
    }

    public function testRemovingAnExistingEntryTowardsAnInactiveSpenderIsAccepted()
    {
        $member = SignedTx::address(self::MEMBER_KEY);
        $currency = (new FakeCurrency())
            ->entry(self::CURRENCY, FakeCurrency::ALLOWANCE, $member, self::SPENDER, 5)
            ->entry(self::CURRENCY, FakeCurrency::DELEGATION, $member, self::SPENDER, 5);

        assertTopUpBeneficiaryActive(self::member(self::APPROVE, self::SPENDER, -1), $currency->readers());
        assertTopUpBeneficiaryActive(self::member(self::DELEGATE, self::SPENDER, 0), $currency->readers());
        assertTopUpBeneficiaryActive(self::member(self::DELEGATE, self::SPENDER, -1), $currency->readers());

        $this->assertContains(['numberInMap', $member, self::SPENDER, self::CURRENCY, FakeCurrency::ALLOWANCE],
            $currency->reads);
        $this->assertContains(['numberInMap', $member, self::SPENDER, self::CURRENCY, FakeCurrency::DELEGATION],
            $currency->reads);
    }

    public function testRemovingAMissingEntryTowardsAnInactiveSpenderIsRefused()
    {
        $currency = new FakeCurrency();
        $this->assertRefused(self::member(self::APPROVE, self::SPENDER, -1), $currency->readers());
        $this->assertRefused(self::member(self::DELEGATE, self::SPENDER, 0), $currency->readers());
    }

    public function testRemovalWithAnUnrecoverableSenderIsRefused()
    {
        $member = SignedTx::address(self::MEMBER_KEY);
        $currency = (new FakeCurrency())->entry(self::CURRENCY, FakeCurrency::ALLOWANCE, $member, self::SPENDER, 5);
        $unrecoverable = function () { throw new Exception('Invalid signature v value'); };

        $this->assertRefused(self::member(self::APPROVE, self::SPENDER, -1),
            $currency->readers(['recoverSender' => $unrecoverable]));
    }

    public function testRevertingReadsAreRefused()
    {
        // a contract without these getters: empty status, zero amount
        $currency = (new FakeCurrency())->reverting(self::CURRENCY);
        $this->assertRefused(self::member(self::APPROVE, self::SPENDER, 10), $currency->readers());
        $this->assertRefused(self::member(self::APPROVE, self::SPENDER, -1), $currency->readers());
        $this->assertRefused(self::member(self::DELEGATE, self::SPENDER, 0), $currency->readers());
    }

    public function testTwoContractCurrencyReadsStateAndEntriesWhereTheyLive()
    {
        // Léman, Lemanopolis: members call the second contract, account
        // state lives on the first one, allowances on the second one
        $member = SignedTx::address(self::MEMBER_KEY);
        $other = '0x00000000000000000000000000000000000000dd';
        $currency = (new FakeCurrency())
            ->twoContracts(self::CURRENCY, self::STATE_CONTRACT)
            ->account(self::STATE_CONTRACT, self::SPENDER, true)
            ->entry(self::CURRENCY, FakeCurrency::ALLOWANCE, $member, $other, 5);

        assertTopUpBeneficiaryActive(self::member(self::APPROVE, self::SPENDER, 10), $currency->readers());
        $this->assertRefused(self::member(self::APPROVE, $other, 10), $currency->readers());
        assertTopUpBeneficiaryActive(self::member(self::APPROVE, $other, -1), $currency->readers());

        $this->assertContains(['accountStatus', self::SPENDER, self::STATE_CONTRACT], $currency->reads);
        $this->assertContains(['numberInMap', $member, $other, self::CURRENCY, FakeCurrency::ALLOWANCE],
            $currency->reads);
    }

    public function testArgumentsAreReadAsTheContractReadsThem()
    {
        // solc 0.4 ignores trailing calldata and reads missing calldata as zeros
        $currency = new FakeCurrency();
        $words = [SignedTx::addressWord(self::SPENDER), SignedTx::intWord(10)];
        foreach ([implode('', $words) . 'ff', $words[0]] as $args) {
            $raw = SignedTx::sign(self::MEMBER_KEY, self::CURRENCY, self::APPROVE . $args);

            $this->assertRefused($raw, $currency->readers());

            $this->assertSame(['accountStatus', self::SPENDER, self::CURRENCY], end($currency->reads));
        }
    }

    public function testOtherSubmissionsReadNothing()
    {
        $currency = new FakeCurrency();
        $words = [SignedTx::addressWord(self::SPENDER), SignedTx::intWord(10)];
        foreach ([
            SignedTx::call(self::MEMBER_KEY, self::CURRENCY, self::TRANSFER, $words),
            SignedTx::call(self::MEMBER_KEY, self::CURRENCY, self::TRANSFER_ON_BEHALF,
                [$words[0], $words[0], $words[1]]),
            SignedTx::sign(self::MEMBER_KEY, self::SPENDER, ''),         // plain transfer
            SignedTx::sign(self::MEMBER_KEY, '0x', self::APPROVE),       // contract creation
        ] as $raw) {
            assertTopUpBeneficiaryActive($raw, $currency->readers());
        }
        $this->assertSame([], $currency->reads);
    }

    public function testApiDoesNotForwardApproveToAnInactiveSpender()
    {
        $result = $this->submit(self::member(self::APPROVE, self::SPENDER, 0));

        $this->assertTrue($result['response']['error']);
        $this->assertSame('BeneficiaryNotActive', $result['response']['data']);
        $this->assertNotContains('eth_sendRawTransaction', nodeMethods($result));
    }

    public function testApiForwardsApproveToAnActiveSpender()
    {
        $result = $this->submit(self::member(self::APPROVE, self::SPENDER, 0),
            [self::CURRENCY => [ethCallData('9f8a13d7', self::SPENDER) => '0x' . SignedTx::intWord(1)]]);  // isActive

        $this->assertContains('eth_sendRawTransaction', nodeMethods($result));
    }

    public function testApiReadsLemanAccountStateOnItsFirstContract()
    {
        // Léman: members call the second contract, the legacy first
        // contract (no ``version()``) holds ``accountStatus``
        $called = '0xF765D6608c9B4640BB0af860771793c41C4b8eF8';
        $state = '0xB86C066396A6f21F17301E9acfec2a0Fc5c76116';
        $raw = SignedTx::call(self::MEMBER_KEY, $called, self::APPROVE,
            [SignedTx::addressWord(self::SPENDER), SignedTx::intWord(10)]);

        $result = $this->submit($raw, [$state => [
            '0x54fd4d50' => '',                                                       // version(): reverts
            ethCallData('61242bdd', self::SPENDER) => '0x' . SignedTx::intWord(1),    // accountStatus
        ]]);

        $this->assertContains('eth_sendRawTransaction', nodeMethods($result));
    }

    private function submit($raw, array $state = [])
    {
        if (!canSubmitToApi()) {
            $this->markTestSkipped('Submitting to the API needs PHP >= 8');
        }
        return submitToApi($raw, $state);
    }

    private function assertRefused($raw, array $readers)
    {
        try {
            assertTopUpBeneficiaryActive($raw, $readers);
            $this->fail('The submission was accepted');
        } catch (TopUpRefusal $e) {
            $this->assertSame('BeneficiaryNotActive', $e->reason);
        }
    }

    /** $selector($address, $amount) signed by the member, on the currency contract. */
    private static function member($selector, $address, $amount)
    {
        return SignedTx::call(self::MEMBER_KEY, self::CURRENCY, $selector,
            [SignedTx::addressWord($address), SignedTx::intWord($amount)]);
    }
}
