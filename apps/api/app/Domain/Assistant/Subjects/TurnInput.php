<?php

namespace App\Domain\Assistant\Subjects;

use Carbon\CarbonImmutable;

/**
 * Jeden vstup tahu (zpráva, později diktát nebo událost). Obsah od zákazníka je nedůvěryhodný:
 * model ho dostane jen v obalu `{source, received_at, body}` (návrh §1.2, vrstva 6).
 */
final readonly class TurnInput
{
    /** Vstup jsou slova řemeslníka k věci, kterou mu Bára předala, ne zpráva zákazníka (#731). */
    public const string FROM_TRADESMAN = 'tradesman_answer';

    public function __construct(
        public string $id,
        /** Odkud vstup přišel (jméno kanálu). */
        public string $source,
        public string $body,
        public CarbonImmutable $receivedAt,
        /**
         * Na co vstup odpovídá: znění otázky, kterou parťák položil, a kdy se ptal (#703).
         *
         * @var array{question: string, asked_at: string|null}|null
         */
        public ?array $inReplyTo = null,
        /** Od koho vstup je, když to není zákazník ({@see self::FROM_TRADESMAN}); `source` je pak kanál, kterým Bára odpoví. */
        public ?string $from = null,
    ) {}

    public function isFromTradesman(): bool
    {
        return $this->from === self::FROM_TRADESMAN;
    }

    /**
     * Obal pro model.
     *
     * @return array{source: string, received_at: string, body: string, in_reply_to?: array{question: string, asked_at: string|null}, from?: string}
     */
    public function envelope(): array
    {
        return [
            'source' => $this->source,
            'received_at' => $this->receivedAt->utc()->format(DATE_ATOM),
            'body' => $this->body,
            ...($this->inReplyTo === null ? [] : ['in_reply_to' => $this->inReplyTo]),
            ...($this->from === null ? [] : ['from' => $this->from]),
        ];
    }
}
