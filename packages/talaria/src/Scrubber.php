<?php

declare(strict_types=1);

namespace Talaria;

/**
 * Default key-name scrubber (C30). Values under credential-like keys in tags,
 * extra and breadcrumb data become "[Filtered]" before an event is sent.
 * Always on; add key names with the scrubFields option, or change events
 * further with beforeSend.
 */
final class Scrubber
{
    public const FILTERED = '[Filtered]';

    private const SENSITIVE_SUFFIXES = [
        'password', 'passwd', 'pwd', 'secret', 'token', 'apikey', 'authorization', 'auth',
        'cookie', 'creditcard', 'cardnumber', 'cvv', 'cvc', 'ssn', 'privatekey',
    ];

    /** @var list<string> */
    private static array $extraSuffixes = [];

    private static function normalize(string $key): string
    {
        return (string) preg_replace('/[^a-z0-9]/', '', strtolower($key));
    }

    /**
     * Extra key names (the scrubFields option), matched like the defaults:
     * case and separators ignored, suffix match. Replaces the previous list.
     *
     * @param array<mixed> $fields
     */
    public static function setExtraFields(array $fields): void
    {
        $out = [];
        foreach ($fields as $field) {
            if (is_string($field) && ($n = self::normalize($field)) !== '') {
                $out[] = $n;
            }
        }
        self::$extraSuffixes = $out;
    }

    public static function isSensitiveKey(string $key): bool
    {
        $normalized = self::normalize($key);
        if ($normalized === '') {
            return false;
        }
        foreach ([...self::SENSITIVE_SUFFIXES, ...self::$extraSuffixes] as $suffix) {
            if (str_ends_with($normalized, $suffix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<mixed> $value
     * @return array<mixed>
     */
    public static function scrub(array $value, int $depth = 0): array
    {
        if ($depth > 8) {
            return $value;
        }
        foreach ($value as $key => $item) {
            if (is_string($key) && self::isSensitiveKey($key) && $item !== null && $item !== '') {
                $value[$key] = self::FILTERED;
                continue;
            }
            if (is_array($item)) {
                $value[$key] = self::scrub($item, $depth + 1);
            }
        }

        return $value;
    }

    public static function scrubJson(string $json): string
    {
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) {
            return $json;
        }
        $scrubbed = self::scrub($decoded);
        if ($scrubbed === $decoded) {
            return $json;
        }
        $encoded = json_encode($scrubbed, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);

        return $encoded === false ? $json : $encoded;
    }
}
