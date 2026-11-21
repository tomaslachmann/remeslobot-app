<?php

namespace App\Domain\Rooms\Outbound\Templates;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Windows\Company\CompanyWindow;
use App\Domain\Rooms\RoomsServiceProvider;
use App\Support\Registry\Named;
use Carbon\CarbonImmutable;

/**
 * Šablona zprávy (CONTEXT: Šablona zprávy): text zákazníkovi, který napsal kód, ne model
 * (invariant odchozí zprávy, návrh §1.3, ADR 0041). Modul registru {@see MessageTemplates} pod
 * tagem {@see RoomsServiceProvider::TEMPLATES}, ve složce domény, které patří. Je bezstavový:
 * pevný text a hodnoty jen z tvrzení, která vyžaduje ({@see requires()}). Jméno je stálé id
 * šablony v datech odchozí zprávy (`room_messages.template`).
 *
 * Zákazníkovi jde šablona jen vykreslená registrem ({@see RenderedTemplate}); samotný modul
 * obsahem odchozí zprávy není.
 */
abstract readonly class MessageTemplate implements Named
{
    /**
     * Typy tvrzení, ze kterých šablona skládá text; jiná nedostane a žádné nesmí chybět.
     *
     * @return list<class-string<TemplateClaim>>
     */
    public function requires(): array
    {
        return [];
    }

    /** Text zprávy bez oznámení AI a bez pozdravu: obojí přidá až převzetí k odeslání (ADR 0033, #720). */
    abstract public function text(TemplateClaims $claims, AssistantPersona $persona): string;

    /**
     * Neutrální šablona nic nového neslibuje (CONTEXT: Šablona zprávy; #227, zakladatel 5. 11. 2026: „Neutrální šablony
     * sama (Recommended)“): připomenutí domluveného termínu, zpráva o přijetí, že se řemeslník ozve, a omluva se dvěma
     * volnými časy (nabídka není domluva). Z myšlení smí bez ptaní jen neutrální šablona, kterou myšlení nabízí (#227);
     * slibující (nový nebo přeložený termín, jiný slib) z myšlení zatím neodejde vůbec, cestu přes potvrzení
     * řemeslníka podle samostatnosti oblasti přidá #227 část 2.
     *
     * Zařazení nese modul, ne text ani model (ADR 0041): model vybírá jen `template_id`, zařazení bere kód odsud.
     * Výchozí je slibující, takže nový modul, který zařazení neřekne, bez ptaní neodejde.
     */
    public function neutral(): bool
    {
        return false;
    }

    /** Šablona mluví za řemeslníka; v režimu „mluvím jen já“ smí jen ta, která předává. */
    public function allowedWhenSilent(): bool
    {
        return false;
    }

    /**
     * Šablona, kterou tah posílá jako svou odpověď ({@see turnOrigin()}), je odpověď v rozhovoru: na hovor ji Bára
     * řekne v hovoru (#45). Jiná (urgence Hlídače, zpráva na pokyn řemeslníka) v rozhovoru neodpovídá a po hovoru
     * jde psaně (review #186, kolo 2, S2). Odvozeno z původu, ať šablona tahu nemůže říct jen jedno z obojího.
     */
    public function partOfConversation(): bool
    {
        return $this->turnOrigin() !== null;
    }

    /**
     * Původ, se kterým šablonu posílá tah zákazníkovi jako svou odpověď (místo odpovědi po kontrole), nebo
     * `null`, když ji tah neposílá (připomínka, potvrzení termínu: původ určí jejich odesílatel). Šablona, kterou
     * tah posílá, ho musí říct sama, ať se nová šablona tiše nezapočítá jako odpověď (#529).
     */
    public function turnOrigin(): ?InitiatedBy
    {
        return null;
    }

    /**
     * Smí šablona tahu odejít znovu, i když zákazník od její poslední zprávy pořád čeká na odpověď? Výchozí ano;
     * šablona, která slibuje, že se ozve někdo jiný, ne: slib platí, dokud odpověď nepřijde (#1182).
     */
    public function repeatsWhileAwaitingAnswer(): bool
    {
        return true;
    }

    /** Výchozí šablona se drží okna firmy. */
    public function sendWindow(): string
    {
        return CompanyWindow::NAME;
    }

    /** Do kdy zpráva s těmito tvrzeními dává smysl; `null` = platí stále. */
    public function validUntil(TemplateClaims $claims): ?CarbonImmutable
    {
        return null;
    }
}
