<?php

namespace App\Domain\Rules\Kinds;

use App\Domain\Rules\Actions\AgreeSignedRule;

/**
 * Druh, u kterého některé dohody potvrdí jen podpis zařízení (#1617; povolení peněz, zakladatel 5. 11. 2026: „Obličej při
 * potvrzení a povolení (Recommended)“). Kdy, říká druh z ověřených parametrů: karta podpis podle toho chce a zápis bez
 * podpisu odmítne na každé cestě. Podepsanou dohodu zapíše {@see AgreeSignedRule}.
 */
interface RequiresSignedConsent extends RuleKind
{
    /** @param  array<string, mixed>  $params  parametry, jak je vrátil {@see RuleKind::params()} */
    public function requiresSignature(array $params): bool;
}
