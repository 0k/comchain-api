<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../includes/eth_value_guard.inc';
require_once __DIR__ . '/../ecrecover_helper.php';

class SendRawTransactionTest extends TestCase
{
    const ADMIN = '0x00000000000000000000000000000000000000ad';
    const SENDER = '0x00000000000000000000000000000000000000aa';
    const RECIPIENT = '0x00000000000000000000000000000000000000bb';
    const CURRENCY = '0x00000000000000000000000000000000000000Cc';

    public function testRefusesPlainEthFromANonAdmin()
    {
        $this->assertRefused(self::raw(self::RECIPIENT, '01'), self::signer(self::SENDER));
    }

    public function testAdmitsTheSameTransferFromTheEthAdmin()
    {
        $this->withSenderList(self::SENDER . "\n", function ($path) {
            $this->assertForwarded(self::raw(self::RECIPIENT, '01'), self::signer(self::SENDER), $path);
        });
    }

    public function testHandlesCommentsWhitespaceAndMixedCase()
    {
        $this->withSenderList("# Header\n\n \t" . strtoupper(self::ADMIN) . " \t# Funding\r\n", function ($path) {
            $this->assertForwarded(self::raw(self::RECIPIENT, '01'), self::signer(self::ADMIN), $path);
        });
    }

    public function testLogsInvalidLineWithoutItsContentsAndStillAcceptsValidSender()
    {
        $invalid = 'invalid-entry-not-for-logs';
        $this->withSenderList(self::ADMIN . "\n" . $invalid . "\n", function ($path) use ($invalid) {
            $log = $this->capturePolicyLog(function () use ($path) {
                $this->assertForwarded(self::raw(self::RECIPIENT, '01'), self::signer(self::ADMIN), $path);
            });
            $this->assertNotFalse(strpos($log, 'line 2: invalid ETH sender address'));
            $this->assertFalse(strpos($log, $invalid));
        });
    }

    public function testMissingFileRefusesEvenThePreviouslyBuiltInSender()
    {
        $this->withSenderList(null, function ($path) {
            $log = $this->capturePolicyLog(function () use ($path) {
                $this->assertRefused(self::raw(self::RECIPIENT, '01'), self::signer(self::ADMIN), $path);
            });
            $this->assertNotFalse(strpos($log, 'Cannot read ETH sender list: ' . $path));
        });
    }

    public function testUnreadableFileRefusesEvenALegitimateSender()
    {
        $this->withSenderList(self::ADMIN . "\n", function ($path) {
            $this->assertTrue(chmod($path, 0000));
            clearstatcache(true, $path);
            if (is_readable($path) && function_exists('posix_geteuid') && posix_geteuid() === 0) {
                $this->markTestSkipped('Root can read a mode-0000 file.');
            }
            $this->assertFalse(is_readable($path));
            $log = $this->capturePolicyLog(function () use ($path) {
                $this->assertRefused(self::raw(self::RECIPIENT, '01'), self::signer(self::ADMIN), $path);
            });
            $this->assertNotFalse(strpos($log, 'Cannot read ETH sender list: ' . $path));
        });
    }

    public function testReadsListAgainAfterAnEdit()
    {
        $this->withSenderList(self::ADMIN . "\n", function ($path) {
            $raw = self::raw(self::RECIPIENT, '01');
            $signer = self::signer(self::ADMIN);
            $this->assertForwarded($raw, $signer, $path);
            $this->assertNotFalse(file_put_contents($path, self::SENDER . "\n"));
            $this->assertRefused($raw, $signer, $path);
        });
    }

    public function testRefusesContractCreationWithValueByANonAdmin()
    {
        $this->assertRefused(self::raw('', '01', '3b9aca00', '6000'), self::signer(self::SENDER));
    }

    public function testRefusesPositiveValueEvenWhenCalldataIsPresent()
    {
        $this->assertRefused(self::raw(self::CURRENCY, '01', '3b9aca00', '12345678'), self::signer(self::SENDER));
    }

    public function testAdmitsZeroValueCurrencyCallsAtBothClientFeeLevels()
    {
        $this->withSenderList(null, function ($path) {
            $log = $this->capturePolicyLog(function () use ($path) {
                foreach (['3b9aca00', '77359400'] as $gasPrice) {
                    $this->assertForwarded(self::raw(self::CURRENCY, '', $gasPrice, '54fd4d50'), function () {
                        throw new LogicException('Zero-value admission must not recover a signer');
                    }, $path);
                }
            });
            $this->assertSame('', $log);
        });
    }

    public function testUnrecoverableSignerCannotUseTheAdminException()
    {
        $this->assertRefused(self::raw(self::RECIPIENT, '01'), null);
    }

    public function testChainIdSignatureIsRefusedByTheSignerRecovery()
    {
        // EIP-155 ``v`` for chain id 211516 (211516 * 2 + 35 = 0x6749b).
        $raw = self::raw(self::RECIPIENT, '01', '3b9aca00', '', ['06749b', '01', '01']);
        try {
            TransactionEcRecover($raw);
            $this->fail('TransactionEcRecover() accepted a chain-ID signature');
        } catch (Exception $e) {
            $this->assertSame('Invalid signature v value', $e->getMessage());
        }
        $this->assertRefused($raw, null);
    }

    public function testFailingSignerRecoveryIsARefusal()
    {
        $recover = function () {
            throw new Exception('Invalid signature v value');
        };
        $this->assertRefused(self::raw(self::RECIPIENT, '01'), $recover);
    }

    public function testZeroValueCallsNeverReachGuardRecovery()
    {
        foreach ([['25', '01', '01'], ['06749b', '01', '01']] as $signature) {
            $called = false;
            $recover = function () use (&$called) {
                $called = true;
                return [self::ADMIN];
            };
            $this->withSenderList(null, function ($path) use ($signature, $recover) {
                $this->assertForwarded(self::raw(self::CURRENCY, '', '3b9aca00', '54fd4d50', $signature), $recover, $path);
            });
            $this->assertFalse($called, 'A zero-value call should not reach guard recovery');
        }
    }

    public function testDirectApiRefusesWithoutNetworkAccess()
    {
        $raw = self::raw(self::RECIPIENT, '01', '3b9aca00', '', ['', '', '']);
        $script = '$_REQUEST = ["rawtx" => ' . var_export($raw, true) . ']; require "api.php";';
        $command = escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr -d allow_url_fopen=0'
            . ' -d disable_functions=curl_init,fsockopen,pfsockopen,stream_socket_client,socket_connect'
            . ' -r ' . escapeshellarg($script);
        $process = proc_open($command,
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__));
        $this->assertTrue(is_resource($process));
        $response = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), $stderr);
        $data = json_decode($response, true);
        $this->assertTrue(is_array($data), $response . $stderr);
        $this->assertTrue($data['error']);
        $this->assertSame('EthValueNotAuthorized', $data['data']);
        $this->assertSame(0, preg_match('/disabled for security|undefined function|wrapper is disabled/i', $stderr), $stderr);
    }

    private function assertForwarded($raw, $recover, $path)
    {
        $this->assertNull(assertEthValueAuthorized($raw, $recover, $path));
    }

    private function assertRefused($raw, $recover, $path = null)
    {
        if ($path === null) {
            $this->withSenderList(self::ADMIN . "\n", function ($path) use ($raw, $recover) {
                $this->assertRefused($raw, $recover, $path);
            });
            return;
        }
        try {
            assertEthValueAuthorized($raw, $recover, $path);
            $this->fail('The ETH value policy accepted this transaction');
        } catch (DomainException $e) {
            $this->assertSame('Native ETH may only be sent by a funding administrator.', $e->getMessage());
        }
    }

    private function withSenderList($contents, callable $test)
    {
        $path = tempnam(sys_get_temp_dir(), 'eth-senders-');
        $this->assertNotFalse($path);
        try {
            if ($contents === null) {
                $this->assertTrue(unlink($path));
            } else {
                $this->assertNotFalse(file_put_contents($path, $contents));
            }
            $test($path);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    private function capturePolicyLog(callable $test)
    {
        $log = tempnam(sys_get_temp_dir(), 'eth-policy-log-');
        $this->assertNotFalse($log);
        $previous = ini_set('error_log', $log);
        try {
            $test();
            return file_get_contents($log);
        } finally {
            ini_set('error_log', $previous);
            unlink($log);
        }
    }

    private static function signer($address)
    {
        return function () use ($address) { return [$address]; };
    }

    private static function raw($to, $value, $gasPrice = '3b9aca00', $data = '', $signature = ['1b', '01', '01'])
    {
        // Synthetic RLP envelope with an intentionally invalid signature; it is never sent.
        $payload = '';
        foreach (array_merge(['', $gasPrice, '07a120', strtolower(substr($to, 2)), $value, $data], $signature) as $field) {
            $size = strlen($field) / 2;
            $payload .= ($size === 1 && hexdec($field) < 128 ? '' : dechex(128 + $size)) . $field;
        }
        $size = strlen($payload) / 2;
        return '0x' . ($size < 56 ? dechex(192 + $size) : 'f8' . dechex($size)) . $payload;
    }
}
