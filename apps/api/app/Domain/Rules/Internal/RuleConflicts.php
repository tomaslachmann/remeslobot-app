<?php

namespace App\Domain\Rules\Internal;

use App\Domain\Actions\Rejection;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Střet vynucených dohod: na jedné úrovni rozsahu platí nejvýš jedna dohoda téhož druhu a tématu. Zápis
 * ({@see RuleRecords}) se ptá pod zámkem rozsahu, takže vidí i souběžnou; `EXCLUDE` v databázi je pojistka.
 */
final class RuleConflicts
{
    /**
     * Vynucená dohoda téhož druhu a tématu, která na stejné úrovni rozsahu platí od `$now` dál, je
     * nabídka nahrazení: odmítnutí s jejím ID. Volné druhy se můžou překrývat. Stav dohody se
     * tu (stejně jako v `EXCLUDE`) nečte, rozhoduje jen platnost verze: proto ukončení ({@see RuleRecords::terminate()})
     * zavře `valid_during` platné verze.
     *
     * @throws Rejection `rule_conflict`
     */
    public static function refuse(RuleDraft $draft, CarbonImmutable $now, ?string $superseded): void
    {
        $conflicting = self::existing($draft, $now, $superseded)?->value('id');

        if (is_string($conflicting)) {
            throw new Rejection(
                'rule_conflict',
                'Na stejné úrovni už platí dohoda stejného druhu. Chceš ji nahradit?',
                ['conflicting_rule_version_id' => $conflicting],
            );
        }
    }

    /**
     * Dotaz na vynucenou verzi téhož druhu a tématu, která na rozsahu návrhu platí od `$now` dál; u volného
     * druhu `null`, ty se můžou překrývat. Téma porovná stejná funkce jako `EXCLUDE` (`rule_version_topic()`, #260):
     * zákazy různých témat platí vedle sebe.
     */
    public static function existing(RuleDraft $draft, CarbonImmutable $now, ?string $superseded): ?Builder
    {
        if (! $draft->kind->enforced()) {
            return null;
        }

        return DB::table('rule_versions')
            ->where('kind', $draft->kind->name())
            ->where('scope_type', $draft->scopeType)
            ->where('scope_id', $draft->scopeId)
            ->whereRaw('rule_version_topic(params) = rule_version_topic(?::jsonb)', [json_encode((object) $draft->params, JSON_THROW_ON_ERROR)])
            ->whereRaw("valid_during && tstzrange(?, null, '[)')", [$now->toIso8601ZuluString('microsecond')])
            ->when($superseded !== null, fn ($query) => $query->where('id', '<>', $superseded));
    }
}
