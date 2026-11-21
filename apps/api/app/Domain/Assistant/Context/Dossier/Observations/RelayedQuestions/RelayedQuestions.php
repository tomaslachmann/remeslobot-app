<?php

namespace App\Domain\Assistant\Context\Dossier\Observations\RelayedQuestions;

use App\Domain\Assistant\Context\Dossier\DossierSettledCards;
use App\Domain\Assistant\Context\Dossier\Observations\FocusedCards;
use App\Domain\Assistant\Context\Dossier\Observations\ObservationSource;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Subjects\HistoryEnvelope;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\TurnOrigins;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\RelayedAnswerType;
use App\Domain\Rooms\RoomMessage;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Postřeh „otázka od zákazníka předaná řemeslníkovi a jeho odpověď“ (#1216, smyčka učení #1207 zdroj 2): karta,
 * kterou Bára založila v tahu se zákazníkem (režim `customer`) a jejíž odpověď se dá zákazníkovi předat
 * ({@see RelayedAnswerType}), a řemeslník na ni odpověděl. Řádek nese znění otázky pro člověka
 * ({@see RelayedAnswerType::plainQuestion()}), jeho odpověď a zprávu zákazníka, na kterou ten tah odpovídal (jeho
 * poslední vstup), v obalu se zdrojem ({@see HistoryEnvelope}); všechno zkrácené jako zprávy složky. Kód text
 * nečte, jen vybírá pole.
 *
 * @phpstan-import-type Observation from ObservationSource
 */
final readonly class RelayedQuestions implements ObservationSource
{
    public const string NAME = 'answered_customer_questions';

    public function __construct(private ProposalTypes $types, private TurnOrigins $origins) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function of(array $focus, CarbonImmutable $since, Timezone $timezone, int $limit): array
    {
        $relayed = array_values(array_filter($this->types->names(), fn (string $type) => $this->types->get($type) instanceof RelayedAnswerType));
        /** @var Collection<int, Proposal> $answered */
        $answered = FocusedCards::settled($focus, $since)?->where('outcome', SettlementOutcome::Answered)->whereIn('type', $relayed)->whereNotNull('turn_id')->get()->toBase() ?? collect();
        $inputs = $this->customerInputs(array_values(array_unique(array_map(fn (Proposal $card) => strtolower((string) $card->turn_id), $answered->all()))));
        $shown = $answered->filter(fn (Proposal $card) => array_key_exists(strtolower((string) $card->turn_id), $inputs))->take($limit)->reverse();

        return array_values($shown->map(function (Proposal $card) use ($inputs, $since, $timezone): array {
            $type = $this->types->get($card->type);
            $message = $inputs[strtolower((string) $card->turn_id)];

            /** @var Observation $row tvar řádku drží `at` a `address`; zbytek jsou jen vyplněná pole */
            $row = [
                'at' => IsoTimeRange::instantIn($card->settled_at ?? $since, $timezone),
                'address' => FocusedCards::address($card),
                ...array_filter([
                    ...DossierSettledCards::shortened('question', $type instanceof RelayedAnswerType ? $type->plainQuestion($card) : null),
                    ...DossierSettledCards::shortened('answer', $card->answerWords()),
                    'customer_message' => $message === null ? null : [...HistoryEnvelope::of($message, $timezone), ...DossierSettledCards::shortened('body', $message->body)],
                ], fn (mixed $value) => $value !== null),
            ];

            return $row;
        })->all());
    }

    /**
     * Tahy se zákazníkem mezi `$turnIds` ({@see TurnOrigins::customerAmong()}) a zpráva, na kterou odpovídaly; jiný
     * tah klíčem chybí, tah, jehož zprávu už nenajdeme, má `null`.
     *
     * @param  list<string>  $turnIds
     * @return array<string, RoomMessage|null> podle ID tahu malými písmeny
     */
    private function customerInputs(array $turnIds): array
    {
        $customer = $this->origins->customerAmong($turnIds);
        /** @var array<string, string|null> $lastInputs */
        $lastInputs = $customer === [] ? [] : TurnRecord::query()->whereIn('id', $customer)->pluck('last_input_id', 'id')->all();
        $wanted = array_values(array_filter($lastInputs));
        /** @var Collection<string, RoomMessage> $messages */
        $messages = $wanted === [] ? collect() : RoomMessage::query()->whereIn('id', $wanted)->get()->keyBy(fn (RoomMessage $message) => strtolower($message->id));

        $inputs = [];
        foreach ($lastInputs as $turnId => $inputId) {
            $inputs[strtolower((string) $turnId)] = $inputId === null ? null : $messages->get(strtolower($inputId));
        }

        return $inputs;
    }
}
