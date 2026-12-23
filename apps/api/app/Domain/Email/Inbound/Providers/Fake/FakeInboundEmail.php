<?php

namespace App\Domain\Email\Inbound\Providers\Fake;

use App\Domain\Email\Inbound\AutomaticEmail;
use App\Domain\Email\Inbound\InboundEmail;
use App\Domain\Email\Inbound\Providers\InboundEmailProvider;
use Symfony\Component\HttpFoundation\HeaderBag;

/**
 * Falešný poskytovatel: příjem e-mailu jde lokálně a v testech vyzkoušet bez SES. Tělo je JSON `message_id`, `from`,
 * `to` (seznam adres), `subject`, `text`, nepovinně `sender_authenticated` (jen `true` je ověřený odesílatel), `headers`
 * (jméno → hodnota hlavičky e-mailu, i `Message-ID` a `References` vlákna) a `attachments` (seznam obsahů příloh
 * v base64); podpis je HMAC-SHA256 syrového těla tajemstvím `email.inbound.fake_secret`
 * (hex) v hlavičce {@see self::SIGNATURE_HEADER}. Mimo `local` a `testing` nepřijme nic, ani se správným podpisem.
 */
final class FakeInboundEmail implements InboundEmailProvider
{
    public const string SIGNATURE_HEADER = 'X-Fake-Email-Signature';

    public function name(): string
    {
        return 'fake';
    }

    public function receives(): bool
    {
        return self::secret() !== null;
    }

    public function verified(string $body, HeaderBag $headers): bool
    {
        $secret = self::secret();

        return $secret !== null && hash_equals(hash_hmac('sha256', $body, $secret), (string) $headers->get(self::SIGNATURE_HEADER));
    }

    /** Tajemství podpisu; `null` mimo `local` a `testing` a bez nastavené hodnoty. */
    private static function secret(): ?string
    {
        $secret = config('email.inbound.fake_secret');

        return app()->environment(['local', 'testing']) && is_string($secret) && $secret !== '' ? $secret : null;
    }

    public function email(string $body): ?InboundEmail
    {
        $payload = json_decode($body, true);
        if (! is_array($payload)) {
            return null;
        }
        $fields = [];
        foreach (['message_id', 'from', 'subject', 'text'] as $field) {
            $value = $payload[$field] ?? null;
            if (! is_string($value) || (in_array($field, ['message_id', 'from'], true) && trim($value) === '')) {
                return null;
            }
            $fields[$field] = $value;
        }
        $recipients = is_array($payload['to'] ?? null) ? array_values(array_filter($payload['to'], is_string(...))) : [];

        $headers = new HeaderBag(is_array($payload['headers'] ?? null) ? array_filter($payload['headers'], is_string(...)) : []);

        return $recipients === [] ? null : new InboundEmail(
            $this->name(), $fields['message_id'], $fields['from'], $recipients, $fields['subject'], $fields['text'],
            senderAuthenticated: ($payload['sender_authenticated'] ?? null) === true,
            automatic: AutomaticEmail::is($headers),
            internetMessageId: (string) $headers->get('Message-ID'),
            references: (string) $headers->get('References'),
            attachments: self::attachments($payload['attachments'] ?? null),
        );
    }

    /** @return list<string> obsahy příloh; položka, která není platný base64, se vynechá */
    private static function attachments(mixed $encoded): array
    {
        $contents = [];
        foreach (is_array($encoded) ? $encoded : [] as $item) {
            $content = is_string($item) ? base64_decode($item, true) : false;
            if (is_string($content) && $content !== '') {
                $contents[] = $content;
            }
        }

        return $contents;
    }
}
