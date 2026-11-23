<?php

use App\Domain\Company\Company;
use App\Domain\Rules\Actions\AdoptRuleTemplates;
use App\Domain\Rules\Book\RuleBook;
use App\Domain\Rules\Book\RuleBookEntry;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\RuleState;
use App\Domain\Rules\Scopes\ScopeTypes;
use App\Domain\Rules\Templates\RuleTemplate;
use App\Domain\Rules\Templates\RuleTemplates;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\People;
use Tests\Support\Rules;

/*
 * Čtecí model oddílu Dohody v Šuplíku (#262): dohody firmy, které teď platí, s větou, původem (i odkazem na šablonu),
 * rozsahem, začátkem platnosti a tím, jestli je vynucuje kód. Ukončené a nahrazené verze ani dohody jiné firmy v něm nejsou.
 */

/** @return list<RuleBookEntry> */
function ruleBook(Company $company): array
{
    return CompanyContext::run($company->id, fn () => app(RuleBook::class)->entries());
}

it('dohody firmy od nejnovější: věta, původ, rozsah se jménem, vynucená vs. volná a od kdy platí', function () {
    $a = Companies::create('Hájek podlahy');
    $novak = People::create($a, 'Jan Novák', '777123456');
    $this->travelTo('2026-11-04 08:00');
    $templates = app(RuleTemplates::class)->ofTrade('flooring');
    $fromTemplate = CompanyActions::run($a, new AdoptRuleTemplates('flooring'), actor: Rules::tradesman($a))->data['rule_version_ids'];
    $this->travelTo('2026-11-04 09:00');
    $never = Rules::id(Rules::agree($a, 'never_initiate', 'person', $novak, 'Novákovi sama nepiš.', ['forbids' => true]));

    $book = ruleBook($a);
    $entries = array_map(fn (RuleBookEntry $entry) => [$entry->rule->versionId, $entry->rule->kind, $entry->enforced, $entry->rule->sentence, $entry->rule->origin?->value, $entry->rule->scopeType, $entry->rule->scopeId, $entry->scopeLabel, $entry->rule->originRef], $book);

    expect($entries[0])->toBe([$never, 'never_initiate', true, 'Sama nezahajuj zprávy.', 'sentence', 'person', $novak, 'Jan Novák, +420 777 123 456', null])
        ->and(array_slice($entries, 1))->toEqualCanonicalizing(array_map(
            fn (string $version, RuleTemplate $template) => [$version, 'free', false, $template->sentence, 'template', 'company', $a->id, 'celá firma', $template->id],
            $fromTemplate,
            $templates,
        ))
        ->and($book[0]->rule->validFrom->toIso8601ZuluString())->toBe('2026-11-04T09:00:00Z')
        ->and($book[1]->rule->validFrom->toIso8601ZuluString())->toBe('2026-11-04T08:00:00Z')
        ->and($book[1]->rule->ruleId)->toBe(Rules::version($a, (string) $book[1]->rule->versionId)->rule_id);
});

it('nahrazená verze, ukončená dohoda ani dohoda jiné firmy v něm nejsou', function () {
    [$a, $b] = Companies::two();
    $this->travelTo('2026-11-04 08:00');
    $old = Rules::id(Rules::agree($a, 'tone', 'company', null, 'Zákazníkům tykám.'));
    $this->travelTo('2026-11-04 09:00');
    $new = Rules::id(Rules::agree($a, 'tone', 'company', null, 'Zákazníkům vykám.', supersedes: $old));
    $ended = Rules::identity($a, RuleState::Ended);
    Rules::run($a, new InsertRow('rule_versions', Rules::row($a, $ended, 'free', 'Ukončená věta.', '[2026-11-04 07:00:00+00,)')));
    Rules::id(Rules::agree($b, 'tone', 'company', null, 'Zákazníkům tykáme.'));

    expect(array_map(fn (RuleBookEntry $entry) => $entry->rule->versionId, ruleBook($a)))->toBe([$new]);
});

it('výchozí věta bez dohody rozsah ani popisek nemá, dohoda ano', function () {
    $a = Companies::create('Hájek podlahy');
    Rules::agree($a, 'tone', 'company', null, 'Zákazníkům tykám.');

    expect(RuleInEffect::fallback('tone', 'Zákazníkovi vykáš.')->scopeLabel(app(ScopeTypes::class)))->toBeNull()
        ->and(CompanyContext::run($a->id, fn () => app(RulesInEffect::class)->everything()[0]->scopeLabel(app(ScopeTypes::class))))->toBe('celá firma');
});
