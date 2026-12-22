<?php

namespace App\Domain\Proposals;

/**
 * Odkazy karet na verze dohod (`proposals.rule_version_id`, #1219) pro modul dohod, který verzi maže při výmazu člověka
 * (#296). Karta zůstane, jen už neříká, podle které dohody vznikla, ani ve které složce ji Bára viděla.
 */
final class AgreementCitations
{
    /** @param list<string> $ruleVersionIds */
    public static function detach(array $ruleVersionIds): void
    {
        // Bez modelu, ať se kartě nezmění `updated_at`: její obsah ani stav se nemění.
        Proposal::query()->whereIn('rule_version_id', $ruleVersionIds)->toBase()
            ->update(['rule_version_id' => null, 'rule_subject_type' => null, 'rule_subject_id' => null]);
    }
}
