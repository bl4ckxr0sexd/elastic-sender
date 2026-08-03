<?php

declare(strict_types=1);

namespace ElasticSender;

use RuntimeException;

/**
 * Thin cURL client for the Elastic Email REST API v4 "POST /emails" endpoint.
 *
 * https://api.elasticemail.com/v4/emails  — authenticated with the
 * X-ElasticEmail-ApiKey header. We send one fully-rendered message per
 * recipient so each can carry its own personalized body and unsubscribe headers.
 */
final class ElasticEmailClient
{
    private string $apiBase;
    private string $apiKey;
    private int $timeout;

    public function __construct(string $apiBase, string $apiKey, int $timeout = 30)
    {
        $this->apiBase = rtrim($apiBase, '/');
        $this->apiKey  = $apiKey;
        $this->timeout = $timeout;
    }

    public static function fromConfig(Config $config): self
    {
        return new self(
            $config->get('ELASTIC_EMAIL_API_BASE', 'https://api.elasticemail.com/v4'),
            $config->require('ELASTIC_EMAIL_API_KEY')
        );
    }

    /**
     * Send a single transactional email.
     *
     * @param array<string,string> $headers Extra MIME headers (e.g. List-Unsubscribe).
     * @return string Provider message/transaction id (best effort; '' if absent).
     *
     * @throws RuntimeException on transport failure or a non-2xx API response.
     */
    public function send(
        string $toEmail,
        ?string $toName,
        string $subject,
        string $htmlBody,
        ?string $textBody,
        string $fromEmail,
        ?string $fromName,
        ?string $replyTo,
        array $headers = []
    ): string {
        $body = [
            'Content' => [
                'Body' => [
                    [
                        'ContentType' => 'HTML',
                        'Charset'     => 'utf-8',
                        'Content'     => $htmlBody,
                    ],
                ],
                'Subject' => $subject,
                'From'    => $this->formatAddress($fromEmail, $fromName),
            ],
            'Recipients' => [
                ['Email' => $toEmail, 'Fields' => $toName !== null ? ['name' => $toName] : []],
            ],
        ];

        if ($textBody !== null && $textBody !== '') {
            $body['Content']['Body'][] = [
                'ContentType' => 'PlainText',
                'Charset'     => 'utf-8',
                'Content'     => $textBody,
            ];
        }

        if ($replyTo !== null && $replyTo !== '') {
            $body['Content']['ReplyTo'] = $replyTo;
        }

        if ($headers !== []) {
            // Elastic Email v4 attaches arbitrary MIME headers via Content.Headers.
            $body['Content']['Headers'] = $headers;
        }

        $response = $this->request('POST', '/emails', $body);

        // A successful send returns {"MessageID":"..."} or {"TransactionID":"..."}.
        return (string) ($response['MessageID'] ?? $response['TransactionID'] ?? '');
    }

    private function formatAddress(string $email, ?string $name): string
    {
        if ($name === null || $name === '') {
            return $email;
        }
        // "Display Name <email@host>" — quote the name to stay RFC-safe.
        return sprintf('"%s" <%s>', str_replace('"', '', $name), $email);
    }

    /**
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    private function request(string $method, string $path, array $payload): array
    {
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new RuntimeException('Failed to JSON-encode Elastic Email payload: ' . json_last_error_msg());
        }

        $ch = curl_init($this->apiBase . $path);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_POSTFIELDS     => $json,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'Accept: application/json',
                'X-ElasticEmail-ApiKey: ' . $this->apiKey,
            ],
        ]);

        $raw    = curl_exec($ch);
        $errno  = curl_errno($ch);
        $error  = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($errno !== 0) {
            // Transport-level failure — caller should treat as retryable.
            throw new RuntimeException("Elastic Email transport error ({$errno}): {$error}");
        }

        $decoded = [];
        if (is_string($raw) && $raw !== '') {
            $parsed = json_decode($raw, true);
            if (is_array($parsed)) {
                $decoded = $parsed;
            }
        }

        if ($status < 200 || $status >= 300) {
            $message = $this->extractError($decoded, $raw);
            throw new RuntimeException("Elastic Email API error (HTTP {$status}): {$message}");
        }

        return $decoded;
    }

    /**
     * @param array<string,mixed> $decoded
     */
    private function extractError(array $decoded, ?string $raw): string
    {
        foreach (['Error', 'error', 'message', 'Message'] as $key) {
            if (isset($decoded[$key]) && is_string($decoded[$key])) {
                return $decoded[$key];
            }
        }
        $raw = is_string($raw) ? $raw : '';
        return $raw !== '' ? substr($raw, 0, 500) : 'unknown error';
    }
}
