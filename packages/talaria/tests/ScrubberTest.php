<?php

declare(strict_types=1);

namespace Talaria\Tests;

use PHPUnit\Framework\TestCase;
use Talaria\Event;
use Talaria\Scrubber;
use Talaria\SeverityLevel;

final class ScrubberTest extends TestCase
{
    public function testScrubFieldsAddNamesOnTopOfTheDefaults(): void
    {
        try {
            new \Talaria\TalariaClient(['apiKey' => '', 'scrubFields' => ['customerRef', 'ird_number', 7, '']]);
            self::assertTrue(Scrubber::isSensitiveKey('customer_ref'));
            self::assertTrue(Scrubber::isSensitiveKey('billing.IRD-Number'));
            self::assertTrue(Scrubber::isSensitiveKey('password'));
            self::assertSame(['customerRef' => '[Filtered]', 'plan' => 'pro'], Scrubber::scrub(['customerRef' => 'C1', 'plan' => 'pro']));
            Scrubber::setExtraFields(['beta']);
            self::assertFalse(Scrubber::isSensitiveKey('customerRef'));
        } finally {
            Scrubber::setExtraFields([]);
        }
    }

    public function testMatchesCredentialKeyNames(): void
    {
        foreach (['password', 'X-Api-Key', 'api_key', 'Authorization', 'csrf_token', 'set-cookie', 'clientSecret', 'card_number', 'cvv'] as $key) {
            self::assertTrue(Scrubber::isSensitiveKey($key), $key);
        }
        foreach (['gen_ai.usage.input_tokens', 'cache.key', 'author', 'service', 'route', 'sessionId'] as $key) {
            self::assertFalse(Scrubber::isSensitiveKey($key), $key);
        }
    }

    public function testEventWireIsScrubbed(): void
    {
        $event = new Event(
            message: 'boom',
            level: SeverityLevel::Error,
            tags: ['api_key' => 'k', 'route' => '/x'],
            extraJson: '{"user":{"password":"p","name":"a"}}',
            breadcrumbs: [['message' => 'login', 'data' => ['token' => 't']]],
        );
        $wire = $event->toWire();
        self::assertSame(['api_key' => '[Filtered]', 'route' => '/x'], $wire['tags']);
        self::assertSame(['user' => ['password' => '[Filtered]', 'name' => 'a']], json_decode($wire['extraJson'], true));
        self::assertSame('[Filtered]', $wire['breadcrumbs'][0]['data']['token']);
    }

    public function testCleanExtraJsonIsUntouched(): void
    {
        self::assertSame('{"a":1}', Scrubber::scrubJson('{"a":1}'));
        self::assertSame('not json', Scrubber::scrubJson('not json'));
    }
}
