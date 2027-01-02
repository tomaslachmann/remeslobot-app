<?php

namespace App\Domain\Assistant\Sources\Cue;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\Facts\AskedByThinking;
use App\Domain\Assistant\ClaimChecks\Facts\SubjectTradesmanWords;
use App\Domain\Assistant\Modes\Watcher\Cues\AnsweredCards;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\InvoiceOverdue\UnwatchedInvoices;
use App\Domain\Assistant\Sources\TurnSource;
use App\Domain\Assistant\Starts\Cue\CueStart;
use App\Domain\Assistant\Subjects\ExistingSubject;
use App\Domain\Assistant\Subjects\TurnInput;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Subjects\TurnSubject;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Proposals\Proposal;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\Timezone;

/**
 * Myslící tah z podnětů (#1093): vstupem jsou podněty, které tah zabral ({@see CueStart}), tedy
 * podněty s jeho `turn_id`, v pořadí `due_at`. Nejsou to zprávy subjektu, proto historie sahá až do
 * konce a zákazník po záloze nic nedostane (ADR 0044).
 *
 * Model dostane podnět v jeho obalu `{source: 'cue', kind, source_ref, due_at}` ({@see self::envelope()}, vrstva 6).
 * Člověka subjektu tah z podnětů nezná, ukáže ho složka (vrstva 5).
 *
 * Subjekt, který mezitím zmizel, vstupy nemá: tah skončí zálohou bez volání modelu (`inputs_gone`),
 * nikomu nic nepředá a nespadne. Složku by nad ním ani složit nešlo.
 *
 * @phpstan-import-type CueEnvelope from TurnInput
 */
final readonly class CueSource implements TurnSource
{
    public const string SOURCE = 'cue';

    public function __construct(private AnsweredCards $answered, private SubjectTradesmanWords $words, private UnwatchedInvoices $unwatched) {}

    public function name(): string
    {
        return CueStart::TRIGGER;
    }

    public function inputs(AssistantTurn $turn, TurnSubject $subject, array $channels): TurnInputs
    {
        if ($subject instanceof ExistingSubject && ! $subject->existsInCompany($turn->subjectId)) {
            return new TurnInputs([], null);
        }
        $cues = AssistantCue::ofSubject($turn->subjectType, $turn->subjectId)
            ->where('turn_id', $turn->id)
            ->orderBy('due_at')->orderBy('id')->get();

        // Sloučené podněty (stráže je slily do porady, #533) jdou před vlastní, ať poslední vstup je podnět tahu.
        $own = array_values($cues->all());

        return new TurnInputs(
            array_map(
                fn (AssistantCue $cue) => new TurnInput($cue->id, self::SOURCE, $cue->kind->value, $cue->due_at, ownEnvelope: fn (Timezone $timezone) => self::envelope($cue, $timezone, $cue->turn_id !== $turn->id)),
                [...$this->merged($own), ...$own],
            ),
            null,
            historyToEnd: true,
        );
    }

    /**
     * Podněty sloučené do podnětů tahu přes všechny kroky `merged_into` (večerní porada nad stropem odkazuje na
     * ranní, podnět na večerní; odkazy se při změně stropu nepřepisují, ADR 0044), od nejstaršího. Podnět faktury po
     * splatnosti porada nedostane, když firma jejich hlídání po slití vypnula (#2540).
     *
     * @param  list<AssistantCue>  $taken
     * @return list<AssistantCue>
     */
    private function merged(array $taken): array
    {
        $merged = [];
        $seen = $level = array_map(fn (AssistantCue $cue) => $cue->id, $taken);
        while ($level !== []) {
            // Navštívené se nečtou znovu, pro případ cyklu. Pojistka nemá test, protože cyklus nejde založit: každý podnět má
            // jediný `merged_into` a podnět tahu (`thought`) žádný, takže odkazy dosažitelné z něj tvoří strom.
            $next = AssistantCue::query()->whereIn('merged_into', $level)->whereNotIn('id', $seen)->get()->all();
            $merged = [...$merged, ...$next];
            $level = array_map(fn (AssistantCue $cue) => $cue->id, $next);
            $seen = [...$seen, ...$level];
        }
        $merged = array_values(array_filter($merged, fn (AssistantCue $cue) => ! $this->unwatched->contains($cue)));
        usort($merged, fn (AssistantCue $a, AssistantCue $b) => [$a->due_at, $a->id] <=> [$b->due_at, $b->id]);

        return $merged;
    }

    /**
     * Obal podnětu (vrstva 6, #224): podnět není zpráva od zákazníka, takže nemá `received_at` ani `body`.
     * Druh říká, proč se Bára zamýšlí, `source_ref`, z čeho podnět vznikl; co se u subjektu stalo,
     * ukáže složka (vrstva 5). `due_at` v pásmu firmy, které dá {@see TurnInputs::envelopes()} (#663).
     * Sloučený podnět nese navíc `merged_from`: u koho vznikl, ať porada ví, nad kým se zamýšlet.
     *
     * @return CueEnvelope
     */
    private static function envelope(AssistantCue $cue, Timezone $timezone, bool $merged = false): array
    {
        return [
            'source' => self::SOURCE,
            'kind' => $cue->kind->value,
            'source_ref' => $cue->source_ref,
            'due_at' => IsoTimeRange::instantIn($cue->due_at, $timezone),
            ...($merged ? ['merged_from' => ['subject_type' => $cue->subject_type, 'subject_id' => $cue->subject_id]] : []),
        ];
    }

    /** Podnět, který přijde za běhu, vezme další tah. */
    public function arrived(AssistantTurn $turn, TurnSubject $subject, array $channels): TurnInputs
    {
        return new TurnInputs([], null);
    }

    /**
     * Slova řemeslníka z karet, jejichž odpověď tenhle tah probudila (#1281 A3, {@see AnsweredCards}): podněty tahu, jejichž zdrojem je
     * vyřízení karty odpovědí (`proposal.settled` s výsledkem `answered`, #1178), dají podklad `tradesman_words`
     * i s časem odpovědi, o který se opře zpráva zákazníkovi. Bára tak předá, co řemeslník odpověděl, bez další karty
     * (zakladatel 21. 11. 2026: „Předá to sama (Recommended)“). Jen výsledek `answered`: otázka s příkazem, který po
     * odpovědi neprošel (`failed`, třeba termín, který se kvůli kolizi nepodržel), slova na kartě má dál, ale systém je
     * právě odmítl provést, takže oporou nejsou (review #1350 S1). Podněty slité do porady se nepočítají, porada zákazníkovi nepíše.
     * K nim slova z ostatních karet subjektu, na které řemeslník odpověděl, i z dřívějších tahů (#1989; zakladatel
     * 13. 12. 2026: „Ano, vždy (Doporučeno)“), každá karta jednou a všechny od nejstarší odpovědi ({@see SubjectTradesmanWords}).
     * Před nimi jdou otázky myšlení, které u řemeslníka pořád čekají a tah je kontrole nedává sám ({@see AskedByThinking}).
     *
     * TODO(#746): proti druhé zprávě s týmiž slovy chrání jen pořadí tahů (Hlídač běží po navazujícím tahu, stráž
     * `follow_up_pending`) a to, že model svou dřívější zprávu vidí; případ bez evalu: Hlídač po navazujícím tahu,
     * který slova už předal, zákazníkovi znovu nepíše.
     */
    public function checkFacts(AssistantTurn $turn): array
    {
        // Otázky myšlení, které u řemeslníka čekají a tah je kontrole nedává sám; z kontejneru až tady (původ tahu
        // závisí na registru režimů).
        return [...app(AskedByThinking::class)->waiting($turn), ...$this->words->of($turn, $this->answered->of($turn->id))];
    }

    public function templateOnFallback(): bool
    {
        return false;
    }

    public function refusal(TurnTool $tool): ?string
    {
        return null;
    }

    public function followsUp(): bool
    {
        return false;
    }
}
