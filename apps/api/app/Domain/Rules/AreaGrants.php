<?php

namespace App\Domain\Rules;

use App\Domain\Rules\Actions\AgreeRule;

/**
 * „Příště se neptat“ z karty návrhu (#488, story #194): pro koho jde povolit celou oblast (zakladatel 5. 11. 2026: „Celou
 * oblast (Recommended)“) a jaká dohoda o samostatnosti tím vznikne. Povolení je dohoda jako každá jiná (zakladatel
 * 5. 12. 2026: „vse je dohoda my jen dodame defaulty“): zapíše ho {@see AgreeRule}, uživatel ho vidí mezi dohodami a může
 * ho zrušit. Karty se ptají jen tady, druh dohody ani její rozsahy neznají. Čte ve firmě z kontextu volajícího.
 */
interface AreaGrants
{
    /** Jen u zákazníka karty. */
    public const string CUSTOMER = 'customer';

    /** U všech zákazníků firmy. */
    public const string EVERYONE = 'everyone';

    /**
     * Pro koho by povolení oblasti `$area` z karty zákazníka `$personId` něco změnilo: {@see self::CUSTOMER},
     * {@see self::EVERYONE}. Nic u oblasti, jejíž dohodu musí podepsat zařízení (peníze), u oblasti, která úkon nemá, když
     * už povolená je, a když by se Bára u toho zákazníka ptala dál („mluvím jen já“, „zeptej se“ v tématu zprávy
     * `$topic`). „Zeptej se“ domluvené jen pro toho zákazníka, jeho roli nebo skupinu povolení pro všechny nezmění.
     *
     * @return list<string>
     */
    public function offered(string $area, ?string $personId, ?string $topic = null): array;

    /**
     * Dohoda, která oblast `$area` povolí pro `$for` („jednej sama a dej vědět“), s odkazem na kartu `$proposalId`; dohodu
     * o téže oblasti na stejném rozsahu nahradí. Jen pro to, co vrátilo {@see self::offered()}.
     */
    public function agreement(string $area, string $for, ?string $personId, string $proposalId): AgreeRule;
}
