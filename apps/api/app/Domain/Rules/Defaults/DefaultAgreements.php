<?php

namespace App\Domain\Rules\Defaults;

use App\Domain\Rooms\Outbound\TemplateAreas\Appointments\AppointmentsArea;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\Kinds\Autonomy\AutonomyKind;
use App\Domain\Rules\RuleOrigin;
use App\Domain\Rules\Scopes\Company\CompanyScopeType;

/**
 * Výchozí dohody nové firmy (ADR 0044, dodatek 5. 12. 2026). Zakladatel: „vse je dohoda my jen dodame defaulty“.
 * Výchozí stav Báry je proto dohoda, kterou firma vidí v Šuplíku a přes Báru změní nebo zruší, ne konstanta v kódu.
 * Zapisuje je registrace s firmou (`SignIn`) s původem `onboarding`. Stávající firmy je nedostanou, protože před
 * pilotem nejsou.
 *
 * Termíny: Bára je udělá a dá vědět (#1791; zakladatel 5. 12. 2026 „DELAME AUTONOM,NIOHO ASISTENTA HALO, NE VSUDE
 * BUDE POTVRZENI“ a k termínu z volných časů „Sama všude (Doporučeno)“).
 */
final class DefaultAgreements
{
    /** @return list<AgreeRule> */
    public static function forNewCompany(): array
    {
        return [
            new AgreeRule(AutonomyKind::NAME, CompanyScopeType::NAME, null, '', RuleOrigin::Onboarding->value, [
                'level' => AutonomyKind::DO_AND_TELL, 'area' => AppointmentsArea::NAME,
            ]),
        ];
    }
}
