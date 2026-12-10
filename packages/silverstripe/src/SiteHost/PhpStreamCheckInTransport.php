<?php

declare(strict_types=1);

namespace Talaria\SilverStripe\SiteHost;

final class PhpStreamCheckInTransport implements CheckInTransport
{
    public function post(string $url, string $apiKey, string $json): array
    {
        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/json\r\nAuthorization: Bearer {$apiKey}\r\n",
                'content' => $json,
                'timeout' => 20,
                'ignore_errors' => true,
            ],
        ]);
        $http_response_header = [];
        $body = @file_get_contents($url, false, $context);
        $headerLines = $http_response_header;
        if (function_exists('http_get_last_response_headers')) {
            $last = http_get_last_response_headers();
            if (is_array($last) && $last !== []) {
                $headerLines = $last;
            }
        }
        $status = $headerLines[0] ?? '';
        $code = 0;
        if (preg_match('/\s(\d{3})\b/', $status, $match) === 1) {
            $code = (int) $match[1];
        }

        return [
            'code' => $code,
            'body' => is_string($body) ? $body : '',
            'headers' => self::parseResponseHeaders($headerLines),
        ];
    }

    /**
     * @param list<string> $headerLines
     * @return array<string, string>
     */
    private static function parseResponseHeaders(array $headerLines): array
    {
        $headers = [];
        foreach ($headerLines as $index => $line) {
            if ($index === 0) {
                continue;
            }
            $colon = strpos($line, ':');
            if ($colon === false) {
                continue;
            }
            $name = strtolower(trim(substr($line, 0, $colon)));
            $value = trim(substr($line, $colon + 1));
            if ($name !== '') {
                $headers[$name] = $value;
            }
        }

        return $headers;
    }
}