<?php

namespace App\Domain\Drawer\Sections\Days;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Conversation\Conversation;
use App\Domain\Conversation\Days\FoldedDay;
use App\Domain\Drawer\Records\FilterSchema;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Drawer\Records\RecordQuery;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Drawer\Records\Visits\VisitsRecordKind;
use App\Domain\Steps\AssistantStep;
use App\Domain\Steps\Steps;
use App\Support\Time\LocalDate;
use LogicException;

/**
 * Čtení dnů pro přihrádku Dny (#290, vize 5.5): výpis dnů s věcmi a detail jednoho dne. Den je den
 * rozhovoru uživatele z kontextu ({@see Conversation}), zastávky jsou návštěvy z registru druhů
 * záznamů ({@see RecordKinds}, takže platí jejich zdroj i pevná hranice) a kroky parťáka čte {@see Steps}, ale jen ty, které patří do rozhovoru toho, kdo čte ({@see ownSteps()}).
 */
final readonly class Days
{
    public function __construct(
        private Conversation $conversation,
        private RecordKinds $kinds,
        private Steps $steps,
    ) {}

    /**
     * Nejvýš `$limit` dnů s věcmi před dnem `$before` (bez něj od nejnovějšího, včetně dneška). Další
     * stránka je tam, kde je za posledním dnem na stránce ještě nějaký.
     */
    public function page(int $limit, ?LocalDate $before): DayPage
    {
        $today = $this->conversation->today();
        $days = $this->conversation->recentFolded($limit + 1, $before);
        $shown = array_slice($days, 0, $limit);
        $last = $shown === [] ? null : $shown[count($shown) - 1];

        return new DayPage(
            array_map(fn (FoldedDay $day) => $day->namedWhenToday($today), $shown),
            $this->conversation->foldedCount(),
            count($days) > $limit && $last !== null ? (string) $last->date : null,
        );
    }

    /**
     * Detail dne `$date` pro aktéra: počet věcí dne, zastávky (nejvýš padesát) a kroky parťáka z rozhovoru toho, kdo čte (krok jiného člena firmy ani krok bez místa v rozhovoru se neukáže). Den,
     * kdy nic nebylo, je prázdný detail, ne chyba.
     */
    public function detail(LocalDate $date, Actor $actor): DayDetail
    {
        return new DayDetail($this->conversation->folded($date)->namedWhenToday($this->conversation->today()), $this->stops($date, $actor), $this->ownSteps($date));
    }

    /**
     * Kroky dne, které patří do rozhovoru čtenáře: kroky, na které rozhovor ukazuje (odkaz na krok),
     * a kroky návrhů, na které rozhovor ukazuje (odkaz na návrh nebo výsledek karty); obojí z kteréhokoli
     * dne, ne jen z toho. Kroky ostatních členů firmy ani kroky bez místa v rozhovoru se nevrací.
     *
     * Odchozí zprávy bez návrhu (`MessageSteps`) odkaz do rozhovoru nemají, v detailu dne tedy zatím nejsou (otázka pro zakladatele v PR #966).
     *
     * @return list<AssistantStep>
     */
    private function ownSteps(LocalDate $date): array
    {
        $day = $this->steps->on($date);
        $steps = $this->conversation->stepsAmong(array_map(fn (AssistantStep $step) => $step->id, $day));
        $proposals = $this->conversation->proposalsAmong(array_values(array_unique(array_filter(array_map(fn (AssistantStep $step) => $step->proposal_id, $day)))));

        return array_values(array_filter($day, fn (AssistantStep $step) => in_array($step->id, $steps, true) || in_array($step->proposal_id, $proposals, true)));
    }

    /**
     * Návštěvy, které ten den zasáhly, od nejstarší.
     *
     * @return list<RecordRow>
     */
    private function stops(LocalDate $date, Actor $actor): array
    {
        try {
            $query = $this->kinds->query(VisitsRecordKind::NAME, [FilterSchema::FROM => (string) $date, FilterSchema::TO => (string) $date], limit: RecordQuery::MAX_LIMIT);
            $stops = $this->kinds->list($query, $actor)->items;
        } catch (Rejection $rejection) {
            // Druh i filtry jsou z kódu, ne ze vstupu: odmítnutí tu je chyba, ne odpověď řemeslníkovi.
            throw new LogicException('Zastávky dne nešly přečíst: '.$rejection->getMessage(), previous: $rejection);
        }
        usort($stops, fn (RecordRow $a, RecordRow $b) => $a->date <=> $b->date);

        return $stops;
    }
}
