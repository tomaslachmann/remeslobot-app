<?php

namespace App\Domain\Assistant\Subjects;

use App\Domain\Quarantine\Extraction;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Jeden vstup tahu (zpráva, později diktát nebo událost). Obsah od zákazníka je nedůvěryhodný:
 * model ho dostane jen v obalu `{source, received_at, body}` (návrh §1.2, vrstva 6). Zpráva, která
 * šla karanténou (#105), nese v obalu i to, co z ní karanténa vzala, s příznakem `status`
 * a `injection_suspected` ({@see Extraction::toArray()}); text dostane tah vždy (zakladatel 15. 11. 2026).
 * Vstup, na který smí odkazovat tvrzení (zpráva řemeslníka v rozhovoru, `tradesman_said`, #181), nese v obalu `id`.
 * Vstup, který není zpráva (podnět myslícího tahu, #1146), dostane od svého zdroje vlastní obal ({@see self::$ownEnvelope}).
 *
 * @phpstan-import-type Stored from Extraction
 *
 * @phpstan-type AnswerContext array{question?: string, asked_at?: string|null, customer?: string, approved_message?: string, approved_message_truncated?: true}
 * @phpstan-type MessageEnvelope array{id?: string, source: string, received_at: string, body: string, quarantine?: Stored, in_reply_to?: AnswerContext, from?: string}
 * @phpstan-type InputEnvelope MessageEnvelope|array<string, string>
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
        /** Co ze zprávy vzala karanténa; `null` u vstupu, který karanténou nešel. */
        public ?Extraction $quarantine = null,
        /** Smí na vstup odkazovat tvrzení? Pak obal nese `id` (#181). */
        public bool $citable = false,
        /**
         * Hotový obal vstupu, který není zpráva, s časy v pásmu firmy; `null` = obal zprávy.
         *
         * @var array<string, string>|null
         */
        public ?array $ownEnvelope = null,
    ) {}

    /**
     * Obal pro model; `received_at` s posunem pásma firmy (#663), pásmo dává {@see TurnInputs::envelopes()}.
     *
     * @return InputEnvelope
     */
    public function envelope(Timezone $timezone): array
    {
        return $this->ownEnvelope ?? [
            ...($this->citable ? ['id' => $this->id] : []),
            'source' => $this->source,
            'received_at' => IsoTimeRange::instantIn($this->receivedAt, $timezone),
            'body' => $this->body,
            ...($this->quarantine === null ? [] : ['quarantine' => $this->quarantine->toArray()]),
            ...($this->inReplyTo === null ? [] : ['in_reply_to' => $this->inReplyTo]),
            ...($this->from === null ? [] : ['from' => $this->from]),
        ];
    }
}
