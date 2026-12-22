<?php

namespace App\Domain\Rules\PersonErasure;

use App\Domain\Actions\ActionContext;
use App\Domain\Jobs\Job;
use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Person;
use App\Domain\Proposals\AgreementCitations;
use App\Domain\Rules\Events\RuleEnded;
use App\Domain\Rules\Rule;
use App\Domain\Rules\RuleState;
use App\Domain\Rules\RuleVersion;
use App\Domain\Rules\Scopes\Job\JobScopeType;
use App\Domain\Rules\Scopes\Person\PersonScopeType;
use Illuminate\Database\Eloquent\Builder;

/**
 * Krok výmazu člověka pro dohody s jeho rozsahem a s rozsahem jeho zakázek (#296, zakladatel 22. 12. 2026: „Smazat
 * a pohlídat (Doporučeno)“): kanonická věta ho může jmenovat a verze je neměnná (ADR 0044), takže se dohoda smaže celá,
 * se všemi verzemi, i ukončenými a s těmi, které zůstaly na ID lidí sloučených do něj. Všechny verze jedné dohody mají
 * stejný rozsah: nahrazení jiný nedovolí a sloučení převede člověka na výsledného. Odkazy karet na verzi se napřed
 * odpojí ({@see AgreementCitations}). Platná dohoda skončí událostí `rule.ended`.
 *
 * Potvrzení i nahrazení dohody člověka drží člověka zamčeného ({@see PersonScopeType::scopeId()}), během výmazu žádná
 * nepřibude. Ukončení dohody člověka nezamyká, počká na zámku dohody.
 */
final readonly class RulesErasureStep implements ErasureStep
{
    public function name(): string
    {
        return 'rules';
    }

    public function erase(ActionContext $context, Person $person, array $personIds): void
    {
        $scoped = RuleVersion::query()
            ->where(fn (Builder $about) => $about->where('scope_type', PersonScopeType::NAME)->whereIn('scope_id', $personIds))
            ->orWhere(fn (Builder $about) => $about->where('scope_type', JobScopeType::NAME)
                ->whereIn('scope_id', Job::query()->whereIn('customer_person_id', $personIds)->select('id')))
            ->select('rule_id');
        $rules = Rule::query()->whereIn('id', $scoped)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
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
    }
}
