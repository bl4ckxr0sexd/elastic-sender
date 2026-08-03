<?php

declare(strict_types=1);

namespace ElasticSender;

/**
 * Builds RFC 2369 / RFC 8058 compliant List-Unsubscribe headers and the
 * per-recipient unsubscribe URL / token used inside them.
 *
 * The token is an HMAC of the recipient address keyed with UNSUBSCRIBE_SECRET,
 * so the public unsubscribe endpoint can verify a request came from us without
 * storing per-recipient tokens.
 */
final class Unsubscribe
{
    private string $urlTemplate;
    private string $mailto;
    private string $secret;

    public function __construct(string $urlTemplate, string $mailto, string $secret)
    {
        $this->urlTemplate = $urlTemplate;
        $this->mailto      = $mailto;
        $this->secret      = $secret;
    }

    public static function fromConfig(Config $config): self
    {
        return new self(
            $config->get('UNSUBSCRIBE_URL', ''),
            $config->get('UNSUBSCRIBE_MAILTO', ''),
            $config->get('UNSUBSCRIBE_SECRET', '')
        );
    }

    /** Deterministic, URL-safe token for a recipient address. */
    public function tokenFor(string $email): string
    {
        $email = strtolower(trim($email));
        return hash_hmac('sha256', $email, $this->secret);
    }

    public function verify(string $email, string $token): bool
    {
        return hash_equals($this->tokenFor($email), $token);
    }

    /** The fully-substituted one-click unsubscribe URL for a recipient. */
    public function urlFor(string $email): string
    {
        return strtr($this->urlTemplate, [
            '{EMAIL}' => rawurlencode($email),
            '{TOKEN}' => $this->tokenFor($email),
        ]);
    }

    /**
     * Header set to attach to an outgoing message for a recipient.
     *
     * Returns:
     *   List-Unsubscribe:      <https://...>, <mailto:...>
     *   List-Unsubscribe-Post: List-Unsubscribe=One-Click   (RFC 8058)
     *
     * @return array<string,string>
     */
    public function headersFor(string $email): array
    {
        $parts = [];

        if ($this->urlTemplate !== '') {
            $parts[] = '<' . $this->urlFor($email) . '>';
        }
        if ($this->mailto !== '') {
            $parts[] = '<mailto:' . $this->mailto . '?subject=unsubscribe>';
        }

        if ($parts === []) {
            return [];
        }

        $headers = ['List-Unsubscribe' => implode(', ', $parts)];

        // One-click POST unsubscribe is only meaningful with an HTTPS URL.
        if ($this->urlTemplate !== '') {
            $headers['List-Unsubscribe-Post'] = 'List-Unsubscribe=One-Click';
        }

        return $headers;
    }

    /**
     * Convenience merge fields exposed to templates so authors can drop a
     * visible unsubscribe link in the body: {unsubscribe_url}, {unsubscribe_email}.
     *
     * @return array<string,string>
     */
    public function mergeFieldsFor(string $email): array
    {
        return [
            'unsubscribe_url'   => $this->urlTemplate !== '' ? $this->urlFor($email) : '',
            'unsubscribe_email' => $this->mailto,
        ];
    }
}
