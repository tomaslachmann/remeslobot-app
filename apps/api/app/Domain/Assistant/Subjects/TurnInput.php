<?php

namespace App\Domain\Assistant\Subjects;

use App\Support\Time\IsoTimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Jeden vstup tahu (zpráva, později diktát nebo událost). Obsah od zákazníka je nedůvěryhodný:
 * model ho dostane jen v obalu `{source, received_at, body}` (návrh §1.2, vrstva 6).
 *
 * @phpstan-type AnswerContext array{question?: string, asked_at?: string|null, customer?: string, approved_message?: string, approved_message_truncated?: true}
 * @phpstan-type InputEnvelope array{source: string, received_at: string, body: string, in_reply_to?: AnswerContext, from?: string}
 */
final readonly class TurnInput
{
    /** Vstup jsou slova řemeslníka k věci, kterou mu Bára předala, ne zpráva zákazníka (#731). */
    public const string FROM_TRADESMAN = 'tradesman_answer';

    /** Výsledek schválení zapsaný podle příkazu. Důvod nejsou slova řemeslníka. */
    public const string FROM_FAILED_DECISION = 'failed_decision';

    public function __construct(
        public string $id,
        /** Odkud vstup přišel (jméno kanálu). */
        public string $source,
        public string $body,
        public CarbonImmutable $receivedAt,
        /**
         * Na co vstup odpovídá: znění otázky a čas (#703), případně fakta o neprovedení (#823).
         *
         * @var AnswerContext|null
         */
        public ?array $inReplyTo = null,
        /** Od koho vstup je, když to není zákazník ({@see self::FROM_TRADESMAN}); `source` je pak kanál, kterým Bára odpoví. */
        public ?string $from = null,
    ) {}

    /**
     * Obal pro model; `received_at` s posunem pásma firmy (#663), pásmo dává {@see TurnInputs::envelopes()}.
     *
     * @return InputEnvelope
     */
    public function envelope(Timezone $timezone): array
    {
        return [
            'source' => $this->source,
            'received_at' => IsoTimeRange::instantIn($this->receivedAt, $timezone),
            'body' => $this->body,
            ...($this->inReplyTo === null ? [] : ['in_reply_to' => $this->inReplyTo]),
            ...($this->from === null ? [] : ['from' => $this->from]),
        ];
    }
}
