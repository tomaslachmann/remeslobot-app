<?php

namespace App\Domain\Rules\Kinds\Tone;

use App\Domain\Actions\Rejection;
use App\Domain\Rules\Kinds\RuleKind;
use App\Domain\Rules\Scopes\Company\CompanyScopeType;
use App\Domain\Rules\Scopes\Person\PersonScopeType;

/**
 * Tón a oslovení zákazníka (#259, #408): volná věta pro model („tykám zákazníkům“), ne vynucený
 * druh. Platí pro firmu, nebo pro jednoho člověka (zakladatel 4. 11. 2026: „Firma i člověk“);
 * dohoda pro člověka přebije firemní. Bez dohody platí výchozí vykání.
 *
 * TODO(#408): tah čte tón odsud (firma do vrstvy firmy, člověk do vrstvy subjektu) a věta
 * „Zákazníkovi vykáš.“ z instrukcí režimu customer zmizí; do té doby je výchozí věta na obou místech.
 */
final readonly class ToneKind implements RuleKind
{
    public const string NAME = 'tone';

    /** Výchozí tón bez dohody (vize v4 §5.1: „vyká zákazníkům“). */
    public const string FALLBACK = 'Zákazníkovi vykáš.';

    public function name(): string
    {
        return self::NAME;
    }

    public function enforced(): bool
    {
        return false;
    }

    public function scopeTypes(): array
    {
        return [CompanyScopeType::NAME, PersonScopeType::NAME];
    }

    public function params(array $params): array
    {
        if ($params !== []) {
            throw new Rejection('invalid_rule_params', 'Dohoda o tónu je jen věta, parametry nemá.');
        }

        return [];
    }

    public function fallback(): string
    {
        return self::FALLBACK;
    }
}
