<?php

namespace App\Domain\Rooms\Outbound\Templates;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Links\MessageLink;
use App\Domain\Rooms\Outbound\Links\MessageLinks;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateArea;
use App\Domain\Rooms\Outbound\TemplateWordings\TemplateWordings;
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

    /**
     * Druh odkazu, který šablona nese ({@see MessageLink}, #277), nebo `null`, když žádný. Šablona s odkazem píše do textu
     * jen zástupné místo modulu odkazu; adresu dosadí až odeslání ({@see MessageLinks::expand()}), uložený text ji nenese.
     */
    public function link(): ?string
    {
        return null;
    }

    /** Text zprávy bez oznámení AI a bez pozdravu: obojí přidá až převzetí k odeslání (ADR 0033, #720). */
    abstract public function text(TemplateClaims $claims, AssistantPersona $persona): string;

    /**
     * Výchozí znění se zástupnými místy `{jméno}`, když šablona připouští znění schválené firmou (tón, #56;
     * {@see TemplateWordings}); `null` = text je jen z kódu. Šablona se vzorem skládá i svůj {@see text()} z něj
     * ({@see fill()}), ať výchozí a schválené znění dosazují tytéž hodnoty.
     */
    public function pattern(): ?string
    {
        return null;
    }

    /**
     * Hodnoty zástupných míst vzoru z tvrzení, klíč je jméno místa bez závorek. Hodnota je hotový kus textu od kódu
     * (částka, datum, i celá vedlejší věta, která někdy chybí); znění firmy ji jen obklopí slovy.
     *
     * @return array<string, string>
     */
    public function slots(TemplateClaims $claims, AssistantPersona $persona): array
    {
        return [];
    }

    /**
     * Ukázkové hodnoty zástupných míst pro kartu se zněním: řemeslník vidí znění jako hotovou zprávu, ne se
     * zástupnými místy. Klíče jako {@see slots()}.
     *
     * @return array<string, string>
     */
    public function samples(): array
    {
        return [];
    }

    /**
     * Znění `$wording` s dosazenými hodnotami zástupných míst.
     *
     * @param  array<string, string>  $slots
     */
    final public static function fill(string $wording, array $slots): string
    {
        return strtr($wording, array_combine(array_map(fn (string $name): string => '{'.$name.'}', array_keys($slots)), array_values($slots)));
    }

    /**
     * Oblast samostatnosti slibující šablony ({@see TemplateArea}), `null` = neutrální šablona (CONTEXT: Šablona zprávy;
     * #227). Neutrální šablona nic nového neslibuje (zakladatel 5. 11. 2026: „Neutrální šablony sama (Recommended)“):
     * připomenutí domluveného termínu, zpráva o přijetí, že se řemeslník ozve, a omluva se dvěma volnými časy (nabídka
     * není domluva). Slibující (nový nebo potvrzený termín, „ozvu se do …“, upomínka) jde z myšlení podle samostatnosti
     * své oblasti: brána ji rozhodne třídou rizika oblasti (nástroj `send_customer_template`, #227).
     *
     * Zařazení nese modul, ne text ani model (ADR 0041, zakladatel 5. 11. 2026: „Zařazení se proto bere z modulu
     * šablony“): model vybírá jen `template_id`. Výchozí hodnota není: každá šablona zařazení říká výslovně, i neutrální
     * (`null`), ať šablona, která ho zapomněla, neodejde pod povolením cizí oblasti (review #1278 S1, #1613).
     *
     * @return class-string<TemplateArea>|null
     */
    abstract public function area(): ?string;

    /**
     * Oblast, které se zpráva týká, pro dohodu „nikdy nezahajuj“ s oblastí (#260; zakladatel 22. 11. 2026: zákazy
     * různých oblastí vedle sebe). Jiná otázka než {@see area()}: ta říká, co šablona slibuje a jestli na ni brána
     * potřebuje povolení, takže neutrální šablona ji nemá (zakladatel 5. 11. 2026: „Neutrální šablony sama
     * (Recommended)“), ale o něčem je i ona: připomenutí domluveného termínu je o termínech. Výchozí je oblast slibu;
     * šablona bez oblasti i bez tématu (`null`) se počítá za neznámou oblast a drží ji každý zákaz (orchestrátor
     * 22. 11. 2026: „Při pochybnosti se zpráva zastaví“).
     *
     * @return class-string<TemplateArea>|null
     */
    public function topic(): ?string
    {
        return $this->area();
    }

    /**
     * Co zpráva je, pro oznámení řemeslníkovi o šabloně, kterou Bára zahájila sama (#56; zakladatel 17. 12. 2026: „Jméno
     * a co udělala (Doporučeno)“): krátké pojmenování ve 4. pádě bez rodu („připomenutí nabídky“). Výchozí obecné
     * „zprávu“; šablona, která chce oznámení věcnější, ho řekne sama.
     */
    public function noticeLabel(): string
    {
        return 'zprávu';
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

    /**
     * Tvrzení, která zpráva nese v řádku (`room_messages.claims`), ať je přeověření před odesláním čte z téže zprávy,
     * ne z nového výpočtu (review #1349 L2). Výchozí žádná: text stačí.
     *
     * @return list<array<string, mixed>>
     */
    public function recorded(TemplateClaims $claims): array
    {
        return [];
    }
}
