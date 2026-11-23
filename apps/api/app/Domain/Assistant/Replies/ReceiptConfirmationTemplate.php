<?php

namespace App\Domain\Assistant\Replies;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\People\Names\NameCase;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\TemplateAreas\Messages\MessagesArea;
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

    /** Zpráva o přijetí, že se řemeslník ozve: nic nového neslibuje, je neutrální (#227). */
    public function area(): ?string
    {
        return null;
    }

    /** Je o zprávě zákazníka, ne o termínu ani penězích: drží ji zákaz zahajovat ostatní zprávy (#260). */
    public function topic(): string
    {
        return MessagesArea::class;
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
