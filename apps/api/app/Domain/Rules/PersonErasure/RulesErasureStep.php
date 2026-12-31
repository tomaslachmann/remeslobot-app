<?php

namespace App\Domain\Rules\PersonErasure;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\InvocationInput;
use App\Domain\Jobs\PersonErasure\JobTenures;
use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Erasure\LocksBeforeErasure;
use App\Domain\People\Person;
use App\Domain\Proposals\AgreementCitations;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\Actions\AgreeRules;
use App\Domain\Rules\Actions\AgreeSignedRule;
use App\Domain\Rules\Combined\CombinedAgreements;
use App\Domain\Rules\Events\RuleEnded;
use App\Domain\Rules\Rule;
use App\Domain\Rules\RuleState;
use App\Domain\Rules\RuleVersion;
use App\Domain\Rules\Scopes\ErasedWithPerson;
use App\Domain\Rules\Scopes\ScopeTypes;

/**
 * Krok výmazu člověka pro dohody s jeho rozsahem a s rozsahem jeho zakázek (#296, zakladatel 22. 12. 2026: „Smazat
 * a pohlídat (Doporučeno)“): kanonická věta ho může jmenovat a verze je neměnná (ADR 0044), takže se dohoda smaže celá,
 * se všemi verzemi, i ukončenými a s těmi, které zůstaly na ID lidí sloučených do něj. Všechny verze jedné dohody mají
 * stejný rozsah: nahrazení jiný nedovolí a sloučení převede člověka na výsledného. Odkazy karet na verzi se napřed
 * odpojí ({@see AgreementCitations}). Platná dohoda skončí událostí `rule.ended`. Věta a parametry zmizí i ze vstupů
 * příkazů, které dohodu zapsaly nebo o to jen přišly požádat (#1570). U zakázky, která mezitím přešla na
 * jiného zákazníka, zmizí ze vstupů z doby, kdy byla vymazaného ({@see JobTenures}), a dohoda, jejíž poslední verze je z té
 * doby. O celé dohodě rozhoduje poslední verze, protože verze na předchozí odkazuje a změnit ji nejde: dohoda, kterou od
 * té doby někdo nahradil, zůstane i se zněním z doby vymazaného, a dohoda jiného zákazníka, kterou vymazaný nahradil
 * svou, zmizí i se zněním z doby jiného. Dohoda z karty vznikla s kartou (`origin_ref`), ne až jejím schválením: karta
 * z doby vymazaného schválená po přepsání je jeho, karta z doby jiného zákazníka schválená v době vymazaného není.
 *
 * TODO(#1570): po pilotu smazat i starší znění z doby vymazaného v dohodě, kterou nový zákazník nahradil; chce to změnu
 * databáze (neměnné verze, ADR 0044).
 *
 * Potvrzení i nahrazení dohody člověka drží člověka zamčeného (`PersonScopeType::scopeId()`), během výmazu žádná
 * nepřibude. Ukončení dohody člověka nezamyká, počká na zámku dohody.
 */
final readonly class RulesErasureStep implements ErasureStep, LocksBeforeErasure
{
    public function __construct(private ScopeTypes $scopes, private JobTenures $tenures) {}

    public function name(): string
    {
        return 'rules';
    }

    /**
     * Dohody se zamykají před zámky ostatních kroků: schválená karta ukončení dohody drží dohodu a teprve pak se
     * vyřizuje její návrh. Krok návrhů, který by své návrhy zamkl dřív, by s ní uvázl.
     */
    public function lock(ActionContext $context, array $personIds): void
    {
        Rule::query()->whereIn('id', $this->ruleIds($personIds))->orderBy('id')->lockForUpdate()->get(['id']);
    }

    public function erase(ActionContext $context, Person $person, array $personIds): void
    {
        $rules = Rule::query()->whereIn('id', $this->ruleIds($personIds))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        // Zámek verzí počká na kartu, která na některou právě odkazuje cizím klíčem; odpojení ji pak uvidí.
        $versions = RuleVersion::query()->whereIn('rule_id', $rules->keys())->orderBy('id')->lockForUpdate()->get();
        /** @var list<string> $versionIds */
        $versionIds = $versions->modelKeys();

        foreach (RuleVersion::query()->whereIn('id', $versionIds)->whereRaw('upper_inf(valid_during)')->orderBy('id')->get() as $open) {
            if ($rules->get($open->rule_id)?->state === RuleState::Active) {
                $context->record(RuleEnded::class, $open->rule_id, ['rule_version_id' => $open->id, 'kind' => $open->kind, 'scope_type' => $open->scope_type]);
            }
        }
        AgreementCitations::detach($versionIds);
        RuleVersion::query()->whereIn('id', $versionIds)->delete();
        Rule::query()->whereIn('id', $rules->keys())->delete();

        // Rozsah nese vstup i u odmítnutého pokusu, ze kterého žádná dohoda nevznikla.
        $scopeIds = array_merge(...array_values($this->scopeIds($personIds)));
        InvocationInput::redact($context, AgreeRule::class, ['scopeId' => $scopeIds]);
        InvocationInput::redact($context, AgreeSignedRule::class, ['rule.scopeId' => $scopeIds, ...self::inParts('rule.parts', $scopeIds)]);
        InvocationInput::redact($context, AgreeRules::class, self::inParts('parts', $scopeIds));
        // Současné zakázky dává i rozsah výš, ze kterého se dohody mažou; přepsané zná jen `JobTenures`. Redigované se podruhé nemění.
        foreach ($this->tenures->ofPersons($personIds) as $tenure) {
            InvocationInput::redact($context, AgreeRule::class, ['scopeId' => $tenure->jobIds], during: $tenure->period, source: 'originRef');
            InvocationInput::redact($context, AgreeSignedRule::class, ['rule.scopeId' => $tenure->jobIds], during: $tenure->period, source: 'rule.originRef');
            InvocationInput::redact($context, AgreeSignedRule::class, self::inParts('rule.parts', $tenure->jobIds), during: $tenure->period, source: 'rule.parts.0.originRef');
            InvocationInput::redact($context, AgreeRules::class, self::inParts('parts', $tenure->jobIds), during: $tenure->period, source: 'parts.0.originRef');
        }
    }

    /**
     * Rozsah kterékoli části karty s víc dohodami; části zapsala jedna karta, takže zmizí všechny.
     *
     * @param  list<string>  $scopeIds
     * @return array<string, list<string>>
     */
    private static function inParts(string $parts, array $scopeIds): array
    {
        return array_fill_keys(array_map(fn (int $i): string => "{$parts}.{$i}.scopeId", range(0, CombinedAgreements::MAX_PARTS - 1)), $scopeIds);
    }

    /**
     * Dohody s rozsahem, který patří k vymazávaným lidem; které rozsahy to jsou, říkají jejich moduly. K nim dohody
     * přepsaných zakázek, jejichž poslední verze vznikla, dokud zakázka byla vymazávaného.
     *
     * @param  list<string>  $personIds
     * @return list<string>
     */
    private function ruleIds(array $personIds): array
    {
        $ids = [];
        foreach ($this->scopeIds($personIds) as $scope => $scopeIds) {
            /** @var list<string> $found */
            $found = RuleVersion::query()->where('scope_type', $scope)->whereIn('scope_id', $scopeIds)->pluck('rule_id')->all();
            $ids = [...$ids, ...$found];
        }
        /** @var list<string> $former */
        $former = JobTenures::writtenDuring(RuleVersion::query(), $this->tenures->formerOfPersons($personIds), 'scope_id', 'coalesce(origin_ref, id)')
            ->whereNotIn('id', RuleVersion::query()->whereNotNull('supersedes_id')->select('supersedes_id'))->pluck('rule_id')->all();
        $ids = [...$ids, ...$former];

        return array_values(array_unique($ids));
    }

    /**
     * ID rozsahů, které patří k vymazávaným lidem, podle druhu rozsahu.
     *
     * @param  list<string>  $personIds
     * @return array<string, list<string>>
     */
    private function scopeIds(array $personIds): array
    {
        $ids = [];
        foreach ($this->scopes->all() as $scope) {
            if ($scope instanceof ErasedWithPerson) {
                $ids[$scope->name()] = $scope->erasedScopeIds($personIds);
            }
        }

        return $ids;
    }
}
