<?php

namespace App\Domain\Assistant\Replies;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\People\Names\NameCase;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\TemplateAreas\MessageReceipts\MessageReceiptsArea;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\Outbound\Templates\TemplateClaims;

/**
 * Potvrzení příjmu (CONTEXT: Úsporný režim, Šablona zprávy, #1121): v úsporném režimu a nad tvrdým stropem útraty
 * parťák zákazníkovi jen potvrdí, že zprávu má a předá ji (pojistka tahu `reduced_mode`). Zakladatel 16. 11. 2026,
 * doslova: „Děkuji za zprávu, předám ji řemeslníkovi a ozve se vám, jakmile to půjde.“ (řemeslník jménem, když
 * ho známe). Jméno zastupovaného ve 3. pádě nese persona ({@see AssistantPersona::principal()}, #1061); dokud
 * ho nezná, je to „řemeslníkovi“. Věta je v rodě parťáka i zastupovaného neutrální. Žádné tvrzení nevyžaduje.
 */
final readonly class ReceiptConfirmationTemplate extends MessageTemplate
{
    public const string NAME = 'receipt_confirmation';

    public function name(): string
    {
        return self::NAME;
    }

    /**
     * Jestli potvrzení z myšlení odejde, nebo se Bára nejdřív zeptá kartou, řídí dohoda o potvrzení přijetí (zakladatel
     * 25. 12. 2026: „vsechny akce jsou rizene dohodou“, #56). Úsporný režim a tvrdý strop ho posílají místo odpovědi, dohody
     * se neptají.
     */
    public function area(): string
    {
        return MessageReceiptsArea::class;
    }

    public function text(TemplateClaims $claims, AssistantPersona $persona): string
    {
        return 'Děkuji za zprávu, předám ji '.$persona->principal()->in(NameCase::Dative).' a ozve se vám, jakmile to půjde.';
    }

    /**
     * Jako šablona předání smí ven i v režimu „mluvím jen já“: jen předává, nic za řemeslníka nevyřizuje ani
     * neslibuje kromě toho, že se ozve (návrh §1.3). Jinak by zákazník v úsporném režimu nedostal nic.
     */
    public function allowedWhenSilent(): bool
    {
        return true;
    }

    /**
     * Slibuje, že se řemeslník ozve, stejně jako šablona předání: dokud odpověď nepřijde a karta řemeslníkovi čeká,
     * zákazník slib podruhé nedostane (zakladatel 20. 11. 2026: „Ticho je OK“; #227).
     */
    public function repeatsWhileAwaitingAnswer(): bool
    {
        return false;
    }

    /**
     * Potvrzení posílá tah jako svou odpověď, ale odpovědí není: zákazník čeká dál, stejně jako po šabloně předání
     * (#529). Proto původ `handoff` a zprávy zákazníka nekryje.
     */
    public function turnOrigin(): InitiatedBy
    {
        return InitiatedBy::Handoff;
    }
}
