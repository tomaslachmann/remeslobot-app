<?php

namespace App\Domain\Assistant\Context\Dossier\Observations\AnsweredCustomerQuestions;

use App\Domain\Assistant\Context\Dossier\Cards\SettledCards;
use App\Domain\Assistant\Context\Dossier\Observations\ObservationSource;
use App\Domain\Assistant\FollowUp\CustomerFollowUp;
use App\Domain\Assistant\Subjects\HistoryEnvelope;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\RelayedAnswerType;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Postřeh „otázka od zákazníka předaná řemeslníkovi a jeho odpověď“ (#1216, smyčka učení #1207 zdroj 2): karta, jejíž
 * odpověď Bára zákazníkovi předává, podle stejného pravidla jako navazující tah ({@see CustomerFollowUp::relaysAnswer()}:
 * otázka z tahu se zákazníkem, odpověď, která se předává), a řemeslník na ni odpověděl. Poznámka od zákazníka ani
 * žádost o termín sem nepatří. Řádek nese znění otázky pro člověka ({@see RelayedAnswerType::plainQuestion()}), jeho
 * odpověď a zprávu zákazníka, kvůli které otázka vznikla ({@see CustomerFollowUp::customerMessage()}), v obalu se
 * zdrojem ({@see HistoryEnvelope}); všechno zkrácené jako zprávy složky. Kód text nečte, jen vybírá pole.
 *
 * TODO(#1047): otázka z hovoru (režim `phone`) tu není, pravidlo navazujícího tahu bere jen tah se zákazníkem.
 *
 * @phpstan-import-type Observation from ObservationSource
 */
final readonly class AnsweredCustomerQuestions implements ObservationSource
{
    public const string NAME = 'answered_customer_questions';

    public function __construct(private SettledCards $cards, private CustomerFollowUp $followUp, private ProposalTypes $types) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function of(array $focus, CarbonImmutable $since, Timezone $timezone, int $limit): array
    {
        $answered = SettledCards::ofFocus($focus, $since)?->where('outcome', SettlementOutcome::Answered)->whereNotNull('turn_id');
        if ($answered === null) {
            return [];
        }
        $shown = $this->cards->decided($answered, $limit, fn (Collection $batch) => $batch->filter(fn (Proposal $card) => $this->followUp->relaysAnswer($card)));

        return array_values($shown->reverse()->map(fn (Proposal $card): array => $this->row($card, $since, $timezone))->all());
    }

    /** @return Observation */
    private function row(Proposal $card, CarbonImmutable $since, Timezone $timezone): array
    {
        $type = $this->types->get($card->type);
        $message = $this->followUp->customerMessage($card);

        /** @var Observation $row `at` a `ref` vždy, zbytek jen vyplněná pole */
        $row = [
            'at' => IsoTimeRange::instantIn($card->settled_at ?? $since, $timezone),
            'ref' => SettledCards::ref($card),
            ...array_filter([
                ...SettledCards::shortened('question', $type instanceof RelayedAnswerType ? $type->plainQuestion($card) : null),
                ...SettledCards::shortened('answer', $card->answerWords()),
                'customer_message' => $message === null ? null : [...HistoryEnvelope::of($message, $timezone), ...SettledCards::shortened('body', $message->body)],
            ], fn (mixed $value) => $value !== null),
        ];

        return $row;
    }
}
