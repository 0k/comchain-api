<?php

/**
 * Refuse calls that make a currency contract send ETH to an address
 * that is not one of its active accounts.
 *
 * STOPGAP -- THIS CHECK BELONGS IN THE SMART CONTRACT, NOT HERE.
 *
 * The currency contracts end most calls with their internal
 * ``topUp(addr)``, which sends ETH from the contract's reserve to
 * ``addr`` whenever its ETH balance is below the refill threshold.
 * Some of these calls accept an ``addr`` that the contract never
 * checks: ``approve(_spender, _amount)`` and, on the legacy contract,
 * ``delegate(_spender, _amount)`` only check that the SENDER is active,
 * then top up ``_spender``, which can be any address. An active member
 * can thus drain the reserve towards addresses he controls by
 * approving fresh addresses in a loop.
 *
 * Account replacement on the current contract has the same flaw:
 * ``allowReplaceBy(target)`` tops up ``target``, which must be a
 * never-used address, then ``CancelReplaceBy()`` tops up the sender and
 * allows a new request. Looping on both drained ETH towards fresh
 * addresses. Without cancellation, accepting the request
 * (``acceptReplaceAccount``) makes the target an active account that
 * can in turn request its own replacement by a fresh address, and so
 * on. No client uses account replacement: both calls are reserved to
 * the currency administrators, which closes both loops for
 * transactions submitted through this API.
 *
 * On the legacy contract (La Pive, Léman), ``insertRequest(_from, _to,
 * _amount)`` is public: it only checks that ``_to`` is active, then tops
 * up ``_from``, which can be any address. Clients create payment
 * requests through ``transferFrom``/``transferCMFrom`` and never call it
 * directly: it is refused.
 *
 * The contract should require an active beneficiary in ``approve`` and
 * ``delegate``, ``topUp`` should only refill active accounts, and
 * account replacement should not let a member refill fresh addresses
 * in a loop. It does none of this. This API check only covers
 * transactions submitted through this API: a transaction sent to a
 * node by any other way is not checked.
 */

require_once __DIR__ . '/rawtx.inc';

const TOPUP_SELECTOR_APPROVE = 'd4e12f2e';           // approve(address,int256)
const TOPUP_SELECTOR_DELEGATE = '75741c79';          // delegate(address,int256)
const TOPUP_GETTER_ALLOWANCE = '0xdd62ed3e';         // allowance(address,address)
const TOPUP_GETTER_DELEGATION = '0x046d3307';        // delegation(address,address)
const TOPUP_SELECTOR_ALLOW_REPLACE_BY = 'ae39c511';  // allowReplaceBy(address)
const TOPUP_SELECTOR_CANCEL_REPLACE_BY = '7bd204d2'; // CancelReplaceBy()
const TOPUP_SELECTOR_INSERT_REQUEST = '2188ac52';    // insertRequest(address,address,int256), legacy

/**
 * A submission refused by this guard. ``$reason`` is the code returned
 * to the client in the ``data`` field of the API response.
 */
class TopUpRefusal extends DomainException {
    public $reason;

    public function __construct($reason, $message, $previous = null) {
        parent::__construct($message, 0, $previous);
        $this->reason = $reason;
    }
}

/**
 * Read the argument words of a contract call as the contract sees them.
 *
 * The contracts were compiled with solc 0.4, which ignores trailing
 * calldata and reads missing calldata as zero bytes: extract words the
 * same way, so that a call padded or truncated on purpose is checked
 * against the arguments the contract will actually use.
 *
 * @return string[] $count words of 64 lowercase hexadecimal digits
 */
function topUpCallWords($data, $count) {
    $words = [];
    for ($i = 0; $i < $count; $i++) {
        $word = substr($data, 2 * ABI_SELECTOR_SIZE + 2 * ABI_WORD_SIZE * $i, 2 * ABI_WORD_SIZE);
        $words[] = str_pad($word === false ? '' : $word, 2 * ABI_WORD_SIZE, '0');
    }
    return $words;
}

function topUpWordAddress($word) {
    return '0x' . substr($word, 2 * (ABI_WORD_SIZE - ADDRESS_SIZE));
}

function topUpWordIsZero($word) {
    return ltrim($word, '0') === '';
}

/** int256 two's complement: negative when the sign bit is set. */
function topUpWordIsNegative($word) {
    return hexdec($word[0]) >= 8;
}

/**
 * The functions reading the currency contracts, by name: those of
 * checkAdmin.php by default (which api.php includes), overridden by
 * $readers (tests).
 *
 * They read through this API's own ``ethCall`` and return an empty
 * value when the call reverts or fails: status other than 1, type other
 * than 2, amount 0. Every decision below treats these values as a
 * refusal: when in doubt, do not forward.
 */
function topUpReaders($readers = null) {
    return array_merge([
        // the contract holding the accounts' state (``accountStatus``,
        // ``accountType``): on two-contract currencies (Léman,
        // Lemanopolis), not the called one
        'contract1' => 'getContract1',
        // same definition of "active" as for transfers: ``isActive`` on
        // current contracts. It would count a never-used address as
        // active if ``automaticUnlock`` were enabled, which it is on no
        // contract today.
        'accountStatus' => function ($address, $contract) {
            return getAccountStatus([$address], $contract)[$address];
        },
        'accountType' => 'getAccType',
        'numberInMap' => 'getNumberInMap',
        'recoverSender' => 'TransactionEcRecover',
    ], $readers ?? []);
}

function topUpIsActive(array $readers, $address, $contract) {
    return strval($readers['accountStatus']($address, $contract)) === '1';
}

function topUpRecoverSender(callable $recoverSender, $rawtx, $reason) {
    try {
        $sender = $recoverSender($rawtx)[0] ?? null;
    } catch (Throwable $e) {
        throw new TopUpRefusal($reason, 'Cannot recover the transaction sender.', $e);
    }
    if (!is_string($sender) || !preg_match('/\A0x[0-9a-f]{40}\z/i', $sender)) {
        throw new TopUpRefusal($reason, 'Cannot recover the transaction sender.');
    }
    return strtolower($sender);
}

/**
 * Refuse $rawtx if the contract call it carries would top up an address
 * that is not an active account of the called currency.
 *
 * ``approve(_spender, _amount)`` and ``delegate(_spender, _amount)`` are
 * accepted when ``_spender`` is active. Otherwise they are accepted only
 * when they remove an existing entry (``approve`` with ``_amount < 0``,
 * ``delegate`` with ``_amount <= 0``, and a non-zero
 * ``allowance``/``delegation`` from the sender to ``_spender`` on the
 * called contract): an account disabled after being granted an
 * allowance can still be removed from it, and since the entry is then
 * zero, the removal cannot be repeated.
 *
 * @param array $readers overrides of topUpReaders()
 * @throws TopUpRefusal
 */
function assertTopUpBeneficiaryActive($rawtx, $readers = null) {
    $tx = decodeRawTransaction($rawtx);
    if ($tx['to'] === '' || strlen($tx['data']) < 2 * ABI_SELECTOR_SIZE) {
        return;
    }
    $selector = substr($tx['data'], 0, 2 * ABI_SELECTOR_SIZE);
    $removals = [
        TOPUP_SELECTOR_APPROVE => [TOPUP_GETTER_ALLOWANCE, false],
        TOPUP_SELECTOR_DELEGATE => [TOPUP_GETTER_DELEGATION, true],
    ];
    if (!isset($removals[$selector])) {
        return;
    }
    list($entry_getter, $zero_removes) = $removals[$selector];

    $readers = topUpReaders($readers);
    $reason = 'BeneficiaryNotActive';
    list($spender_word, $amount_word) = topUpCallWords($tx['data'], 2);
    $spender = topUpWordAddress($spender_word);

    if (topUpIsActive($readers, $spender, $readers['contract1']($tx['to']))) {
        return;
    }

    $is_removal = topUpWordIsNegative($amount_word)
        || ($zero_removes && topUpWordIsZero($amount_word));
    if ($is_removal) {
        $sender = topUpRecoverSender($readers['recoverSender'], $rawtx, $reason);
        if ($readers['numberInMap']($sender, $spender, '0x' . $tx['to'], $entry_getter) != 0) {
            return;
        }
    }
    throw new TopUpRefusal($reason, 'The beneficiary is not an active account of this currency.');
}

/**
 * Refuse $rawtx if it asks for an account replacement
 * (``allowReplaceBy``, ``CancelReplaceBy``) and its sender is not an
 * administrator of the called currency: ``accountType`` 2 and active,
 * as ``checkLegitimateAdmin`` requires.
 *
 * Both calls are absent from the legacy contract, which reverts them
 * whatever this check decides.
 *
 * @param array $readers overrides of topUpReaders()
 * @throws TopUpRefusal
 */
function assertAccountReplacementByAdmin($rawtx, $readers = null) {
    $tx = decodeRawTransaction($rawtx);
    $selector = substr($tx['data'], 0, 2 * ABI_SELECTOR_SIZE);
    if ($tx['to'] === ''
        || !in_array($selector, [TOPUP_SELECTOR_ALLOW_REPLACE_BY, TOPUP_SELECTOR_CANCEL_REPLACE_BY], true)) {
        return;
    }

    $readers = topUpReaders($readers);
    $reason = 'AccountReplacementNotAuthorized';
    $sender = topUpRecoverSender($readers['recoverSender'], $rawtx, $reason);
    $contract = $readers['contract1']($tx['to']);
    if (strval($readers['accountType']($sender, $contract)) !== '2'
        || !topUpIsActive($readers, $sender, $contract)) {
        throw new TopUpRefusal($reason, 'Account replacement is reserved to the currency administrators.');
    }
}

/**
 * Refuse $rawtx if it calls the legacy contract's public
 * ``insertRequest``, which tops up an arbitrary ``_from``. It is
 * internal on the current contract, which reverts the call anyway.
 *
 * @throws TopUpRefusal
 */
function assertNoDirectRequestInsertion($rawtx) {
    $tx = decodeRawTransaction($rawtx);
    if ($tx['to'] !== ''
        && substr($tx['data'], 0, 2 * ABI_SELECTOR_SIZE) === TOPUP_SELECTOR_INSERT_REQUEST) {
        throw new TopUpRefusal('RequestInsertionNotAllowed',
            'Payment requests must be created with transferFrom or transferCMFrom.');
    }
}
