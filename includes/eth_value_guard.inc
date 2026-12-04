<?php

require_once __DIR__ . '/rawtx.inc';

const ETH_SENDERS_LIST_PATH = '/etc/comchain-api/eth-senders.list';

function readEthSendersList($path) {
    // Require a local regular file; report read failures through the application log.
    $lines = $path !== '' && $path[0] === '/' && is_file($path) ? @file($path) : false;
    if ($lines === false) {
        error_log('Cannot read ETH sender list: ' . $path);
        return [];
    }

    $senders = [];
    foreach ($lines as $index => $line) {
        $address = trim(explode('#', $line, 2)[0], " \t\r\n\v\f");
        if ($address === '') {
            continue;
        }
        if (!preg_match('/\A0x[0-9a-f]{40}\z/i', $address)) {
            error_log('ETH sender list line ' . ($index + 1) . ': invalid ETH sender address');
            continue;
        }
        $senders[strtolower($address)] = true;
    }
    return $senders;
}

function assertEthValueAuthorized($rawtx, callable $recoverSigner = null, $listPath = ETH_SENDERS_LIST_PATH) {
    $tx = decodeRawTransaction($rawtx);
    if (ltrim($tx['value'], '0') === '') {
        return;
    }

    $refusal = 'Native ETH may only be sent by a funding administrator.';
    $senders = readEthSendersList($listPath);
    if (!$senders) {
        throw new DomainException($refusal);
    }
    $recoverSigner = $recoverSigner ?? 'TransactionEcRecover';
    try {
        $sender = $recoverSigner($rawtx)[0] ?? null;
    } catch (Throwable $e) {
        throw new DomainException($refusal, 0, $e);
    }
    if (!is_string($sender) || !isset($senders[strtolower($sender)])) {
        throw new DomainException($refusal);
    }
}
