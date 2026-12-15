<?php

declare(strict_types=1);

namespace Talaria\Tests;

use PHPUnit\Framework\TestCase;
use Talaria\Analytics\AnalyticsEvent;
use Talaria\Analytics\AnalyticsEventKind;
use Talaria\Config;
use Talaria\Event;
use Talaria\ServiceField;
use Talaria\SeverityLevel;

final class W5ServiceTest extends TestCase
{
    public function testNormalizeCleansValues(): void
    {
        self::assertSame('web', ServiceField::normalize('  web '));
        self::assertSame('My-App-v2', ServiceField::normalize('My App/v2'));
        self::assertSame('x', ServiceField::normalize('-_x'));
        self::assertSame(128, strlen((string) ServiceField::normalize(str_repeat('a', 200))));
        self::assertNull(ServiceField::normalize('  '));
        self::assertNull(ServiceField::normalize(null));
    }

    public function testConfigDefaultsAndVersionFromRelease(): void
    {
        $config = new Config(['url' => 'http://127.0.0.1:9', 'apiKey' => 'tal_sk_test_nz1_x', 'release' => 'api@1.2.3']);
        self::assertSame('php', $config->serviceName);
        self::assertSame('api@1.2.3', $config->serviceVersion);

        $explicit = new Config(['url' => 'http://127.0.0.1:9', 'apiKey' => 'tal_sk_test_nz1_x', 'release' => 'r1', 'serviceName' => 'billing api', 'serviceVersion' => '2.0.0']);
        self::assertSame('billing-api', $explicit->serviceName);
        self::assertSame('2.0.0', $explicit->serviceVersion);
    }

    public function testWireCarriesTopLevelFields(): void
    {
        $event = new Event(message: 'boom', level: SeverityLevel::Error, tags: ['service' => 'plain'], serviceName: 'api', serviceVersion: '1.0');
        $wire = $event->toWire();
        self::assertSame('api', $wire['serviceName']);
        self::assertSame('1.0', $wire['serviceVersion']);
        self::assertSame('plain', $wire['tags']['service']);

        $analytics = new AnalyticsEvent(name: 'signup', kind: AnalyticsEventKind::Track, anonymousId: 'a', sessionId: 's', timestamp: '2026-12-15T00:00:00Z', serviceName: 'api', serviceVersion: '1.0');
        $aw = $analytics->toWire();
        self::assertSame('api', $aw['serviceName']);
        self::assertSame('1.0', $aw['serviceVersion']);
    }
}
