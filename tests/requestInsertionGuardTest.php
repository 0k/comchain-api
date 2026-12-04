<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../includes/topup_guard.inc';
require_once __DIR__ . '/support/SignedTx.php';
require_once __DIR__ . '/support/ApiSubmission.php';

/**
 * The legacy contract's public ``insertRequest(_from, _to, _amount)``
 * tops up an arbitrary ``_from``: it is never forwarded.
 */
class RequestInsertionGuardTest extends TestCase
{
    const CURRENCY = '0x00000000000000000000000000000000000000cc';
    const MEMBER_KEY = '3333333333333333333333333333333333333333333333333333333333333333';
    const FRESH = '0x00000000000000000000000000000000000000fe';

    const INSERT_REQUEST = '2188ac52';
    const TRANSFER_FROM = '58258353';

    public function testDirectRequestInsertionIsRefused()
    {
        try {
            assertNoDirectRequestInsertion(self::insertRequest());
            $this->fail('The submission was accepted');
        } catch (TopUpRefusal $e) {
            $this->assertSame('RequestInsertionNotAllowed', $e->reason);
        }
    }

    public function testRequestThroughTransferFromIsNotConcerned()
    {
        $this->assertNull(assertNoDirectRequestInsertion(SignedTx::call(self::MEMBER_KEY, self::CURRENCY,
            self::TRANSFER_FROM, [SignedTx::addressWord(self::FRESH), SignedTx::intWord(10)])));
    }

    public function testApiDoesNotForwardDirectRequestInsertion()
    {
        if (!canSubmitToApi()) {
            $this->markTestSkipped('Submitting to the API needs PHP >= 8');
        }
        $result = submitToApi(self::insertRequest());

        $this->assertTrue($result['response']['error']);
        $this->assertSame('RequestInsertionNotAllowed', $result['response']['data']);
        $this->assertSame([], nodeMethods($result));
    }

    /** insertRequest(fresh address, member, 0): would top up the fresh address. */
    private static function insertRequest()
    {
        return SignedTx::call(self::MEMBER_KEY, self::CURRENCY, self::INSERT_REQUEST, [
            SignedTx::addressWord(self::FRESH),
            SignedTx::addressWord(SignedTx::address(self::MEMBER_KEY)),
            SignedTx::intWord(0),
        ]);
    }
}
