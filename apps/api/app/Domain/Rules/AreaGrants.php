<?php

namespace App\Domain\Rules;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Targets\EntityRef;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\Authorization\Act;

/**
 * „Příště se neptat“ z karty návrhu (#488, story #194): pro koho jde povolit celou oblast (zakladatel 5. 11. 2026: „Celou
 * oblast (Recommended)“) a jaká dohoda o samostatnosti tím vznikne. Povolení je dohoda jako každá jiná (zakladatel
 * 5. 12. 2026: „vse je dohoda my jen dodame defaulty“): zapíše ho {@see AgreeRule}, uživatel ho vidí mezi dohodami a může
 * ho zrušit. Karty se ptají jen tady, druh dohody ani její rozsahy neznají. Čte ve firmě z kontextu volajícího.
 */
interface AreaGrants
{
    /** Jen u entity, které se karta týká (zákazník karty). */
    public const string CUSTOMER = 'customer';

    /** U všech zákazníků firmy. */
    public const string EVERYONE = 'everyone';

    /**
     * Pro koho by povolení oblasti `$area` z karty, která se týká `$entity` (zákazník karty), něco změnilo: {@see self::CUSTOMER},
     * {@see self::EVERYONE}. Nic u oblasti, jejíž dohodu musí podepsat zařízení (peníze), u oblasti, která úkon nemá, když
     * už povolená je, u zákazníka „mluvím jen já“, a když se Bára o tématu zprávy `$topic` ptá podle dohody, kterou
     * povolení `$area` nepřevezme (o jiné nebo užší oblasti, u tématu mimo `$area` i „ve všem“). „Zeptej se“ domluvené jen pro toho zákazníka, jeho roli nebo skupinu povolení pro všechny nezmění.
     *
     * @return list<string>
     */
    public function offered(string $area, ?EntityRef $entity, ?string $topic = null): array;

    /**
     * Platí už povolení oblasti `$area` pro `$for`? Povolení firmy platí i u zákazníka, dokud u něj není domluveno jinak.
     */
    public function holds(string $area, string $for, ?EntityRef $entity): bool;

    /**
     * Zamkne dohody o samostatnosti na rozsahu `$for` do konce transakce: dvě karty potvrzené zároveň s týmž povolením
     * jdou za sebou a druhá první dohodu uvidí. Volá se před {@see self::holds()} a {@see self::agreement()}.
     */
    public function lock(ActionContext $context, string $for, ?EntityRef $entity): void;

    /**
     * Dohoda, která oblast `$area` povolí pro `$for` („jednej sama“), s odkazem na kartu `$proposalId`; dohodu
     * o téže oblasti na stejném rozsahu nahradí. `$settles` je verze, kvůli jejímuž
     * střetu s povolením karta vznikla: řemeslník tu říká „jednej sama“ ({@see RuleInEffect::settledWith()}). Co takhle řekl
     * u nahrazované dohody, platí dál, slova se nemění. Dohody, které povolení ukončí, karta řekne dřív, než řemeslník povolí
     * (zakladatel 25. 12. 2026: „Nechat, karta řekne, co končí (Doporučeno)“). `null`, když dohodu zapsat nejde.
     */
    public function agreement(string $area, string $for, ?EntityRef $entity, string $proposalId, ?string $settles = null): ?ProposedGrant;

    /**
     * Pustily by dohody každý z úkonů `$acts` bez ptaní, kdyby platilo i povolení `$grant`? Ne u dohody, kterou musí podepsat
     * zařízení. Karta nabídne jen povolení, po kterém by se Bára na tentýž úkon opravdu neptala. Nic se nezapíše.
     *
     * @param  list<Act>  $acts
     */
    public function lets(ProposedGrant $grant, array $acts): bool;
}
