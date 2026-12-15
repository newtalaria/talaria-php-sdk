<?php

declare(strict_types=1);

namespace Talaria\Tests;

use PHPUnit\Framework\TestCase;
use Talaria\Sdk;
use Talaria\TalariaClient;
use Talaria\Tracing\SpanKind;

final class W2ContractTest extends TestCase
{
    /**
     * @param array<string, mixed> $options
     */
    private function client(FakeTransport $events, FakeSpanTransport $spans, array $options = []): TalariaClient
    {
        $client = new TalariaClient(array_merge([
            'url' => 'https://api.example.com',
            'apiKey' => \Talaria\Credential::example(),
            'defaultIntegrations' => false,
            'maxBatchSize' => 50,
            'flushIntervalMs' => 60_000,
        ], $options), $events, spanTransport: $spans);
        $client->getConfig()->applySdkDocument([
            'schemaVersion' => 1,
            'active' => true,
            'tracing' => ['enabled' => true, 'tracesSampleRate' => 1.0],
        ]);

        return $client;
    }

    public function testEveryEventCarriesSdkVersion(): void
    {
        $events = new FakeTransport();
        $client = $this->client($events, new FakeSpanTransport());
        $client->captureException(new \RuntimeException('boom'));
        $client->info('hello');
        $client->flush();

        self::assertCount(2, $events->allEvents());
        foreach ($events->allEvents() as $event) {
            self::assertSame(Sdk::VERSION, $event->toWire()['sdkVersion'] ?? null);
        }
    }

    public function testServiceNameOptionNamesSpanResource(): void
    {
        $spans = new FakeSpanTransport();
        $client = $this->client(new FakeTransport(), $spans, ['serviceName' => 'checkout-api']);
        $client->startTransaction('GET /cart', SpanKind::Server)->end();
        $client->flush();

        $wire = $spans->allSpans()[0]->toWire();
        self::assertSame('checkout-api', $wire['resource']['service.name'] ?? null);
    }

    public function testServiceTagIsPlainAndNameDefaultsToPhp(): void
    {
        $spans = new FakeSpanTransport();
        $client = $this->client(new FakeTransport(), $spans, ['tags' => ['service' => 'worker']]);
        $client->startTransaction('job', SpanKind::Internal)->end();
        $client->flush();
        self::assertSame('php', $spans->allSpans()[0]->toWire()['resource']['service.name'] ?? null);

        $spans = new FakeSpanTransport();
        $client = $this->client(new FakeTransport(), $spans);
        $client->startTransaction('job', SpanKind::Internal)->end();
        $client->flush();
        self::assertSame('php', $spans->allSpans()[0]->toWire()['resource']['service.name'] ?? null);
    }
}
