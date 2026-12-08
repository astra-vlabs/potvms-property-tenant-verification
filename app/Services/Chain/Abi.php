<?php

declare(strict_types=1);

namespace App\Services\Chain;

use App\Core\Keccak;

/**
 * The Solidity contract ABI (https://docs.soliditylang.org/en/latest/abi-spec.html) for the types the
 * POTVMS contracts use, in pure PHP: no GMP, no bcmath, no secp256k1 (CHAIN-ARCHITECTURE.md §2 C12: PHP
 * renders the calldata that MetaMask and the bridge send). Held to tests/fixtures/abi/*.json, which
 * contracts/scripts/abi-fixtures.js generates with ethers v6 from the compiled contract ABIs.
 *
 * Types: uint8 … uint256 (any multiple of 8), address, bool, bytes1 … bytes32, bytes, string, T[], T[k]
 * and tuples "(T1,T2,…)" (the ABI JSON "tuple" with its components). Signed integers are not used by
 * the contracts and are refused.
 *
 *   Abi::selector('grantRole(address,uint8,bytes32,uint8)')      '0x' + 4 bytes
 *   Abi::eventTopic('RoleGranted(address,uint8,bytes32,uint8)')  '0x' + 32 bytes
 *   Abi::encode(['bytes32', 'uint64'], [$key, 1767225600])       '0x' + abi.encode
 *   Abi::encodeCall('confirmTenancy(bytes32,bytes32)', [$key, $digest])     selector ‖ abi.encode
 *   Abi::encodeFunctionCall($functionAbiItem, $args)             the same from an ABI JSON item
 *   Abi::decode(['uint8', 'uint64'], $returnData)                positional values
 *   Abi::decodeParams($abiItem['outputs'], $returnData)          values by name (tuples by component)
 *   Abi::decodeLog($eventAbiItem, $topics, $data)                an event's arguments by name
 *   Abi::decodeRevert($revertData, $errorAbiItems)               Error(string), Panic(uint256) or a custom error
 *   Abi::keccakEncoded($types, $values)                          keccak256(abi.encode(…)), e.g. the §12 digests
 *
 * Values in: an unsigned integer is a PHP int (≥ 0), a decimal string or a 0x hex string; address and
 * bytesN are 0x hex (any case); bytes is 0x hex; string is UTF-8 text; bool is a PHP bool; arrays and
 * tuples are lists (a tuple may also be a map keyed by component name in encodeFunctionCall()).
 * Values out: uintN is an int when it fits PHP_INT_MAX, otherwise a decimal string; address, bytesN and
 * bytes are lowercase 0x hex; string is the raw bytes; arrays and tuples are lists (maps by name from
 * decodeParams / decodeLog). Decoding is strict: dirty padding, out-of-range offsets and trailing
 * garbage inside a value are refused (AbiException).
 */
final class Abi
{
    public const ERROR_STRING_SELECTOR = '0x08c379a0';
    public const PANIC_SELECTOR = '0x4e487b71';

    /** @var array<string, array<string, mixed>> */
    private static array $types = [];

    /** @var array<string, string> */
    private static array $hashes = [];

    // ------------------------------------------------------------------ signatures

    /**
     * The 4-byte function or error selector of a canonical signature, e.g. "grantRole(address,uint8,bytes32,uint8)".
     */
    public static function selector(string $signature): string
    {
        return substr(self::signatureHash($signature), 0, 10);
    }

    /**
     * The topic0 of an event signature, e.g. "RoleGranted(address,uint8,bytes32,uint8)".
     */
    public static function eventTopic(string $signature): string
    {
        return self::signatureHash($signature);
    }

    /**
     * The canonical signature "name(type,…)" of an ABI JSON item (function, event or error).
     *
     * @param array<string, mixed> $item
     */
    public static function signature(array $item): string
    {
        $name = $item['name'] ?? null;
        if (!is_string($name) || preg_match('/^[A-Za-z_$][A-Za-z0-9_$]*$/D', $name) !== 1) {
            throw new AbiException('The ABI item has no valid name.');
        }

        return $name . '(' . implode(',', self::types((array) ($item['inputs'] ?? []))) . ')';
    }

    /**
     * The canonical type strings of ABI JSON parameters ("tuple" becomes "(…)" with its components).
     *
     * @param array<int, array<string, mixed>> $params
     * @return list<string>
     */
    public static function types(array $params): array
    {
        $out = [];
        foreach (array_values($params) as $param) {
            $out[] = self::paramType($param);
        }

        return $out;
    }

    // ------------------------------------------------------------------ encoding

    /**
     * abi.encode($values) for $types, as 0x-prefixed lowercase hex.
     *
     * @param list<string> $types
     * @param array<int, mixed> $values
     */
    public static function encode(array $types, array $values): string
    {
        return '0x' . self::encodeTuple(array_map([self::class, 'parse'], array_values($types)), array_values($values), 'arguments');
    }

    /**
     * Calldata for a canonical signature: selector ‖ abi.encode(args).
     *
     * @param array<int, mixed> $args
     */
    public static function encodeCall(string $signature, array $args): string
    {
        [, $types] = self::parseSignature($signature);

        return self::selector($signature) . substr(self::encode($types, $args), 2);
    }

    /**
     * Calldata for an ABI JSON function item. $args is positional, or a map by input name; a tuple
     * argument may be a list or a map by component name.
     *
     * @param array<string, mixed> $function
     * @param array<array-key, mixed> $args
     */
    public static function encodeFunctionCall(array $function, array $args): string
    {
        $inputs = array_values((array) ($function['inputs'] ?? []));

        $encoded = self::encode(self::types($inputs), self::positional($inputs, $args, 'arguments'));

        return self::selector(self::signature($function)) . substr($encoded, 2);
    }

    /**
     * keccak256(abi.encode($values)) as 0x hex: the §12 attestation digests are computed this way.
     *
     * @param list<string> $types
     * @param array<int, mixed> $values
     */
    public static function keccakEncoded(array $types, array $values): string
    {
        return '0x' . Keccak::hash((string) hex2bin(substr(self::encode($types, $values), 2)));
    }

    // ------------------------------------------------------------------ decoding

    /**
     * abi.decode($data, ($types)) as a list of values.
     *
     * @param list<string> $types
     * @return list<mixed>
     */
    public static function decode(array $types, string $data): array
    {
        $bin = self::bytes($data, 'data');
        $parsed = array_map([self::class, 'parse'], array_values($types));

        return self::decodeTuple($parsed, $bin, 0, strlen($bin));
    }

    /**
     * Decodes against ABI JSON parameters (e.g. a function's "outputs"): a map by parameter name (its
     * index when unnamed), tuples as maps by component name.
     *
     * @param array<int, array<string, mixed>> $params
     * @return array<array-key, mixed>
     */
    public static function decodeParams(array $params, string $data): array
    {
        $params = array_values($params);

        return self::named($params, self::decode(self::types($params), $data));
    }

    /**
     * The arguments of calldata for an ABI JSON function item, by input name. The selector must match.
     *
     * @param array<string, mixed> $function
     * @return array<array-key, mixed>
     */
    public static function decodeFunctionCall(array $function, string $calldata): array
    {
        $hex = self::hex($calldata, 'calldata');
        $selector = self::selector(self::signature($function));
        if (strlen($hex) < 8 || '0x' . substr($hex, 0, 8) !== $selector) {
            throw new AbiException('The calldata does not start with the selector of ' . self::signature($function) . '.');
        }

        return self::decodeParams((array) ($function['inputs'] ?? []), '0x' . substr($hex, 8));
    }

    /**
     * An event log's arguments by name, from its topics and data. Indexed static values come from the
     * topics; an indexed dynamic value is only its keccak256, returned as the topic itself.
     *
     * @param array<string, mixed> $event ABI JSON event item
     * @param list<string> $topics
     * @return array<array-key, mixed>
     */
    public static function decodeLog(array $event, array $topics, string $data): array
    {
        $topics = array_values($topics);
        if (!($event['anonymous'] ?? false)) {
            $topic0 = strtolower((string) array_shift($topics));
            if ($topic0 !== self::eventTopic(self::signature($event))) {
                throw new AbiException('The log is not a ' . self::signature($event) . ' event.');
            }
        }
        $inputs = array_values((array) ($event['inputs'] ?? []));
        $plain = array_values(array_filter($inputs, static fn (array $p): bool => !($p['indexed'] ?? false)));
        $values = self::decode(self::types($plain), $data);
        $out = [];
        $plainIndex = 0;
        $topicIndex = 0;
        foreach ($inputs as $i => $param) {
            $key = self::key($param, $i);
            if ($param['indexed'] ?? false) {
                if (!isset($topics[$topicIndex])) {
                    throw new AbiException('The log has too few topics.');
                }
                $topic = $topics[$topicIndex++];
                $type = self::parse(self::paramType($param));
                $out[$key] = self::isDynamic($type) || $type['kind'] === 'tuple' || $type['kind'] === 'array'
                    ? strtolower($topic)
                    : self::decodeValue($type, self::bytes($topic, 'topic'), 0, 32);
                continue;
            }
            $out[$key] = self::namedValue($param, $values[$plainIndex++]);
        }

        return $out;
    }

    /**
     * Decodes revert data: Error(string), Panic(uint256), or a custom error found by selector among
     * $errors (ABI JSON error items, e.g. every "error" of the deployed contracts). Null for empty data;
     * an unknown selector gives name null.
     *
     * @param list<array<string, mixed>> $errors
     * @return array{name: string|null, signature: string|null, selector: string, args: array<array-key, mixed>}|null
     */
    public static function decodeRevert(string $data, array $errors = []): ?array
    {
        $hex = self::hex($data, 'revert data');
        if ($hex === '') {
            return null;
        }
        if (strlen($hex) < 8) {
            throw new AbiException('Revert data shorter than a selector.');
        }
        $selector = '0x' . substr($hex, 0, 8);
        $body = '0x' . substr($hex, 8);
        if ($selector === self::ERROR_STRING_SELECTOR) {
            [$message] = self::decode(['string'], $body);

            return [
                'name' => 'Error',
                'signature' => 'Error(string)',
                'selector' => $selector,
                'args' => ['message' => mb_scrub((string) $message, 'UTF-8')],
            ];
        }
        if ($selector === self::PANIC_SELECTOR) {
            [$code] = self::decode(['uint256'], $body);

            return ['name' => 'Panic', 'signature' => 'Panic(uint256)', 'selector' => $selector, 'args' => ['code' => $code]];
        }
        foreach ($errors as $error) {
            if (($error['type'] ?? 'error') !== 'error') {
                continue;
            }
            $signature = self::signature($error);
            if (self::selector($signature) === $selector) {
                return [
                    'name' => (string) $error['name'],
                    'signature' => $signature,
                    'selector' => $selector,
                    'args' => self::decodeParams((array) ($error['inputs'] ?? []), $body),
                ];
            }
        }

        return ['name' => null, 'signature' => null, 'selector' => $selector, 'args' => []];
    }

    /**
     * A decoded revert as one readable line, e.g. "NotAdmin(caller=0x22d4…)". Arguments are keys, hashes,
     * addresses and codes only (the contracts hold no personal data), so this is safe to log.
     *
     * @param array{name: string|null, signature: string|null, selector: string, args: array<array-key, mixed>}|null $revert
     */
    public static function describeRevert(?array $revert): string
    {
        if ($revert === null) {
            return 'reverted without data';
        }
        if ($revert['name'] === null) {
            return 'unknown error ' . $revert['selector'];
        }
        $parts = [];
        foreach ($revert['args'] as $key => $value) {
            $parts[] = (is_int($key) ? '' : $key . '=') . self::display($value);
        }

        return $revert['name'] . '(' . implode(', ', $parts) . ')';
    }

    // ------------------------------------------------------------------ helpers shared with callers

    /**
     * Whether $value is a 0x-prefixed 20-byte hex address (any case; checksums are not verified).
     */
    public static function isAddress(string $value): bool
    {
        return preg_match('/^0x[0-9a-fA-F]{40}$/D', $value) === 1;
    }

    /**
     * An address as lowercase 0x hex (the form MySQL stores); throws if it is not one.
     */
    public static function normaliseAddress(string $value): string
    {
        if (!self::isAddress($value)) {
            throw new AbiException('Not a 20-byte hex address.');
        }

        return strtolower($value);
    }

    /**
     * Whether $value is 0x-prefixed 32-byte hex.
     */
    public static function isBytes32(string $value): bool
    {
        return preg_match('/^0x[0-9a-fA-F]{64}$/D', $value) === 1;
    }

    /**
     * [name, list of canonical types] of a signature such as "importTenancy((bytes32,bytes32,uint64))".
     *
     * @return array{0: string, 1: list<string>}
     */
    public static function parseSignature(string $signature): array
    {
        if (preg_match('/^([A-Za-z_$][A-Za-z0-9_$]*)(\(.*\))$/Ds', $signature, $m) !== 1) {
            throw new AbiException('Not a function signature.');
        }
        $tuple = self::parse($m[2]);
        if ($tuple['kind'] !== 'tuple') {
            throw new AbiException('Not a function signature.');
        }

        return [$m[1], array_map(static fn (array $t): string => $t['canonical'], $tuple['components'])];
    }

    // ------------------------------------------------------------------ type parsing

    /**
     * @param array<string, mixed> $param
     */
    private static function paramType(array $param): string
    {
        $type = $param['type'] ?? null;
        if (!is_string($type)) {
            throw new AbiException('An ABI parameter has no type.');
        }
        if (str_starts_with($type, 'tuple')) {
            $suffix = substr($type, 5);
            if ($suffix !== '' && preg_match('/^(\[[0-9]*\])+$/D', $suffix) !== 1) {
                throw new AbiException('Malformed tuple type.');
            }

            return '(' . implode(',', self::types((array) ($param['components'] ?? []))) . ')' . $suffix;
        }

        return $type;
    }

    /**
     * @return array<string, mixed> {kind, canonical, bits?, size?, of?, length?, components?}
     */
    private static function parse(string $type): array
    {
        if (isset(self::$types[$type])) {
            return self::$types[$type];
        }
        $parsed = self::parseUncached(str_replace(' ', '', $type));
        if (count(self::$types) < 512) {
            self::$types[$type] = $parsed;
        }

        return $parsed;
    }

    /**
     * @return array<string, mixed>
     */
    private static function parseUncached(string $type): array
    {
        // Array suffix: the last [..] applies outermost.
        if (preg_match('/^(.*)\[([0-9]*)\]$/Ds', $type, $m) === 1 && self::balanced($m[1])) {
            $of = self::parse($m[1]);
            $length = $m[2] === '' ? null : (int) $m[2];
            if ($length === 0 || ($m[2] !== '' && (string) $length !== $m[2])) {
                throw new AbiException('Invalid fixed array length in type ' . $type . '.');
            }

            return ['kind' => 'array', 'of' => $of, 'length' => $length, 'canonical' => $of['canonical'] . '[' . $m[2] . ']'];
        }
        if (str_starts_with($type, '(') && str_ends_with($type, ')')) {
            $components = [];
            foreach (self::splitTopLevel(substr($type, 1, -1)) as $part) {
                $components[] = self::parse($part);
            }
            $canonical = '(' . implode(',', array_map(static fn (array $c): string => $c['canonical'], $components)) . ')';

            return ['kind' => 'tuple', 'components' => $components, 'canonical' => $canonical];
        }
        if ($type === 'address' || $type === 'bool' || $type === 'string' || $type === 'bytes') {
            return ['kind' => $type, 'canonical' => $type];
        }
        if ($type === 'uint') {
            $type = 'uint256';
        }
        if (preg_match('/^uint([0-9]{1,3})$/D', $type, $m) === 1) {
            $bits = (int) $m[1];
            if ($bits < 8 || $bits > 256 || $bits % 8 !== 0 || (string) $bits !== $m[1]) {
                throw new AbiException('Invalid integer type ' . $type . '.');
            }

            return ['kind' => 'uint', 'bits' => $bits, 'canonical' => $type];
        }
        if (preg_match('/^bytes([0-9]{1,2})$/D', $type, $m) === 1) {
            $size = (int) $m[1];
            if ($size < 1 || $size > 32 || (string) $size !== $m[1]) {
                throw new AbiException('Invalid fixed bytes type ' . $type . '.');
            }

            return ['kind' => 'fixedbytes', 'size' => $size, 'canonical' => $type];
        }

        throw new AbiException('Unsupported ABI type "' . $type . '".');
    }

    private static function balanced(string $type): bool
    {
        $depth = 0;
        for ($i = 0, $n = strlen($type); $i < $n; $i++) {
            if ($type[$i] === '(') {
                $depth++;
            } elseif ($type[$i] === ')') {
                $depth--;
                if ($depth < 0) {
                    return false;
                }
            }
        }

        return $depth === 0 && $type !== '';
    }

    /**
     * @return list<string>
     */
    private static function splitTopLevel(string $list): array
    {
        if ($list === '') {
            return [];
        }
        $parts = [];
        $depth = 0;
        $start = 0;
        for ($i = 0, $n = strlen($list); $i < $n; $i++) {
            $c = $list[$i];
            if ($c === '(') {
                $depth++;
            } elseif ($c === ')') {
                $depth--;
            } elseif ($c === ',' && $depth === 0) {
                $parts[] = substr($list, $start, $i - $start);
                $start = $i + 1;
            }
        }
        $parts[] = substr($list, $start);
        foreach ($parts as $part) {
            if ($part === '') {
                throw new AbiException('Empty component in a tuple type.');
            }
        }

        return $parts;
    }

    /**
     * @param array<string, mixed> $type
     */
    private static function isDynamic(array $type): bool
    {
        return match ($type['kind']) {
            'bytes', 'string' => true,
            'array' => $type['length'] === null || self::isDynamic($type['of']),
            'tuple' => array_reduce($type['components'], static fn (bool $carry, array $c): bool => $carry || self::isDynamic($c), false),
            default => false,
        };
    }

    /**
     * Size in bytes of a static type's encoding (its head).
     *
     * @param array<string, mixed> $type
     */
    private static function staticSize(array $type): int
    {
        return match ($type['kind']) {
            'array' => (int) $type['length'] * self::staticSize($type['of']),
            'tuple' => array_sum(array_map([self::class, 'staticSize'], $type['components'])),
            default => 32,
        };
    }

    // ------------------------------------------------------------------ encoding internals (hex, no 0x)

    /**
     * @param list<array<string, mixed>> $types
     * @param array<array-key, mixed> $values
     */
    private static function encodeTuple(array $types, array $values, string $what): string
    {
        if (!array_is_list($values) || count($values) !== count($types)) {
            throw new AbiException('Expected ' . count($types) . ' values for the ' . $what . ', got ' . count($values) . '.');
        }
        $headSize = 0;
        foreach ($types as $type) {
            $headSize += self::isDynamic($type) ? 32 : self::staticSize($type);
        }
        $heads = '';
        $tails = '';
        foreach ($types as $i => $type) {
            $encoded = self::encodeValue($type, $values[$i], $what . '[' . $i . ']');
            if (self::isDynamic($type)) {
                $heads .= self::uintWord((string) ($headSize + intdiv(strlen($tails), 2)), 256, 'offset');
                $tails .= $encoded;
            } else {
                $heads .= $encoded;
            }
        }

        return $heads . $tails;
    }

    /**
     * @param array<string, mixed> $type
     */
    private static function encodeValue(array $type, mixed $value, string $where): string
    {
        switch ($type['kind']) {
            case 'uint':
                return self::uintWord($value, (int) $type['bits'], $where);
            case 'address':
                if (!is_string($value) || !self::isAddress($value)) {
                    throw new AbiException('Value ' . $where . ' is not an address.');
                }

                return str_repeat('0', 24) . strtolower(substr($value, 2));
            case 'bool':
                if (!is_bool($value)) {
                    throw new AbiException('Value ' . $where . ' is not a bool.');
                }

                return str_repeat('0', 63) . ($value ? '1' : '0');
            case 'fixedbytes':
                $size = (int) $type['size'];
                if (!is_string($value) || preg_match('/^0x[0-9a-fA-F]{' . (2 * $size) . '}$/D', $value) !== 1) {
                    throw new AbiException('Value ' . $where . ' is not ' . $size . ' bytes of 0x hex.');
                }

                return str_pad(strtolower(substr($value, 2)), 64, '0');
            case 'bytes':
                if (!is_string($value) || preg_match('/^0x(?:[0-9a-fA-F]{2})*$/D', $value) !== 1) {
                    throw new AbiException('Value ' . $where . ' is not 0x hex bytes.');
                }

                return self::dynamicBytes(strtolower(substr($value, 2)));
            case 'string':
                if (!is_string($value)) {
                    throw new AbiException('Value ' . $where . ' is not a string.');
                }

                return self::dynamicBytes(bin2hex($value));
            case 'array':
                if (!is_array($value) || !array_is_list($value)) {
                    throw new AbiException('Value ' . $where . ' is not a list.');
                }
                if ($type['length'] !== null && count($value) !== $type['length']) {
                    throw new AbiException('Value ' . $where . ' must hold ' . $type['length'] . ' items.');
                }
                $body = self::encodeTuple(array_fill(0, count($value), $type['of']), $value, $where);

                return $type['length'] === null ? self::uintWord((string) count($value), 256, $where) . $body : $body;
            case 'tuple':
                if (!is_array($value)) {
                    throw new AbiException('Value ' . $where . ' is not a tuple (list).');
                }

                return self::encodeTuple($type['components'], $value, $where);
        }

        throw new AbiException('Unsupported ABI type.');
    }

    private static function dynamicBytes(string $hex): string
    {
        $length = intdiv(strlen($hex), 2);
        $padded = $length % 32 === 0 ? $hex : $hex . str_repeat('0', 2 * (32 - $length % 32));

        return self::uintWord((string) $length, 256, 'length') . $padded;
    }

    /**
     * One 32-byte word (64 hex) of an unsigned integer given as int, decimal string or 0x hex.
     */
    private static function uintWord(mixed $value, int $bits, string $where): string
    {
        if (is_int($value)) {
            if ($value < 0) {
                throw new AbiException('Value ' . $where . ' is negative.');
            }
            $hex = dechex($value);
        } elseif (is_string($value) && preg_match('/^0x[0-9a-fA-F]+$/D', $value) === 1) {
            $hex = strtolower(substr($value, 2));
        } elseif (is_string($value) && preg_match('/^[0-9]+$/D', $value) === 1) {
            $hex = self::decimalToHex($value);
        } else {
            throw new AbiException('Value ' . $where . ' is not an unsigned integer.');
        }
        $hex = ltrim($hex, '0');
        if (strlen($hex) * 4 > $bits && strlen(self::trimmedBits($hex)) > $bits) {
            throw new AbiException('Value ' . $where . ' does not fit uint' . $bits . '.');
        }

        return str_pad($hex, 64, '0', STR_PAD_LEFT);
    }

    /**
     * The binary digits of a hex number without leading zeros (for the exact bit-width check).
     */
    private static function trimmedBits(string $hex): string
    {
        if ($hex === '') {
            return '';
        }
        $first = str_pad(decbin((int) hexdec($hex[0])), 4, '0', STR_PAD_LEFT);

        return ltrim($first, '0') . str_repeat('0', 4 * (strlen($hex) - 1));
    }

    // ------------------------------------------------------------------ decoding internals (binary)

    /**
     * @param list<array<string, mixed>> $types
     * @return list<mixed>
     */
    private static function decodeTuple(array $types, string $bin, int $offset, int $end): array
    {
        $out = [];
        $pos = $offset;
        foreach ($types as $type) {
            if (self::isDynamic($type)) {
                $relative = self::readLength($bin, $pos, $end);
                $start = $offset + $relative;
                if ($start > $end) {
                    throw new AbiException('A dynamic value points outside the data.');
                }
                $out[] = self::decodeValue($type, $bin, $start, $end);
                $pos += 32;
            } else {
                $out[] = self::decodeValue($type, $bin, $pos, $end);
                $pos += self::staticSize($type);
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $type
     */
    private static function decodeValue(array $type, string $bin, int $pos, int $end): mixed
    {
        switch ($type['kind']) {
            case 'uint':
                $word = self::word($bin, $pos, $end);
                $hex = ltrim(bin2hex($word), '0');
                if (strlen(self::trimmedBits($hex)) > (int) $type['bits']) {
                    throw new AbiException('A uint' . $type['bits'] . ' value has dirty high bits.');
                }

                return self::hexToInt($hex);
            case 'address':
                $word = self::word($bin, $pos, $end);
                if (substr($word, 0, 12) !== str_repeat("\0", 12)) {
                    throw new AbiException('An address value has dirty high bytes.');
                }

                return '0x' . bin2hex(substr($word, 12));
            case 'bool':
                $word = self::word($bin, $pos, $end);
                if (substr($word, 0, 31) !== str_repeat("\0", 31) || ($word[31] !== "\0" && $word[31] !== "\1")) {
                    throw new AbiException('A bool value is not 0 or 1.');
                }

                return $word[31] === "\1";
            case 'fixedbytes':
                $word = self::word($bin, $pos, $end);
                $size = (int) $type['size'];
                if (substr($word, $size) !== str_repeat("\0", 32 - $size)) {
                    throw new AbiException('A bytes' . $size . ' value has dirty padding.');
                }

                return '0x' . bin2hex(substr($word, 0, $size));
            case 'bytes':
            case 'string':
                $length = self::readLength($bin, $pos, $end);
                $start = $pos + 32;
                if ($length > $end - $start) {
                    throw new AbiException('A ' . $type['kind'] . ' value runs past the data.');
                }
                $raw = substr($bin, $start, $length);
                $padding = (32 - $length % 32) % 32;
                if ($padding > 0 && ($start + $length + $padding > $end || substr($bin, $start + $length, $padding) !== str_repeat("\0", $padding))) {
                    throw new AbiException('A ' . $type['kind'] . ' value has dirty or missing padding.');
                }

                return $type['kind'] === 'bytes' ? '0x' . bin2hex($raw) : $raw;
            case 'array':
                if ($type['length'] === null) {
                    $count = self::readLength($bin, $pos, $end);
                    $pos += 32;
                    if ($count > intdiv($end - $pos, 32)) {
                        throw new AbiException('An array length exceeds the data.');
                    }
                } else {
                    $count = (int) $type['length'];
                }

                return self::decodeTuple(array_fill(0, $count, $type['of']), $bin, $pos, $end);
            case 'tuple':
                return self::decodeTuple($type['components'], $bin, $pos, $end);
        }

        throw new AbiException('Unsupported ABI type.');
    }

    private static function word(string $bin, int $pos, int $end): string
    {
        if ($pos < 0 || $pos + 32 > $end) {
            throw new AbiException('The data is too short.');
        }

        return substr($bin, $pos, 32);
    }

    /**
     * A word used as an offset or length: must fit comfortably in a PHP int.
     */
    private static function readLength(string $bin, int $pos, int $end): int
    {
        $word = self::word($bin, $pos, $end);
        if (substr($word, 0, 24) !== str_repeat("\0", 24)) {
            throw new AbiException('An offset or length is out of range.');
        }
        $value = (int) hexdec(bin2hex(substr($word, 24)));
        if ($value > $end) {
            throw new AbiException('An offset or length is out of range.');
        }

        return $value;
    }

    // ------------------------------------------------------------------ naming (ABI JSON)

    /**
     * @param list<array<string, mixed>> $params
     * @param list<mixed> $values
     * @return array<array-key, mixed>
     */
    private static function named(array $params, array $values): array
    {
        $out = [];
        foreach ($params as $i => $param) {
            $out[self::key($param, $i)] = self::namedValue($param, $values[$i]);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $param
     */
    private static function namedValue(array $param, mixed $value): mixed
    {
        $type = (string) ($param['type'] ?? '');
        if (!str_starts_with($type, 'tuple')) {
            return $value;
        }
        $components = array_values((array) ($param['components'] ?? []));
        $suffix = substr($type, 5);
        if ($suffix === '') {
            return self::named($components, $value);
        }
        // tuple[] / tuple[k] (possibly nested): name the elements one level down.
        $inner = $param;
        $inner['type'] = 'tuple' . (string) preg_replace('/\[[0-9]*\]$/', '', $suffix);

        return array_map(static fn (mixed $item): mixed => self::namedValue($inner, $item), $value);
    }

    /**
     * @param array<string, mixed> $param
     */
    private static function key(array $param, int $index): string|int
    {
        $name = $param['name'] ?? '';

        return is_string($name) && $name !== '' ? $name : $index;
    }

    /**
     * Arguments in input order: a list as is, or a map by input name; tuple values likewise.
     *
     * @param list<array<string, mixed>> $params
     * @param array<array-key, mixed> $values
     * @return list<mixed>
     */
    private static function positional(array $params, array $values, string $what): array
    {
        if (!array_is_list($values)) {
            $ordered = [];
            foreach ($params as $i => $param) {
                $key = self::key($param, $i);
                if (!array_key_exists($key, $values)) {
                    throw new AbiException('Missing ' . $what . ' value "' . $key . '".');
                }
                $ordered[] = $values[$key];
            }
            if (count($values) !== count($params)) {
                throw new AbiException('Unexpected extra ' . $what . ' values.');
            }
            $values = $ordered;
        }
        if (count($values) !== count($params)) {
            throw new AbiException('Expected ' . count($params) . ' ' . $what . ', got ' . count($values) . '.');
        }
        foreach ($params as $i => $param) {
            $type = (string) ($param['type'] ?? '');
            if ($type === 'tuple' && is_array($values[$i])) {
                $values[$i] = self::positional(array_values((array) ($param['components'] ?? [])), $values[$i], 'tuple components');
            }
        }

        return $values;
    }

    // ------------------------------------------------------------------ numbers and bytes

    private static function signatureHash(string $signature): string
    {
        if (!isset(self::$hashes[$signature])) {
            if (count(self::$hashes) >= 1024) {
                self::$hashes = [];
            }
            self::$hashes[$signature] = '0x' . Keccak::hash($signature);
        }

        return self::$hashes[$signature];
    }

    /**
     * Lowercase hex without 0x of a 0x-prefixed (or bare) even-length hex string.
     */
    private static function hex(string $data, string $what): string
    {
        $hex = str_starts_with($data, '0x') || str_starts_with($data, '0X') ? substr($data, 2) : $data;
        if (preg_match('/^(?:[0-9a-fA-F]{2})*$/D', $hex) !== 1) {
            throw new AbiException('The ' . $what . ' is not even-length hex.');
        }

        return strtolower($hex);
    }

    private static function bytes(string $data, string $what): string
    {
        return (string) hex2bin(self::hex($data, $what));
    }

    /**
     * A hex number (no 0x, no leading zeros) as an int when it fits PHP_INT_MAX, else a decimal string.
     */
    private static function hexToInt(string $hex): int|string
    {
        if ($hex === '') {
            return 0;
        }
        if (strlen($hex) < 16 || (strlen($hex) === 16 && strcmp($hex, '7fffffffffffffff') <= 0)) {
            return (int) hexdec($hex);
        }

        return self::hexToDecimal($hex);
    }

    /**
     * Arbitrary-length hex to decimal, in base-10^7 limbs (little-endian).
     */
    public static function hexToDecimal(string $hex): string
    {
        $hex = ltrim(strtolower(str_starts_with($hex, '0x') ? substr($hex, 2) : $hex), '0');
        if ($hex === '') {
            return '0';
        }
        if (preg_match('/^[0-9a-f]+$/D', $hex) !== 1) {
            throw new AbiException('Not a hex number.');
        }
        $limbs = [0];
        foreach (str_split($hex) as $digit) {
            $carry = (int) hexdec($digit);
            foreach ($limbs as $i => $limb) {
                $value = $limb * 16 + $carry;
                $limbs[$i] = $value % 10000000;
                $carry = intdiv($value, 10000000);
            }
            while ($carry > 0) {
                $limbs[] = $carry % 10000000;
                $carry = intdiv($carry, 10000000);
            }
        }
        $out = (string) array_pop($limbs);
        foreach (array_reverse($limbs) as $limb) {
            $out .= str_pad((string) $limb, 7, '0', STR_PAD_LEFT);
        }

        return $out;
    }

    /**
     * Arbitrary-length decimal to lowercase hex (no 0x).
     */
    public static function decimalToHex(string $decimal): string
    {
        if (preg_match('/^[0-9]+$/D', $decimal) !== 1) {
            throw new AbiException('Not a decimal number.');
        }
        $digits = ltrim($decimal, '0');
        $hex = '';
        while ($digits !== '') {
            $quotient = '';
            $remainder = 0;
            foreach (str_split($digits, 6) as $chunk) {
                $value = $remainder * (10 ** strlen($chunk)) + (int) $chunk;
                $q = intdiv($value, 16);
                $remainder = $value % 16;
                $quotient .= str_pad((string) $q, strlen($chunk), '0', STR_PAD_LEFT);
            }
            $hex = dechex($remainder) . $hex;
            $digits = ltrim($quotient, '0');
        }

        return $hex === '' ? '0' : $hex;
    }

    private static function display(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_array($value)) {
            return '[' . implode(', ', array_map([self::class, 'display'], $value)) . ']';
        }

        return (string) $value;
    }
}
