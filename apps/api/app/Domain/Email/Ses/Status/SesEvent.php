<?php

namespace App\Domain\Email\Ses\Status;

use App\Domain\Rooms\Channels\OutgoingMessage;
use App\Domain\Rooms\Outbound\Dispatch\Addressee;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Receipts\DeliveryReceipt;
use Illuminate\Support\Str;
use LogicException;

/**
 * Událost odeslaného e-mailu z Amazon SES (publikování událostí konfigurační sady do SNS, zpráva `Message`
 * v obálce SNS; dokumentace https://docs.aws.amazon.com/ses/latest/dg/event-publishing-retrieving-sns-contents.html):
 * `eventType`, `mail.messageId`, `mail.tags` (jméno → seznam hodnot), u vrácení `bounce.bounceType`
 * a u stížnosti `complaint.complainedRecipients[].emailAddress`.
 *
 * Firmu a pokus zprávy nese štítek zprávy ({@see self::tags()}), který ovladač SES (#2005) dá každé zprávě:
 * hodnota štítku SES nepřipustí dvojtečku, proto reference pokusu ({@see Addressee::reference()}) jde ve dvou
 * štítcích. Štítky zapisuje jen náš kód do našeho účtu SES; že událost je z něj, ověří téma SNS.
 *
 * Doručeno je doručeno; trvalé a neurčené vrácení je nedoručeno s kódem důvodu; dočasné vrácení a zdržení
 * stav nemění (SES zkouší dál). Odmítnutí od SES (virus) je nedoručeno. Ostatní události se nezapisují.
 */
final readonly class SesEvent
{
    public const string PROVIDER = 'ses';

    /** Štítky zprávy u SES: firma, zpráva a pokus odchozí zprávy. */
    public const string TAG_COMPANY = 'company_id';

    public const string TAG_MESSAGE = 'message_id';

    public const string TAG_ATTEMPT = 'attempt';

    public const string COMPLAINT = 'Complaint';

    /** Událost SES → stav odchozí zprávy a kód důvodu nedoručení; vrácení podle `bounceType`. */
    private const array STATUSES = [
        'Delivery' => [OutboundStatus::Delivered, null],
        'Reject' => [OutboundStatus::Failed, 'provider_rejected'],
        'Bounce:Permanent' => [OutboundStatus::Failed, 'email_bounced'],
        'Bounce:Undetermined' => [OutboundStatus::Failed, 'email_bounce_undetermined'],
    ];

    /**
     * @param  list<string>  $complainedAddresses
     */
    private function __construct(
        public string $type,
        public string $sesMessageId,
        public ?string $companyId,
        public ?string $reference,
        public ?string $bounceType,
        public array $complainedAddresses,
    ) {}

    /**
     * Štítky, které ovladač SES dá zprávě (`EmailTags`), ať k ní jde spárovat událost: firma a reference pokusu
     * odchozí zprávy ({@see OutgoingMessage::$reference}).
     *
     * @return array<string, string>
     *
     * @throws LogicException reference pokusu nemá tvar z {@see Addressee::reference()}
     */
    public static function tags(string $companyId, string $reference): array
    {
        $attempt = Addressee::attemptOf($reference) ?? throw new LogicException('Reference pokusu nemá tvar {message_id}:{attempt}.');

        return [self::TAG_COMPANY => $companyId, self::TAG_MESSAGE => $attempt[0], self::TAG_ATTEMPT => (string) $attempt[1]];
    }

    /**
     * Událost z obsahu zprávy SNS; `null`, když to není událost SES (chybí typ nebo ID zprávy).
     *
     * @param  array<mixed>  $payload
     */
    public static function fromPayload(array $payload): ?self
    {
        $mail = is_array($payload['mail'] ?? null) ? $payload['mail'] : [];
        $type = $payload['eventType'] ?? null;
        $messageId = $mail['messageId'] ?? null;
        if (! is_string($type) || $type === '' || ! is_string($messageId) || $messageId === '') {
            return null;
        }
        $tags = is_array($mail['tags'] ?? null) ? $mail['tags'] : [];
        $company = self::tag($tags, self::TAG_COMPANY);
        $message = self::tag($tags, self::TAG_MESSAGE);
        $attempt = self::tag($tags, self::TAG_ATTEMPT);
        $bounce = is_array($payload['bounce'] ?? null) ? $payload['bounce'] : [];
        $complaint = is_array($payload['complaint'] ?? null) ? $payload['complaint'] : [];
        $recipients = is_array($complaint['complainedRecipients'] ?? null) ? $complaint['complainedRecipients'] : [];

        return new self(
            $type,
            $messageId,
            $company !== null && Str::isUuid($company) ? strtolower($company) : null,
            $message !== null && $attempt !== null && ctype_digit($attempt) ? "{$message}:{$attempt}" : null,
            is_string($bounce['bounceType'] ?? null) ? $bounce['bounceType'] : null,
            array_values(array_filter(array_map(fn (mixed $recipient) => is_array($recipient) ? ($recipient['emailAddress'] ?? null) : null, $recipients), is_string(...))),
        );
    }

    /** Stížnost příjemce (spam), ne změna stavu zprávy. */
    public function isComplaint(): bool
    {
        return $this->type === self::COMPLAINT;
    }

    /** Doručenka k pokusu kanálu `$channel`; `null` bez reference pokusu nebo u události, která stav nemění. */
    public function receipt(string $channel): ?DeliveryReceipt
    {
        $key = $this->bounceType === null ? $this->type : "{$this->type}:{$this->bounceType}";
        $status = self::STATUSES[$key] ?? null;
        if ($this->reference === null || $status === null) {
            return null;
        }

        return new DeliveryReceipt($channel, $this->reference, $status[0], self::PROVIDER, $this->sesMessageId, $status[1]);
    }

    /**
     * První hodnota štítku `$name`; `null`, když chybí nebo není neprázdný text.
     *
     * @param  array<mixed>  $tags
     */
    private static function tag(array $tags, string $name): ?string
    {
        $values = $tags[$name] ?? null;
        $value = is_array($values) ? ($values[0] ?? null) : null;

        return is_string($value) && $value !== '' ? $value : null;
    }
}
