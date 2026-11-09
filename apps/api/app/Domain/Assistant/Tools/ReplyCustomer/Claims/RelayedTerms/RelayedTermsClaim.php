<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\RelayedTerms;

use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Tools\ReplyCustomer\Check\ClaimCheck;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKind;

/**
 * Tvrzení `relayed_terms` (#731, jiné než `tradesman_said` z ADR 0041): cena, termín, dostupnost nebo sleva z toho, co
 * řemeslník řekl a tenhle tah to má předat. Co v jeho slovech je, posoudí kontrolní volání proti faktu
 * {@see ClaimCheck::TRADESMAN_WORDS}; mimo navazující tah opora neplatí (hlídá `ReplyDraft`), na kartě
 * už se to nekontroluje, text tam schvaluje on sám.
 *
 * Třída „na potvrzení, dokud řemeslník oblast nepovolí“: zakladatel 8. 11. 2026 „cena a termín jdou přes kartu“,
 * sleva je cena (rozhodnutí manažera k #731). `AlwaysConfirm` nejde, tah za zákazníka by rovnou odmítla.
 *
 * TODO(#58): povolení oblasti by pustilo i slevu; zakladatel 3. 11. 2026 chce slevy vždy na potvrzení.
 */
final readonly class RelayedTermsClaim implements ClaimKind, ConfirmUntilGranted
{
    public const string NAME = 'relayed_terms';

    public function name(): string
    {
        return self::NAME;
    }

    public function schema(): array
    {
        return StrictSchema::object([
            'kind' => ['type' => 'string', 'enum' => [self::NAME], 'description' => 'Cena, termín, dostupnost (kdy má čas nebo kdy přijede) nebo sleva, kterou řekl řemeslník a máš ji předat zákazníkovi. Jen když vstup má from tradesman_answer. Řekni to jeho slovy a nic nepřidávej. Když v jeho slovech cena, termín, dostupnost ani sleva nejsou (třeba „ano, odvezu to“), tohle tvrzení nedávej a pošli prázdný seznam: jeho slova kontrola zná.'],
        ]);
    }

    public function support(array $claim, ScriptContent $script): array
    {
        return ['rests_on' => ClaimCheck::TRADESMAN_WORDS];
    }

    /** Fráze nemá: částku ani čas tu nezná kód, řekl je řemeslník a Bára je předá slovy. */
    public function phrase(array $claim, ScriptContent $script): ?string
    {
        return null;
    }

    public function riskType(): string
    {
        return self::class;
    }

    /** Mimo navazující tah je to omyl modelu: dostane další pokus a odpoví bez tvrzení. */
    public function endsTurnWithoutSupport(): bool
    {
        return false;
    }
}
