<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims;

use App\Domain\Actions\Risk\RiskClass;
use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\Gate\Claims\ClaimsStep;
use App\Domain\Assistant\Script\ScriptContent;
use App\Support\Registry\Named;

/**
 * Druh tvrzení v `reply_customer` (CONTEXT: Tvrzení, návrh §2.2). Modul v podsložce
 * `Claims/<Druh>` registrovaný pod {@see AssistantServiceProvider::CLAIM_KINDS}; jméno je hodnota
 * pole `kind`. Nový druh je nový modul a registrace, nástroj ani brána se podle druhu nevětví.
 */
interface ClaimKind extends Named
{
    /**
     * Strict schéma druhu; `kind` má jako jedinou hodnotu jméno modulu. U zákaznického
     * `SingleIdClaim` z něj registr převezme popisy do společné větve pro model.
     *
     * @return array<string, mixed>
     */
    public function schema(): array;

    /**
     * O co se tvrzení opírá: rozepsaný obsah, který dostane kontrolní volání. `null` = tvrzení nemá
     * oporu a odpověď s ním neprojde. Běží v `CompanyContext::run()` firmy tahu, takže druh smí číst
     * i data firmy mimo scénář (#624); firma je vždy z tahu, nikdy z tvrzení modelu.
     *
     * @param  array<string, mixed>  $claim  tvrzení v interním tvaru, s klíči tohoto modulu
     * @return array<string, mixed>|null
     */
    public function support(array $claim, ScriptContent $script): ?array;

    /**
     * Fráze, kterou kód dosadí za `{claim:n}`, i s předložkou (částky a časy skládá kód). `null` =
     * tvrzení frázi nemá: je jen opora pro kontrolu a Bára to řekne vlastními slovy.
     *
     * @param  array<string, mixed>  $claim  tvrzení, kterému {@see support()} dalo oporu
     */
    public function phrase(array $claim, ScriptContent $script): ?string;

    /**
     * Typ, na kterém druh deklaruje třídu rizika ({@see RiskClass}, statická značka, argument modelu
     * ji neobejde). Podle ní krok brány ({@see ClaimsStep}) rozhodne, jestli odpověď s tvrzením odejde
     * sama, se zprávou řemeslníkovi, nebo jde na návrh.
     *
     * @return class-string
     */
    public function riskType(): string;

    /**
     * Skončí tah hned, když tvrzení nemá oporu ({@see support()} vrátí `null`)? `true` = odpověď
     * neodejde, další pokus není a tah skončí zálohou předání (zákazník šablonu, řemeslník otázku);
     * `false` = model dostane chybu a další pokus: je to chyba kontraktu, která poslední pokus nespotřebuje;
     * věcné nálezy kontroly nejvýš dva, neúspěšná volání celkem nejvýš tři (kanál `CustomerReplyChannel`, #854).
     */
    public function endsTurnWithoutSupport(): bool;
}
