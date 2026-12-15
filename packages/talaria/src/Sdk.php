<?php

declare(strict_types=1);

namespace Talaria;

/**
 * SDK identity sent with every event (stored as events.sdk_version).
 * Bump VERSION with each talaria/talaria release.
 */
final class Sdk
{
    public const NAME = 'talaria-php';
    public const VERSION = '3.1.1';
}
