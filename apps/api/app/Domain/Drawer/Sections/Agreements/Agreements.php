<?php

namespace App\Domain\Drawer\Sections\Agreements;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Drawer\Records\Memories\MemoriesRecordKind;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Drawer\Records\RecordPage;
use App\Domain\Proposals\Commands\AgreeRule\AgreeRuleCommand;
use App\Domain\Proposals\Commands\AgreeRules\AgreeRulesCommand;
use App\Domain\Proposals\OpenProposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Rules\Book\RuleBook;
use App\Domain\Rules\Book\RuleBookEntry;
use App\Domain\Rules\Kinds\Autonomy\AutonomyRules;
use App\Domain\Rules\RuleTargets;
use LogicException;

/**
 * Obsah přihrádky Dohody (#295, návrh 33): jediné místo, kde řemeslník vidí, co smí Bára sama, čím se řídí a co se
 * naučila. Nic vlastního neukládá, skládá čtecí modely vlastníků: dohody z {@see RuleBook}, paměť z druhu záznamu
 * `memories` (stejné řádky a stejná hranice jako výpis záznamů), čekající návrhy dohod z {@see Proposals}.
 * Čte ve firmě z `CompanyContext::run()` volajícího a za uživatele z `UserContext`.
 *
 * TODO(#596): po zavedení rolí omezit dohody s rozsahem člověk a zakázka (popisek nese jméno a kontakt zákazníka);
 * člen vidí jen své zakázky.
 */
final readonly class Agreements
{
    /** Kolik pamětí oddíl „Co se naučila“ ukáže hned; další stránky čte výpis záznamů druhu `memories`. */
    public const int LEARNED_LIMIT = 20;

    public function __construct(
        private RuleBook $rules,
        private RecordKinds $kinds,
        private Proposals $proposals,
        private AutonomyRules $autonomy,
    ) {}

    public function overview(Actor $actor): AgreementsOverview
    {
        $firm = app(RuleTargets::class)->company();
        // Dohody, které přehled samostatnosti skutečně ukazuje, se v pravidlech neopakují; ostatní (i pro zákazníky) ano.
        $levels = $this->autonomy->overviewWithVersions($firm);
        $shown = array_column($levels, 'version_id');

        return new AgreementsOverview(
            autonomy: AutonomyRules::withoutVersions($levels),
            rules: array_values(array_filter($this->rules->entries(), fn (RuleBookEntry $entry): bool => ! in_array($entry->rule->versionId, $shown, true))),
            learned: $this->learned($actor),
            waiting: $this->waiting(),
            fixedBoundaries: FixedBoundaries::all(),
        );
    }

    /** Údaj na dlaždici přihrádky: kolik dohod všech druhů teď platí. */
    public function count(): int
    {
        return $this->rules->count();
    }

    private function learned(Actor $actor): RecordPage
    {
        try {
            return $this->kinds->list($this->kinds->query(MemoriesRecordKind::NAME, newestFirst: true, limit: self::LEARNED_LIMIT), $actor);
        } catch (Rejection $rejection) {
            // Druh i řazení jsou z kódu, ne ze vstupu: odmítnutí tu je chyba, ne odpověď řemeslníkovi.
            throw new LogicException('Přihrádka Dohody nepřečetla paměť: '.$rejection->getMessage(), previous: $rejection);
        }
    }

    /**
     * Čekající návrhy dohod (`agree_rule` a `agree_rules` z věty řemeslníka, #261, #2538), které čtenář vidí. Výběr podle druhu
     * dělá modul návrhů ({@see Proposals::waiting()}), text se nečte.
     * TODO(#193): návrhy dohod z porady (z pozorování, třeba změna ceníku) přibudou s poradou.
     *
     * @return list<OpenProposal>
     */
    private function waiting(): array
    {
        return $this->proposals->waiting(kinds: [AgreeRuleCommand::NAME, AgreeRulesCommand::NAME]);
    }
}
