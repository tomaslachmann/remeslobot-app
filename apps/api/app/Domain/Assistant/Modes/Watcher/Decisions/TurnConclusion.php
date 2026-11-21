<?php

namespace App\Domain\Assistant\Modes\Watcher\Decisions;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Modes\Watcher\Decisions\Actions\RecordDecision;
use App\Domain\Assistant\Modes\Watcher\WatcherDelivery;
use App\Domain\Assistant\Subjects\TurnClock;
use App\Domain\Assistant\TurnFinish;
use App\Support\Tenancy\CompanyContext;

/**
 * Tah Hlídače skončí právě jedním rozhodnutím (#1094, ADR 0044), na konci tahu i na stropu volání: zapsané nástrojem
 * rozhodnutí stačí. Tah, který jednal (volání nástroje založilo návrh, nebo vzalo zpátky vlastní kartu) a nerozhodl,
 * zapíše `acted` s tím návrhem a důvodem `other` (rozhodnutí orchestrátora 16. 11. 2026, u stažení 18. 11. 2026
 * v #1171). Stejně tah, kterému odchozí zprávy přijaly šablonu zákazníkovi ({@see WatcherDelivery::sent()}, #227);
 * zpráva zákazníkovi návrh nemá. Jinak chce vynucené volání `stay_silent`; když nevyjde, záloha má vždy důvod `no_decision` a zapíše
 * mlčení `no_decision` ({@see self::afterFallback()}). Rozhodnutí zapisuje aktér režimu, který ho předá.
 */
final readonly class TurnConclusion
{
    public function __construct(private TurnJournal $journal) {}

    /** Konec tahu nebo strop volání (tabulka testů #224, řádek „volání nad pojistkou“): `acted`, hotovo, nebo vynucené rozhodnutí. */
    public function conclude(AssistantTurn $turn, Actor $actor): TurnFinish
    {
        if (CompanyContext::run($turn->companyId, fn () => AssistantDecision::query()->where('turn_id', $turn->id)->exists())) {
            return TurnFinish::done();
        }
        $proposalId = $this->journal->steps($turn)->proposalActedOn();
        if ($proposalId === null && ! app(WatcherDelivery::class)->sent($turn)) {
            return TurnFinish::answer(FallbackReason::NoDecision);
        }
        $this->record($turn, $actor, DecisionKind::Acted, DecisionReason::Other, 'acted', $proposalId);

        return TurnFinish::done();
    }

    /**
     * Tah skončil zálohou bez rozhodnutí: zapíše mlčení `no_decision`, ať Bára příště ví, že nad
     * podněty nerozhodla. Rozhodnutí, které tah už zapsal, zůstane (jedno na tah, {@see RecordDecision}).
     * Subjekt, který mezitím zmizel, rozhodnutí odmítne; pak není k čemu ho psát.
     */
    public function afterFallback(AssistantTurn $turn, Actor $actor): void
    {
        $this->record($turn, $actor, DecisionKind::Silent, DecisionReason::NoDecision, 'no_decision');
    }

    /**
     * Zapíše rozhodnutí tahu pod klíčem `turn:{turn_id}:{$key}`. Den firmy ze začátku tahu, ne z „teď“:
     * opakovaný konec přes půlnoc má týž vstup pod týmž klíčem.
     */
    private function record(AssistantTurn $turn, Actor $actor, DecisionKind $kind, DecisionReason $reason, string $key, ?string $proposalId = null): void
    {
        $localDate = CompanyContext::run($turn->companyId, fn () => (string) TurnClock::timezone()->localDate($turn->startedAt));

        app(Actions::class)->run($actor, new RecordDecision(
            $turn->id, $turn->subjectType, $turn->subjectId, $kind, $reason, $localDate, proposalId: $proposalId,
        ), "turn:{$turn->id}:{$key}");
    }
}
