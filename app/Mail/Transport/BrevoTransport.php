<?php

namespace App\Mail\Transport;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\MessageConverter;

/**
 * Sends mail through Brevo's transactional HTTPS API (POST /v3/smtp/email).
 *
 * Render's free plan blocks outbound SMTP (25/465/587), so mail goes over HTTPS instead.
 * The API key is sent only in the api-key header. It, the message body and any links in
 * it (verification and reset tokens) are never logged or put into exception messages:
 * failures report the HTTP status and Brevo's error code only.
 */
class BrevoTransport extends AbstractTransport
{
    public function __construct(
        private readonly HttpFactory $http,
        #[\SensitiveParameter] private readonly string $apiKey,
        private readonly string $endpoint = 'https://api.brevo.com/v3/smtp/email',
        private readonly int $timeout = 10,
    ) {
        parent::__construct();
    }

    protected function doSend(SentMessage $message): void
    {
        if ($this->apiKey === '') {
            throw new TransportException('Brevo API key is not configured (BREVO_API_KEY).');
        }

        $email = MessageConverter::toEmail($message->getOriginalMessage());
        $envelope = $message->getEnvelope();

        try {
            $response = $this->http
                ->withHeaders(['api-key' => $this->apiKey])
                ->acceptJson()
                ->asJson()
                ->timeout($this->timeout)
                // Retry only network failures and 429/5xx; a 4xx means the request itself is wrong.
                ->retry(2, 500, fn ($e) => $e instanceof ConnectionException
                    || in_array($e->response?->status(), [429, 500, 502, 503, 504], true), throw: false)
                ->post($this->endpoint, $this->payload($email, $envelope->getSender(), $envelope->getRecipients()));
        } catch (ConnectionException) {
            throw new TransportException('Brevo API could not be reached.');
        }

        if (! $response->successful()) {
            $code = is_array($response->json()) ? (string) ($response->json('code') ?? '') : '';
            throw new TransportException(sprintf('Brevo API rejected the message (HTTP %d%s).', $response->status(), $code !== '' ? ", {$code}" : ''));
        }

        if ($id = $response->json('messageId')) {
            $message->setMessageId((string) $id);
        }
    }

    /**
     * @param  Address[]  $recipients
     * @return array<string, mixed>
     */
    public function payload(Email $email, Address $sender, array $recipients): array
    {
        $cc = array_map(fn (Address $a) => $a->getAddress(), $email->getCc());
        $bcc = array_map(fn (Address $a) => $a->getAddress(), $email->getBcc());
        $to = array_values(array_filter(
            $recipients,
            fn (Address $a) => ! in_array($a->getAddress(), [...$cc, ...$bcc], true),
        ));

        $payload = [
            'sender' => $this->address($email->getFrom()[0] ?? $sender),
            'to' => array_map($this->address(...), $to),
            'subject' => (string) $email->getSubject(),
        ];
        if ($email->getCc()) {
            $payload['cc'] = array_map($this->address(...), $email->getCc());
        }
        if ($email->getBcc()) {
            $payload['bcc'] = array_map($this->address(...), $email->getBcc());
        }
        if ($replyTo = $email->getReplyTo()[0] ?? null) {
            $payload['replyTo'] = $this->address($replyTo);
        }

        $html = $email->getHtmlBody();
        $text = $email->getTextBody();
        if ($html !== null && $html !== '') {
            $payload['htmlContent'] = is_resource($html) ? stream_get_contents($html) : (string) $html;
        } else {
            $payload['textContent'] = is_resource($text) ? stream_get_contents($text) : (string) $text;
        }

        return $payload;
    }

    /** @return array{email: string, name?: string} */
    private function address(Address $a): array
    {
        return array_filter(['email' => $a->getAddress(), 'name' => $a->getName()], fn ($v) => $v !== '');
    }

    public function __toString(): string
    {
        return 'brevo+api://'.(parse_url($this->endpoint, PHP_URL_HOST) ?: 'api.brevo.com');
    }
}
