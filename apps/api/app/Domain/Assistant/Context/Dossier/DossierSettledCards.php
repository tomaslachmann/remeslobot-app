<?php

namespace App\Domain\Assistant\Context\Dossier;

use App\Domain\Assistant\ClaimChecks\Facts\TradesmanWords;
use App\Domain\Assistant\Context\Dossier\Cards\SettledCards;
use App\Domain\Assistant\Subjects\Conversation\CardOutcomes;
use App\Domain\Proposals\CardConversation;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\ProposalWording;
use App\Domain\Rooms\Outbound\ApprovedMessages;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Jak řemeslník vyřídil karty k subjektu (#1178, rozhodnutí orchestrátora 21. 11. 2026 při review #1258): co Bára
 * navrhla, co odpověděl a jak to dopadlo. Myšlení, které probudila odpověď na jeho otázku, tu odpověď najde tady,
 * podnět sám nese jen odkaz na událost. Jen to, co je pro myšlení nové, aby složka zůstala malá:
 * - kartu musel vyřídit člověk ({@see CardConversation::decider()}, stejné pravidlo jako u podnětu ze stažení, čtení
 *   karet je sdílené v {@see SettledCards}); co stáhla Bára nebo kód, člověk nerozhodl;
 * - karta, která do místnosti dala zprávu ({@see ApprovedMessages}), je ve složce jako zpráva se stavem;
 * - zamítnuté karty zůstávají, opírá se o ně paměť zahozených návrhů (#228).
 *
 * Znění a odpověď dá {@see ProposalWording} stejně jako výtahu v historii rozhovoru, zkrácené jako zprávy složky.
 * Odpověď kolegy na kartu z cizího rozhovoru tu je: složka je pohled firmy, ne vlastníka rozhovoru (pravidlo
 * #1177 L3-2 je rozhodnutí orchestrátora pro historii rozhovoru, ne zakladatele). Kód text nečte, jen vybírá pole.
 * Čte ve firmě z `CompanyContext::run()` volajícího.
 *
 * TODO(#746): eval, že Hlídač po odpovědi na svou otázku s ní počítá a neptá se znovu.
 */
final readonly class DossierSettledCards
{
    /** Nejvýš tolik karet: myšlení potřebuje to poslední, ne celou historii. */
    public const int LIMIT = 10;

    public function __construct(private ProposalWording $wording, private SettledCards $cards, private ApprovedMessages $messages) {}

    /**
     * Karty subjektu `$subject` pod kterýmkoli z `$subjectIds` (spojená místa) vyřízené od `$since`, nejvýš
     * {@see self::LIMIT} nejnovějších, od nejstarší. Subjekt, nad kterým návrhy nejsou, nemá nic.
     *
     * @param  list<string>  $subjectIds
     * @return list<array<string, mixed>>
     */
    public function of(?SubjectRef $subject, array $subjectIds, CarbonImmutable $since, Timezone $timezone): array
    {
        if ($subject === null) {
            return [];
        }
        $shown = $this->cards($subject, $subjectIds, $since)->reverse();

        $unsent = $this->unsent($shown);

        return array_values($shown->map(fn (Proposal $card): array => array_filter([
            'id' => $card->id,
            'type' => $card->type,
            'settled_at' => IsoTimeRange::instantIn($card->settled_at ?? $since, $timezone),
            ...Dossier::shortened('text', $this->wording->of($card)),
            ...Dossier::shortened('answer', $this->wording->answer($card)),
            // Kdy odpověděl vlastními slovy nebo volbou: zpráva zákazníkovi může odejít až další den a „zítra“ z jeho
            // odpovědi model převede na den podle tohohle času; stejnou hodnotu dostane kontrola (#1281 A3).
            'answered' => $card->answerWords() === null ? null : TradesmanWords::answered($card, $timezone),
            'result' => $card->outcome?->value,
            ...$unsent[$card->id] ?? [],
        ], fn (mixed $value) => $value !== null))->all());
    }

    /**
     * Zpráva zákazníkovi, která z karty neodešla, a jestli na ni čeká: tatáž fakta, která má tah řemeslníka
     * ({@see CardOutcomes}, #1819). Výtah se skládá jen kartám, které zprávu neposlaly.
     *
     * @param  Collection<int, Proposal>  $shown
     * @return array<string, array<string, mixed>> podle ID karty
     */
    private function unsent(Collection $shown): array
    {
        $cards = $shown->filter(fn (Proposal $card): bool => ! in_array($card->outcome, [SettlementOutcome::Approved, SettlementOutcome::Answered], true));

        // Líně: výtah vede přes režimy tahu zpátky ke složce.
        return $cards->isEmpty() ? [] : array_map(
            fn (array $outcome): array => array_intersect_key($outcome, ['message' => true, 'customer_waiting' => true]),
            app(CardOutcomes::class)->of($cards->mapWithKeys(fn (Proposal $card): array => [$card->id => $card])->all()),
        );
    }

    /**
     * Výběr karet pro {@see self::of()}, nejnovější první: vyřídil je člověk, nedaly do místnosti zprávu, nejvýš
     * {@see self::LIMIT}. Stejný výběr dává kontrole slova řemeslníka z odpovědí na karty subjektu (#1989).
     *
     * @param  list<string>  $subjectIds
     * @return Collection<int, Proposal>
     */
    public function cards(SubjectRef $subject, array $subjectIds, CarbonImmutable $since): Collection
    {
        return $this->cards->decided(SettledCards::ofSubject($subject, $subjectIds, $since), self::LIMIT, function (Collection $batch): Collection {
            $messaged = $this->messages->ofProposals(array_values($batch->map(fn (Proposal $card) => $card->id)->all()));

            return $batch->filter(fn (Proposal $card) => ! isset($messaged[$card->id]));
        });
    }
}
