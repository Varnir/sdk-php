<?php

declare(strict_types=1);

namespace Varnir;

/**
 * L1 destination validation, run by Client::send() before anything is looked
 * up, signed or sent (core contract section 5.2).
 *
 * One rule per address family, chosen by the NETWORK's registry family:
 *  - evm: 0x + 40 hex. A mixed-case address must carry a valid EIP-55
 *    checksum; all-lower or all-upper carries none and is accepted.
 *  - tron: a base58check T-address (21 bytes, version byte 0x41).
 *  - bitcoin: btc-core's rules for the network (Bitcoin::decode).
 *
 * Any other family FAILS CLOSED: it is refused, naming the family. Pinned by tests/vectors/addresses.json,
 * generated from the TypeScript reference. Keccak-256 (EIP-55 uses the
 * original Keccak padding; PHP's hash('sha3-256') is NIST SHA-3, a different
 * function) is a hash, written out here because PHP does not have it.
 */
final class L1Address
{
    /** Round constants as 16-digit hex: literals above 2^63 would silently become floats in PHP. */
    private const RC = [
        '0000000000000001',
        '0000000000008082',
        '800000000000808a',
        '8000000080008000',
        '000000000000808b',
        '0000000080000001',
        '8000000080008081',
        '8000000000008009',
        '000000000000008a',
        '0000000000000088',
        '0000000080008009',
        '000000008000000a',
        '000000008000808b',
        '800000000000008b',
        '8000000000008089',
        '8000000000008003',
        '8000000000008002',
        '8000000000000080',
        '000000000000800a',
        '800000008000000a',
        '8000000080008081',
        '8000000000008080',
        '0000000080000001',
        '8000000080008008',
    ];

    private const ROT = [
        [0, 36, 3, 41, 18], [1, 44, 10, 45, 2], [62, 6, 43, 15, 61],
        [28, 55, 25, 21, 56], [27, 20, 39, 8, 14],
    ];

    /** 64-bit rotate-left on PHP's signed ints. */
    private static function rol(int $x, int $n): int
    {
        $n %= 64;
        if ($n === 0) {
            return $x;
        }

        return ($x << $n) | (($x >> (64 - $n)) & ((1 << $n) - 1));
    }

    /**
     * @param list<list<int>> $a
     * @return list<list<int>>
     */
    private static function keccakF(array $a): array
    {
        foreach (self::RC as $rcHex) {
            $rc = unpack('J', (string) hex2bin($rcHex))[1];
            $c = [];
            for ($x = 0; $x < 5; $x++) {
                $c[$x] = $a[$x][0] ^ $a[$x][1] ^ $a[$x][2] ^ $a[$x][3] ^ $a[$x][4];
            }
            $d = [];
            for ($x = 0; $x < 5; $x++) {
                $d[$x] = $c[($x + 4) % 5] ^ self::rol($c[($x + 1) % 5], 1);
            }
            $b = array_fill(0, 5, array_fill(0, 5, 0));
            for ($x = 0; $x < 5; $x++) {
                for ($y = 0; $y < 5; $y++) {
                    $b[$y][(2 * $x + 3 * $y) % 5] = self::rol($a[$x][$y] ^ $d[$x], self::ROT[$x][$y]);
                }
            }
            for ($x = 0; $x < 5; $x++) {
                for ($y = 0; $y < 5; $y++) {
                    $a[$x][$y] = $b[$x][$y] ^ (~$b[($x + 1) % 5][$y] & $b[($x + 2) % 5][$y]);
                }
            }
            $a[0][0] ^= $rc;
        }

        return $a;
    }

    /** Ethereum's Keccak-256 (original padding), raw 32 bytes. */
    public static function keccak256(string $data): string
    {
        $rate = 136;
        $padded = $data . "\x01";
        $padded .= str_repeat("\x00", ($rate - strlen($padded) % $rate) % $rate);
        $padded[strlen($padded) - 1] = chr(ord($padded[strlen($padded) - 1]) | 0x80);
        $state = array_fill(0, 5, array_fill(0, 5, 0));
        for ($off = 0; $off < strlen($padded); $off += $rate) {
            for ($i = 0; $i < $rate / 8; $i++) {
                $lane = unpack('P', substr($padded, $off + 8 * $i, 8))[1];
                $state[$i % 5][intdiv($i, 5)] ^= $lane;
            }
            $state = self::keccakF($state);
        }
        $out = '';
        for ($i = 0; $i < 4; $i++) {
            $out .= pack('P', $state[$i % 5][intdiv($i, 5)]);
        }

        return $out;
    }

    private static function evmChecksumOk(string $address): bool
    {
        $body = substr($address, 2);
        if ($body === strtolower($body) || $body === strtoupper($body)) {
            return true;
        }
        $lower = strtolower($body);
        $digest = bin2hex(self::keccak256($lower));
        $expected = '';
        for ($i = 0; $i < strlen($lower); $i++) {
            $expected .= hexdec($digest[$i]) >= 8 ? strtoupper($lower[$i]) : $lower[$i];
        }

        return $expected === $body;
    }

    private static function tronOk(string $address): bool
    {
        try {
            $payload = Bitcoin::base58checkDecode($address);
        } catch (VarnirException) {
            return false;
        }

        return count($payload) === 21 && $payload[0] === 0x41 && strlen($address) === 34;
    }

    /**
     * Why $address is not a valid destination on $network (any registry code
     * or alias, enabled or not), or null when it is. An unknown network is
     * itself a problem.
     */
    public static function problem(string $network, string $address): ?string
    {
        $entry = Networks::registryEntry($network);
        if ($entry === null) {
            return "unknown chain \"{$network}\"";
        }
        if ($address === '') {
            return 'the address is empty';
        }
        $canonical = $entry['canonical'];
        switch ($entry['family']) {
            case 'evm':
                if (preg_match('/^0x[0-9a-fA-F]{40}$/D', $address) !== 1) {
                    return "{$address} is not an EVM address (0x and 40 hex characters) for {$canonical}";
                }

                return self::evmChecksumOk($address) ? null : "{$address} fails its EIP-55 checksum";
            case 'tron':
                return self::tronOk($address)
                    ? null
                    : "{$address} is not a valid Tron address (base58check, starts with T) for {$canonical}";
            case 'bitcoin':
                try {
                    Bitcoin::decode($canonical, $address);

                    return null;
                } catch (VarnirException $e) {
                    return "{$address} is not a valid Bitcoin address for {$canonical}: {$e->getMessage()}";
                }
            default:
                return "{$canonical} is in the '{$entry['family']}' address family, which has no destination rules; refusing rather than send unchecked";
        }
    }

    public static function isValid(string $network, string $address): bool
    {
        return self::problem($network, $address) === null;
    }

    /** Throws VarnirException(Validation) naming the problem; returns when valid. */
    public static function assertValid(string $network, string $address): void
    {
        $problem = self::problem($network, $address);
        if ($problem !== null) {
            throw new VarnirException(ErrorCode::Validation, $problem);
        }
    }
}
