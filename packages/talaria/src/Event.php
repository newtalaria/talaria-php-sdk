<?php

declare(strict_types=1);

namespace Talaria;

use Talaria\Transport\PartialFailure;

/**
 * In-memory event ready to serialize as IngestEventInput.
 */
final class Event
{
    /**
     * @param array<string, string>|null $tags
     * @param array<string, mixed>|null $exception Wire-ready ExceptionDataDto tree
     */
    public function __construct(
        public readonly string $message,
        public readonly SeverityLevel $level,
        public readonly ?string $eventType = null,
        public readonly ?string $title = null,
        public readonly ?string $stackTrace = null,
        public readonly ?string $release = null,
        public readonly ?string $commitSha = null,
        public readonly ?string $userId = null,
        public readonly ?string $sessionId = null,
        public readonly ?string $requestId = null,
        public readonly ?string $url = null,
        public readonly ?array $tags = null,
        public readonly ?string $extraJson = null,
        public readonly ?string $timestamp = null,
        public readonly ?array $exception = null,
        public readonly ?string $platform = null,
        public readonly ?string $traceId = null,
        public readonly ?string $spanId = null,
        /** @var list<array<string, mixed>>|null */
        public readonly ?array $breadcrumbs = null,
        public readonly ?string $userAgent = null,
        public readonly ?string $anonymousId = null,
        public readonly ?string $releaseRefKind = null,
        public readonly ?string $sdkVersion = null,
        public readonly ?string $serviceName = null,
        public readonly ?string $serviceVersion = null,
    ) {
        if (trim($message) === '') {
            throw new \InvalidArgumentException('Event message must not be empty.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function toWire(): array
    {
        $wire = [
            // Stable across retries so a resend is deduplicated by the server.
            'eventId' => PartialFailure::clientEventId($this),
            'message' => $this->message,
            'level' => $this->level->value,
            'eventType' => $this->eventType ?? $this->level->toEventType(),
        ];

        if ($this->title !== null && $this->title !== '') {
            $wire['title'] = $this->title;
        }
        if ($this->stackTrace !== null && $this->stackTrace !== '') {
            $wire['stackTrace'] = $this->stackTrace;
        }
        if ($this->exception !== null && $this->exception !== []) {
            $wire['exception'] = $this->exception;
        }
        if ($this->platform !== null && $this->platform !== '') {
            $wire['platform'] = $this->platform;
        }
        if ($this->sdkVersion !== null && $this->sdkVersion !== '') {
            $wire['sdkVersion'] = $this->sdkVersion;
        }
        if ($this->release !== null && $this->release !== '') {
            $wire['release'] = $this->release;
        }
        $serviceName = ServiceField::normalize($this->serviceName);
        if ($serviceName !== null) {
            $wire['serviceName'] = $serviceName;
        }
        $serviceVersion = ServiceField::normalize($this->serviceVersion);
        if ($serviceVersion !== null) {
            $wire['serviceVersion'] = $serviceVersion;
        }
        if ($this->commitSha !== null && $this->commitSha !== '') {
            $wire['commitSha'] = $this->commitSha;
        }
        if ($this->releaseRefKind !== null && $this->releaseRefKind !== '') {
            $wire['releaseRefKind'] = $this->releaseRefKind;
        }
        if ($this->userId !== null && $this->userId !== '') {
            $wire['userId'] = $this->userId;
        }
        if ($this->anonymousId !== null && $this->anonymousId !== '') {
            $wire['anonymousId'] = $this->anonymousId;
        }
        if ($this->sessionId !== null && $this->sessionId !== '') {
            $wire['sessionId'] = $this->sessionId;
        }
        if ($this->requestId !== null && $this->requestId !== '') {
            $wire['requestId'] = $this->requestId;
        }
        if ($this->url !== null && $this->url !== '') {
            $wire['url'] = $this->url;
        }
        if ($this->tags !== null && $this->tags !== []) {
            $wire['tags'] = Scrubber::scrub($this->tags);
        }
        if ($this->extraJson !== null && $this->extraJson !== '') {
            $wire['extraJson'] = Scrubber::scrubJson($this->extraJson);
        }
        if ($this->timestamp !== null && $this->timestamp !== '') {
            $wire['timestamp'] = $this->timestamp;
        }
        if ($this->traceId !== null && $this->traceId !== '') {
            $wire['traceId'] = $this->traceId;
        }
        if ($this->spanId !== null && $this->spanId !== '') {
            $wire['spanId'] = $this->spanId;
        }
        if ($this->breadcrumbs !== null && $this->breadcrumbs !== []) {
            $wire['breadcrumbs'] = Scrubber::scrub($this->breadcrumbs);
        }
        if ($this->userAgent !== null && $this->userAgent !== '') {
            $wire['userAgent'] = $this->userAgent;
        }

        return $wire;
    }
}
