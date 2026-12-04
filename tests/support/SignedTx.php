<?php

require_once __DIR__ . '/../../ecrecover_helper.php';
require_once __DIR__ . '/../../CryptoCurrencyPHP/PrivateKey.class.php';

/**
 * Build signed legacy transactions for tests. They are signed with test
 * keys and a fixed nonce, so they are deterministic; they are never sent
 * to any node.
 */
class SignedTx
{
    const SIGNATURE_NONCE = '5eed5eed5eed5eed5eed5eed5eed5eed5eed5eed5eed5eed5eed5eed5eed5eed';

    public static function address($key)
    {
        $point = (new PrivateKey($key))->getPubKeyPoints();
        return keyToAddress($point['x'] . $point['y']);
    }

    /** Signed call of $selector with the given 32-byte $words on $to. */
    public static function call($key, $to, $selector, array $words = [])
    {
        return self::sign($key, $to, $selector . implode('', $words));
    }

    public static function sign($key, $to, $data, $value = '')
    {
        $unsigned = implode('', array_map([self::class, 'item'],
            ['', '3b9aca00', '07a120', strtolower(substr($to, 2)), $value, $data]));
        $hash = keccak256WithPrefix(hex2bin(self::listOf($unsigned)));
        $points = Signature::getSignatureHashPoints(substr($hash, 2), $key, self::SIGNATURE_NONCE);
        $address = self::address($key);
        foreach (['1b', '1c'] as $v) {
            $raw = '0x' . self::listOf($unsigned . self::item($v)
                . self::item(self::integer($points['R'])) . self::item(self::integer($points['S'])));
            if (strtolower(TransactionEcRecover($raw)[0]) === $address) {
                return $raw;
            }
        }
        throw new LogicException('No recovery id gives back the signing address');
    }

    public static function addressWord($address)
    {
        return str_pad(strtolower(substr($address, 2)), 64, '0', STR_PAD_LEFT);
    }

    public static function intWord($value)
    {
        $hex = gmp_strval($value < 0 ? gmp_add(gmp_pow(2, 256), $value) : gmp_init($value), 16);
        return str_pad($hex, 64, '0', STR_PAD_LEFT);
    }

    /** Big-endian integer bytes as RLP stores them: no leading zero byte. */
    private static function integer($hex)
    {
        $hex = ltrim($hex, '0');
        return strlen($hex) % 2 ? '0' . $hex : $hex;
    }

    private static function item($hex)
    {
        $size = strlen($hex) / 2;
        if ($size === 1 && hexdec($hex) < 0x80) {
            return $hex;
        }
        return self::header($size, 0x80) . $hex;
    }

    private static function listOf($payload)
    {
        return self::header(strlen($payload) / 2, 0xc0) . $payload;
    }

    private static function header($size, $offset)
    {
        if ($size < 56) {
            return sprintf('%02x', $offset + $size);
        }
        $length = dechex($size);
        $length = strlen($length) % 2 ? '0' . $length : $length;
        return sprintf('%02x', $offset + 55 + strlen($length) / 2) . $length;
    }
}
