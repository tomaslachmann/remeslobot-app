<?php

namespace App\Domain\Assistant\Subjects;

use Carbon\CarbonImmutable;

/**
 * Jeden vstup tahu (zpráva, později diktát nebo událost). Obsah od zákazníka je nedůvěryhodný:
 * model ho dostane jen v obalu `{source, received_at, body}` (návrh §1.2, vrstva 6).
 */
final readonly class TurnInput
{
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
    ) {}

    /**
     * Obal pro model.
     *
     * @return array{source: string, received_at: string, body: string, in_reply_to?: array{question: string, asked_at: string|null}}
     */
    public function envelope(): array
    {
        return [
            'source' => $this->source,
            'received_at' => $this->receivedAt->utc()->format(DATE_ATOM),
            'body' => $this->body,
            ...($this->inReplyTo === null ? [] : ['in_reply_to' => $this->inReplyTo]),
        ];
    }
}
