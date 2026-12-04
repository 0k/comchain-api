<?php

require_once __DIR__ . '/SignedTx.php';

/**
 * Fake versions of the functions reading a currency's contracts, for
 * the guards' ``$readers`` (see topUpReaders()). They answer from the
 * state set up by the test and record the reads made, as
 * [reader, arguments...].
 *
 * Like the real readers, a read on a contract that lacks the getter
 * (it reverts) returns an empty value: status '', type '', amount 0.
 * On a two-contract currency, the called contract has no account state
 * and the state contract has no allowance or delegation.
 */
class FakeCurrency
{
    const ALLOWANCE = '0xdd62ed3e';
    const DELEGATION = '0x046d3307';

    public $reads = [];
    private $stateContract = [];
    private $withoutState = [];
    private $withoutEntries = [];
    private $status = [];
    private $types = [];
    private $entries = [];

    /** Calls go to $called, account state lives on $state (Léman, Lemanopolis). */
    public function twoContracts($called, $state)
    {
        $this->stateContract[strtolower($called)] = strtolower($state);
        $this->withoutState[strtolower($called)] = true;
        $this->withoutEntries[strtolower($state)] = true;
        return $this;
    }

    /** $contract has none of the getters: every read reverts. */
    public function reverting($contract)
    {
        $this->withoutState[strtolower($contract)] = true;
        $this->withoutEntries[strtolower($contract)] = true;
        return $this;
    }

    public function account($contract, $address, $active, $type = 1)
    {
        $key = strtolower("$contract|$address");
        $this->status[$key] = $active ? '1' : '0';
        $this->types[$key] = strval($type);
        return $this;
    }

    public function entry($contract, $getter, $owner, $spender, $amount)
    {
        $this->entries[strtolower("$contract|$getter|$owner|$spender")] = $amount;
        return $this;
    }

    public function readers(array $overrides = [])
    {
        return array_merge([
            'contract1' => function ($to) {
                $this->reads[] = ['contract1', $to];
                $called = strtolower('0x' . $to);
                return $this->stateContract[$called] ?? $called;
            },
            'accountStatus' => function ($address, $contract) {
                $this->reads[] = ['accountStatus', $address, $contract];
                return isset($this->withoutState[strtolower($contract)]) ? ''
                    : ($this->status[strtolower("$contract|$address")] ?? '0');
            },
            'accountType' => function ($address, $contract) {
                $this->reads[] = ['accountType', $address, $contract];
                return isset($this->withoutState[strtolower($contract)]) ? ''
                    : ($this->types[strtolower("$contract|$address")] ?? '0');
            },
            'numberInMap' => function ($owner, $spender, $contract, $getter) {
                $this->reads[] = ['numberInMap', $owner, $spender, $contract, $getter];
                return isset($this->withoutEntries[strtolower($contract)]) ? 0
                    : ($this->entries[strtolower("$contract|$getter|$owner|$spender")] ?? 0);
            },
        ], $overrides);
    }
}
