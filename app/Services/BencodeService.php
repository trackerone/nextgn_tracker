<?php

declare(strict_types=1);

namespace App\Services;

use InvalidArgumentException;

final class BencodeService
{
    private const MAX_DEPTH = 64;

    public function encode(mixed $value): string
    {
        return $this->encodeValue($value, 0);
    }

    private function encodeValue(mixed $value, int $depth): string
    {
        if (is_int($value)) {
            return 'i'.$value.'e';
        }

        if (is_string($value)) {
            return strlen($value).':'.$value;
        }

        $dictionary = $value instanceof BencodeDictionary;
        if ($dictionary) {
            $value = $value->entries;
        }
        if (is_array($value)) {
            if ($depth >= self::MAX_DEPTH) {
                throw new InvalidArgumentException('Bencode nesting exceeds 64 containers.');
            }
            if (! $dictionary && array_is_list($value)) {
                $out = 'l';
                foreach ($value as $item) {
                    $out .= $this->encodeValue($item, $depth + 1);
                }

                return $out.'e';
            }

            $keys = array_keys($value);
            foreach ($keys as $k) {
                if (! $dictionary && ! is_string($k)) {
                    throw new InvalidArgumentException('Dictionary keys must be strings.');
                }
            }

            sort($keys, SORT_STRING);

            $out = 'd';
            foreach ($keys as $k) {
                $out .= $this->encode((string) $k);
                $out .= $this->encodeValue($value[$k], $depth + 1);
            }

            return $out.'e';
        }

        throw new InvalidArgumentException('Unsupported type for bencode encode.');
    }

    /**
     * @return mixed
     */
    public function decode(string $payload)
    {
        $offset = 0;
        $len = strlen($payload);

        $value = $this->decodeValue($payload, $offset, $len);

        if ($offset !== $len) {
            throw new InvalidArgumentException('Trailing data after bencode value.');
        }

        return $value;
    }

    /**
     * @return mixed
     */
    private function decodeValue(string $payload, int &$offset, int $len, int $depth = 0)
    {
        if ($offset >= $len) {
            throw new InvalidArgumentException('Unexpected end of payload.');
        }

        $char = $payload[$offset];

        if (($char === 'd' || $char === 'l') && $depth >= self::MAX_DEPTH) {
            throw new InvalidArgumentException('Bencode nesting exceeds 64 containers.');
        }

        return match ($char) {
            'i' => $this->decodeInteger($payload, $offset, $len),
            'l' => $this->decodeList($payload, $offset, $len, $depth + 1),
            'd' => $this->decodeDictionary($payload, $offset, $len, $depth + 1),
            default => ($char >= '0' && $char <= '9')
                ? $this->decodeString($payload, $offset, $len)
                : throw new InvalidArgumentException('Invalid bencode value type at offset '.$offset.'.'),
        };
    }

    private function decodeInteger(string $payload, int &$offset, int $len): int
    {
        if ($offset >= $len || $payload[$offset] !== 'i') {
            throw new InvalidArgumentException('Invalid integer prefix.');
        }

        $offset++; // skip 'i'

        $end = strpos($payload, 'e', $offset);
        if ($end === false) {
            throw new InvalidArgumentException('Integer not terminated.');
        }

        $raw = substr($payload, $offset, $end - $offset);

        if ($raw === '' || ($raw !== '0' && $raw[0] === '0') || $raw === '-0') {
            throw new InvalidArgumentException('Invalid integer encoding.');
        }

        if (! preg_match('/^-?\d+$/', $raw)) {
            throw new InvalidArgumentException('Invalid integer encoding.');
        }

        $offset = $end + 1; // skip 'e'

        $value = filter_var($raw, FILTER_VALIDATE_INT);
        if ($value === false) {
            throw new InvalidArgumentException('Integer outside supported range.');
        }

        return $value;
    }

    private function decodeString(string $payload, int &$offset, int $len): string
    {
        $colon = strpos($payload, ':', $offset);
        if ($colon === false) {
            throw new InvalidArgumentException('String length delimiter missing.');
        }

        $rawLen = substr($payload, $offset, $colon - $offset);
        if ($rawLen === '' || ! ctype_digit($rawLen)) {
            throw new InvalidArgumentException('Invalid string length.');
        }

        $strLen = (int) $rawLen;
        $offset = $colon + 1;

        if ($offset + $strLen > $len) {
            throw new InvalidArgumentException('String exceeds payload length.');
        }

        $value = substr($payload, $offset, $strLen);
        $offset += $strLen;

        return $value;
    }

    /**
     * @return array<int, mixed>
     */
    private function decodeList(string $payload, int &$offset, int $len, int $depth): array
    {
        if ($offset >= $len || $payload[$offset] !== 'l') {
            throw new InvalidArgumentException('Invalid list prefix.');
        }

        $offset++; // skip 'l'
        $items = [];

        while (true) {
            if ($offset >= $len) {
                throw new InvalidArgumentException('List not terminated.');
            }

            if ($payload[$offset] === 'e') {
                $offset++; // consume list terminator

                return $items;
            }

            $items[] = $this->decodeValue($payload, $offset, $len, $depth);
        }
    }

    /**
     * @return array<string, mixed>|BencodeDictionary
     */
    private function decodeDictionary(string $payload, int &$offset, int $len, int $depth): array|BencodeDictionary
    {
        if ($offset >= $len || $payload[$offset] !== 'd') {
            throw new InvalidArgumentException('Invalid dictionary prefix.');
        }

        $offset++; // skip 'd'
        $items = [];
        $numericKey = false;

        while (true) {
            if ($offset >= $len) {
                throw new InvalidArgumentException('Dictionary not terminated.');
            }

            if ($payload[$offset] === 'e') {
                $offset++; // consume dict terminator

                // PHP collapses numeric string keys to integers and treats [] as a list.
                if ($items === [] || $numericKey) {
                    return new BencodeDictionary($items);
                }

                return $items;
            }

            $c = $payload[$offset];
            if (! ($c >= '0' && $c <= '9')) {
                throw new InvalidArgumentException('Dictionary key must be a string.');
            }

            $key = $this->decodeString($payload, $offset, $len);
            if (array_key_exists($key, $items)) {
                throw new InvalidArgumentException('Duplicate bencode dictionary key.');
            }
            $numericKey = $numericKey || (string) (int) $key === $key;
            $items[$key] = $this->decodeValue($payload, $offset, $len, $depth);
        }
    }

    /**
     * Copy encoded values verbatim so unknown info extensions retain their exact bytes.
     *
     * @return array{payload: string, info: string}
     */
    public function torrentEnvelope(string $payload, ?string $announce = null): array
    {
        if (! str_starts_with($payload, 'd')) {
            throw new InvalidArgumentException('Expected a torrent dictionary.');
        }

        $offset = 1;
        $length = strlen($payload);
        $fields = [];
        while ($offset < $length && $payload[$offset] !== 'e') {
            $key = $this->decodeString($payload, $offset, $length);
            if (isset($fields[$key])) {
                throw new InvalidArgumentException('Duplicate torrent field.');
            }
            $start = $offset;
            $this->decodeValue($payload, $offset, $length);
            $fields[$key] = substr($payload, $start, $offset - $start);
        }
        if ($offset !== $length - 1 || ! isset($fields['info'])) {
            throw new InvalidArgumentException('Invalid torrent dictionary.');
        }

        unset($fields['comment'], $fields['url-list'], $fields['httpseeds'], $fields['nodes']);
        if ($announce !== null) {
            $fields['announce'] = $this->encode($announce);
            unset($fields['announce-list']);
        }

        ksort($fields, SORT_STRING);
        $result = 'd';
        foreach ($fields as $key => $value) {
            $result .= $this->encode((string) $key).$value;
        }

        return ['payload' => $result.'e', 'info' => $fields['info']];
    }
}
