<?php

namespace App\Domain\Assistant\Context\Dossier\Observations\AnsweredCustomerQuestions;

use App\Domain\Assistant\Context\Dossier\Cards\SettledCards;
use App\Domain\Assistant\Context\Dossier\Dossier;
use App\Domain\Assistant\Context\Dossier\Observations\ObservationSource;
use App\Domain\Assistant\FollowUp\AnswerRelay;
use App\Domain\Assistant\FollowUp\CustomerFollowUp;
use App\Domain\Assistant\Subjects\HistoryEnvelope;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\RelayedAnswers;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\RelayedAnswerType;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Postřeh „otázka od zákazníka předaná řemeslníkovi a jeho odpověď“ (#1216, smyčka učení #1207 zdroj 2): karta, jejíž
 * odpověď Bára zákazníkovi předává, podle stejného pravidla jako navazující tah ({@see RelayedAnswers::toCustomer()}:
 * otázka z tahu se zákazníkem, odpověď, která se předává), a řemeslník na ni odpověděl. Poznámka od zákazníka a prosté
 * potvrzení či odmítnutí žádosti o termín sem nepatří; žádost o termín, na kterou řemeslník navrhl jiný čas nebo
 * odpověděl vlastními slovy, se předává, a tak tu je (s tlačítkem „navrhnout“ nese `answer` jen hodnotu volby). Řádek nese znění otázky pro člověka ({@see RelayedAnswerType::plainQuestion()}), jeho
 * odpověď a zprávu zákazníka, kvůli které otázka vznikla ({@see CustomerFollowUp::customerMessage()}), v obalu se
 * zdrojem ({@see HistoryEnvelope}); všechno zkrácené jako zprávy složky. Kód text nečte, jen vybírá pole. K tomu fakt,
 * jak je na tom předání té odpovědi zákazníkovi ({@see self::RELAY}): čeká na souhlas řemeslníka, odešla, odešlo něco bez vazby na ni, nebo nic.
 *
 * Dotazy: výběr volá {@see RelayedAnswers::toCustomer()} na každou zodpovězenou kartu z tahu (jeden dotaz na původ
 * tahu na kartu), dokud nenajde `$limit` předaných; ve složce firmy je to dotaz na každou zodpovězenou otázku firmy za
 * {@see Dossier::DAYS} dní. Každý řádek pak přidá pár dotazů na zprávu zákazníka a na
 * předání té odpovědi (jen její karty a zprávy, {@see AnswerRelay::state()}).
 * TODO(#265): původ tahů číst dávkově pro celou dávku karet, ne kartu po kartě (porada čte zodpovězené otázky celé firmy).
 *
 * TODO(#1047): otázka z hovoru (režim `phone`) tu není, pravidlo navazujícího tahu bere jen tah se zákazníkem.
 *
 * @phpstan-import-type Observation from ObservationSource
 */
final readonly class AnsweredCustomerQuestions implements ObservationSource
{
    public const string NAME = 'answered_customer_questions';

    /**
     * Pole `relay` řádku: jak je na tom předání té odpovědi zákazníkovi ({@see AnswerRelay::state()}), slovy pro model.
     * Fakt, ne pokyn (#1819, zakladatel 24. 12. 2026: „Ano, ať to vidí (Doporučeno)“): v živém přehrání PR #2361 se Hlídač
     * na slevu, kterou řemeslník už dal a jejíž nabídka čekala na jeho souhlas, zeptal znovu, protože to ve složce neviděl.
     * TODO(#746): texty pro model bez evalu.
     */
    public const array RELAY = [
        AnswerRelay::WAITS => 'Zpráva s touhle odpovědí čeká na souhlas řemeslníka, zákazník ji ještě nedostal.',
        AnswerRelay::SENT => 'Zpráva s touhle odpovědí zákazníkovi už odešla nebo odchází.',
        AnswerRelay::UNLINKED => 'Po téhle odpovědi zákazníkovi nějaká zpráva odešla; jestli v ní ta odpověď byla, z tohohle nevíš.',
        AnswerRelay::NOTHING => 'Po téhle odpovědi zákazník žádnou zprávu nedostal a žádná s ní nečeká na souhlas řemeslníka.',
    ];

    public function __construct(private SettledCards $cards, private CustomerFollowUp $followUp, private ProposalTypes $types, private RelayedAnswers $relayed, private AnswerRelay $relay) {}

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
        $shown = $this->cards->decided($answered, $limit, fn (Collection $batch) => $batch->filter(fn (Proposal $card) => $this->relayed->toCustomer($card)));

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
                ...Dossier::shortened('question', $type instanceof RelayedAnswerType ? $type->plainQuestion($card) : null),
                ...Dossier::shortened('answer', $card->answerWords()),
                'customer_message' => $message === null ? null : [...HistoryEnvelope::of($message, $timezone), ...Dossier::shortened('body', $message->body)],
                'relay' => self::RELAY[$this->relay->state($card)],
            ], fn (mixed $value) => $value !== null),
        ];

        return $row;
    }
}
