<?php

namespace App\Domain\Rules\Scopes\Person\Merge;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\People\Merge\MergeStep;
use App\Domain\People\Merge\PersonMerge;
use App\Domain\People\Person;
use App\Domain\Rules\Internal\RuleDraft;
use App\Domain\Rules\Internal\RuleRecords;
use App\Domain\Rules\Rule;
use App\Domain\Rules\RuleOrigin;
use App\Domain\Rules\RuleState;
use App\Domain\Rules\RuleVersion;
use App\Domain\Rules\Scopes\Person\PersonScopeType;

/**
 * Krok sloučení lidí pro dohody s rozsahem člověka (#1111, rozhodnutí koordinátora 21. 11. 2026): platná verze dohody
 * s rozsahem sloučeného člověka se ukončí a vznikne nová s rozsahem výsledného. Verze zůstávají
 * neměnné (ADR 0044). Nová verze má původ `person_merge` s odkazem na řádek `person_merges`
 * a potvrdil ji ten, kdo potvrdil sloučení. Druh, parametry i kanonická věta zůstanou, mluví o témž
 * člověku. Ukončené verze a dohody, které už neplatí (stav jiný než aktivní), zůstanou v historii na
 * starém ID. Když mají oba vynucenou dohodu stejného druhu, se stejnými parametry platí dál dohoda
 * výsledného a verze sloučeného se jen ukončí; s jinými se sloučení celé odmítne (`merge_rule_conflict`).
 */
final readonly class PersonScopeMergeStep implements MergeStep
{
    public function name(): string
    {
        return 'rules';
    }

    /** @throws Rejection */
    public function merge(ActionContext $context, Person $from, Person $into): void
    {
        $merge = PersonMerge::query()->where('from_person_id', $from->id)->sole();
        $open = RuleVersion::query()->where('scope_type', PersonScopeType::NAME)->where('scope_id', $from->id)
            ->whereRaw('upper_inf(valid_during)')->whereIn('rule_id', Rule::query()->select('id')->where('state', RuleState::Active))
            ->orderBy('id')->get();

        foreach ($open as $version) {
            RuleRecords::move($context, $version, RuleDraft::movedTo($version, $into->id, RuleOrigin::PersonMerge, $merge->id));
        }
    }
}
