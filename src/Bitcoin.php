<?php

declare(strict_types=1);

namespace Varnir;

/**
 * Bitcoin address validation: bech32/bech32m and base58check.
 *
 * A port of the btc-core package's address.ts (decodeAddress /
 * normaliseBtcAddress), pinned by tests/vectors/bitcoin.json, which is
 * generated FROM btc-core. We pay P2PKH, P2SH, P2WPKH, P2WSH and P2TR; witness
 * versions 2-16 and v1 programs that are not 32 bytes are refused (fail
 * closed), and so is an address for another Bitcoin network.
 */
final class Bitcoin
{
    private const CHARSET = 'qpzry9x8gf2tvdw0s3jn54khce6mua7l';
    private const B58 = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
    private const GENERATOR = [0x3b6a57b2, 0x26508e6d, 0x1ea119fa, 0x3d4233dd, 0x2a1462b3];
    private const BECH32 = 1;
    private const BECH32M = 0x2bc830a3;

    /** btc-core's BTC_NETWORKS: code => [hrp, p2pkh version, p2sh version]. */
    private const NETWORKS = [
        'btc' => ['bc', 0x00, 0x05],
        'btc-testnet4' => ['tb', 0x6f, 0xc4],
        'btc-signet' => ['tb', 0x6f, 0xc4],
        'btc-regtest' => ['bcrt', 0x6f, 0xc4],
    ];

    private static function bad(string $message): VarnirException
    {
        return new VarnirException(ErrorCode::Validation, $message);
    }

    /** @param list<int> $values */
    private static function polymod(array $values): int
    {
        $chk = 1;
        foreach ($values as $v) {
            $top = $chk >> 25;
            $chk = (($chk & 0x1ffffff) << 5) ^ $v;
            for ($i = 0; $i < 5; $i++) {
                if ((($top >> $i) & 1) === 1) {
                    $chk ^= self::GENERATOR[$i];
                }
            }
        }

        return $chk;
    }

    /** @return list<int> */
    private static function hrpExpand(string $hrp): array
    {
        $out = [];
        for ($i = 0; $i < strlen($hrp); $i++) {
            $out[] = ord($hrp[$i]) >> 5;
        }
        $out[] = 0;
        for ($i = 0; $i < strlen($hrp); $i++) {
            $out[] = ord($hrp[$i]) & 31;
        }

        return $out;
    }

    /** @return array{0: string, 1: list<int>, 2: int} */
    private static function bech32Decode(string $s): array
    {
        if (strlen($s) > 90) {
            throw self::bad('Bech32 string too long');
        }
        $hasLower = false;
        $hasUpper = false;
        for ($i = 0; $i < strlen($s); $i++) {
            $c = ord($s[$i]);
            if ($c < 33 || $c > 126) {
                throw self::bad('Bech32 character out of range');
            }
            $hasLower = $hasLower || ($c >= 97 && $c <= 122);
            $hasUpper = $hasUpper || ($c >= 65 && $c <= 90);
        }
        if ($hasLower && $hasUpper) {
            throw self::bad('Bech32 mixed case');
        }
        $lower = strtolower($s);
        $pos = strrpos($lower, '1');
        if ($pos === false || $pos < 1) {
            throw self::bad('Bech32 missing or empty human-readable part');
        }
        if ($pos + 7 > strlen($lower)) {
            throw self::bad('Bech32 checksum too short');
        }
        $hrp = substr($lower, 0, $pos);
        $data = [];
        foreach (str_split(substr($lower, $pos + 1)) as $ch) {
            $d = strpos(self::CHARSET, $ch);
            if ($d === false) {
                throw self::bad('Bech32 invalid data character');
            }
            $data[] = $d;
        }
        $check = self::polymod([...self::hrpExpand($hrp), ...$data]);
        if ($check !== self::BECH32 && $check !== self::BECH32M) {
            throw self::bad('Bech32 invalid checksum');
        }

        return [$hrp, array_slice($data, 0, -6), $check];
    }

    /**
     * @param list<int> $data
     * @return list<int>
     */
    private static function bits5to8(array $data): array
    {
        $acc = 0;
        $bits = 0;
        $out = [];
        foreach ($data as $value) {
            $acc = ($acc << 5) | $value;
            $bits += 5;
            while ($bits >= 8) {
                $bits -= 8;
                $out[] = ($acc >> $bits) & 0xff;
            }
            $acc &= (1 << $bits) - 1;
        }
        if ($bits >= 5 || $acc !== 0) {
            throw self::bad('Invalid padding');
        }

        return $out;
    }

    /** @return array{0: int, 1: list<int>} */
    private static function decodeSegwit(string $expectedHrp, string $addr): array
    {
        [$hrp, $data, $constant] = self::bech32Decode($addr);
        if ($hrp !== $expectedHrp) {
            throw self::bad('Wrong network prefix');
        }
        if ($data === []) {
            throw self::bad('Empty data section');
        }
        $version = $data[0];
        if ($version > 16) {
            throw self::bad('Invalid witness version');
        }
        $program = self::bits5to8(array_slice($data, 1));
        $n = count($program);
        if ($n < 2 || $n > 40) {
            throw self::bad('Invalid program length');
        }
        if ($version === 0 && $n !== 20 && $n !== 32) {
            throw self::bad('Invalid program length for witness version 0');
        }
        if (($version === 0) !== ($constant === self::BECH32)) {
            throw self::bad($version === 0 ? 'Witness v0 must use bech32' : 'Witness v1+ must use bech32m');
        }

        return [$version, $program];
    }

    /** @return list<int> */
    /** @return list<int> */
    public static function base58checkDecode(string $s): array
    {
        // Base-256 big number, little-endian, built digit by digit (no bcmath/gmp needed).
        $num = [];
        for ($i = 0; $i < strlen($s); $i++) {
            $d = strpos(self::B58, $s[$i]);
            if ($d === false) {
                throw self::bad('Invalid base58 character');
            }
            $carry = $d;
            foreach ($num as $k => $byte) {
                $carry += $byte * 58;
                $num[$k] = $carry & 0xff;
                $carry >>= 8;
            }
            while ($carry > 0) {
                $num[] = $carry & 0xff;
                $carry >>= 8;
            }
        }
        $zeros = strlen($s) - strlen(ltrim($s, '1'));
        $raw = [...array_fill(0, $zeros, 0), ...array_reverse($num)];
        if (count($raw) < 5) {
            throw self::bad('base58check too short');
        }
        $payload = array_slice($raw, 0, -4);
        $check = array_slice($raw, -4);
        $bin = pack('C*', ...$payload);
        $digest = hash('sha256', hash('sha256', $bin, true), true);
        if (array_values(unpack('C4', substr($digest, 0, 4))) !== $check) {
            throw self::bad('Invalid base58check checksum');
        }

        return $payload;
    }

    /**
     * Decodes an address for one network ('btc', 'btc-testnet4', 'btc-signet' or
     * 'btc-regtest'). Throws VarnirException(Validation) on anything
     * malformed, on an address for another network, and on witness versions
     * we refuse to pay.
     */
    public static function decode(string $network, string $address): BtcAddress
    {
        if (!isset(self::NETWORKS[$network])) {
            throw self::bad("Unknown Bitcoin network: {$network}");
        }
        [$hrp, $p2pkh, $p2sh] = self::NETWORKS[$network];
        if ($address === '') {
            throw self::bad('Empty address');
        }
        if (trim($address) !== $address) {
            throw self::bad('Address has surrounding whitespace');
        }
        if (str_starts_with(strtolower($address), $hrp . '1')) {
            [$version, $program] = self::decodeSegwit($hrp, $address);
            $canonical = strtolower($address);
            $hex = bin2hex(pack('C*', ...$program));
            if ($version === 0) {
                return new BtcAddress(count($program) === 20 ? 'p2wpkh' : 'p2wsh', $hex, $canonical);
            }
            if ($version === 1 && count($program) === 32) {
                return new BtcAddress('p2tr', $hex, $canonical);
            }
            throw self::bad("Unsupported witness version {$version}");
        }
        try {
            $payload = self::base58checkDecode($address);
        } catch (VarnirException) {
            throw self::bad('Not a valid Bitcoin address for this network');
        }
        if (count($payload) !== 21) {
            throw self::bad('Invalid base58 address length');
        }
        $hex = bin2hex(pack('C*', ...array_slice($payload, 1)));
        if ($payload[0] === $p2pkh) {
            return new BtcAddress('p2pkh', $hex, $address);
        }
        if ($payload[0] === $p2sh) {
            return new BtcAddress('p2sh', $hex, $address);
        }
        throw self::bad('Address is for a different network');
    }

    /** The canonical form of a valid address; throws exactly when decode() does. */
    public static function normalise(string $network, string $address): string
    {
        return self::decode($network, $address)->address;
    }

    public static function isValid(string $network, string $address): bool
    {
        try {
            self::decode($network, $address);

            return true;
        } catch (VarnirException) {
            return false;
        }
    }
}
