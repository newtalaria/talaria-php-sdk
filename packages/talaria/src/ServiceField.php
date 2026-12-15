<?php

declare(strict_types=1);

namespace Talaria;

/**
 * OTel service.name / service.version for event and analytics ingest (K-1).
 *
 * The server accepts ^[A-Za-z0-9][A-Za-z0-9._+@-]{0,127}$ and rejects the event
 * otherwise, so the SDK cleans the value instead: trimmed, other characters
 * become "-", leading separators dropped, max 128. Empty means "not sent".
 */
final class ServiceField
{
    public static function normalize(mixed $raw): ?string
    {
        if (!is_string($raw)) {
            return null;
        }
        $cleaned = (string) preg_replace('/[^A-Za-z0-9._+@-]+/', '-', trim($raw));
        $cleaned = substr((string) preg_replace('/^[^A-Za-z0-9]+/', '', $cleaned), 0, 128);

        return $cleaned !== '' ? $cleaned : null;
    }
}
