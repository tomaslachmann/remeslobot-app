<?php

namespace App\Domain\Proposals\FollowUps;

use App\Domain\Actions\ActionContext;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalsServiceProvider;
use App\Support\Registry\Named;
use DateInterval;

/**
 * Navazující krok nad návrhem, na který nikdo neodpověděl (připomenutí, nabídka zrušení).
 * Každý je modul v podsložce `FollowUps/<Krok>` registrovaný pod
 * {@see ProposalsServiceProvider::FOLLOW_UPS}; druh návrhu ho vybere jménem. Krok nikdy
 * nerozhoduje za řemeslníka: mlčení neznamená souhlas.
 */
interface FollowUp extends Named
{
    /** Za jak dlouho od vzniku návrhu bez odpovědi přijde na řadu. */
    public function delay(): DateInterval;

    /**
     * Provede krok nad čekajícím návrhem v akci jádra (zapíše změnu a svou událost). Jádro
     * pak krok odplánuje a posune verzi návrhu; každý krok proběhne nejvýš jednou.
     */
    public function apply(ActionContext $context, Proposal $proposal): void;
}
