<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Actions\Rejection;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\Outbound\Links\MessageLinkRef;
use App\Domain\Rooms\Outbound\Windows\MessageWindow;
use Carbon\CarbonImmutable;

/**
 * Obsah odchozí zprávy: od parťáka šablona z kódu vykreslená registrem ({@see Templates\RenderedTemplate}), odpověď schválená
 * řemeslníkem ({@see ApprovedReply}), nebo odpověď po kontrole ({@see CheckedReply}); volný text
 * parťáka bez kontroly ne (invariant §1.3). Bez kontroly jde jen text, který řemeslník napsal sám
 * ({@see Tradesman\TradesmanText}, #180).
 * Odchozí zprávy se podle druhu obsahu nevětví, jen se ho ptají.
 */
interface OutboundContent
{
    /**
     * Text zprávy bez oznámení AI. `$recipientId` je člověk, kterému zpráva jde (`null` = neznámý, třeba skryté číslo):
     * záleží na něm jen znění šablony (#56), ostatní obsahy text nemění.
     *
     * @throws Rejection `unrenderable_reply`, když obsah nejde složit
     */
    public function text(AssistantPersona $persona, ?string $recipientId = null): string;

    /**
     * Smí zpráva odejít zákazníkovi v režimu „mluvím jen já“ (návrh §1.3)? Jen šablona
     * předání a to, co řemeslník sám schválil.
     */
    public function allowedWhenSilent(): bool;

    /**
     * Drží se zpráva podle pravidel Báry (#2064)? Vlastnost obsahu, ne původ: Bářin zahajovaný text nebo šablona, i na
     * pokyn řemeslníka a i schválená na kartě. Zákaz kontaktu, dohoda „nikdy nezahajuj“ a „mluvím jen já“ ji pak drží
     * jako zprávu s původem `assistant` až do odeslání ({@see CustomerStop::rulesOrigin()}); tiché hodiny, strop
     * a pozdrav se dál řídí skutečným původem (`initiated_by`), který se tím nemění. Odpověď zákazníkovi a text
     * řemeslníka ne.
     */
    public function heldAsAssistant(): bool;

    /**
     * Je zpráva odpověď parťáka přímo v rozhovoru (šablona tahu, odpověď po kontrole)? V hovoru ji neposílá hranice
     * psaně, řekne ji modul hovoru (#45). Psaná odpověď, kterou schválil řemeslník, ne.
     */
    public function partOfConversation(): bool;

    /**
     * Za koho zpráva mluví (CONTEXT: Zpráva): parťák, nebo řemeslník osobně. Oznámení AI
     * dostane jen zpráva parťáka (ADR 0033).
     */
    public function author(): AuthorKind;

    /** Okno zahajovaných zpráv pro tento obsah (jméno modulu {@see MessageWindow}). */
    public function sendWindow(): string;

    /**
     * Platí do: obsah, který po této chvíli nedává smysl (připomínka nabídky po lhůtě), se
     * neodešle; když nemůže odejít dřív, převzetí ho stáhne bez otázky. `null` = platí stále.
     */
    public function validUntil(): ?CarbonImmutable;

    /**
     * Odkud obsah je, v datech zprávy: šablona (`template`), návrh a kdo ho schválil
     * (`proposal_id`, `approved_by`), kdo ji napsal (`author_user_id`, řemeslník sám), nebo nic (text z tahu pod klíčem zprávy).
     * Odpověď parťáka nese i svá tvrzení (`claims`, #793): podle nich kód pozná, co zákazník slyšel.
     *
     * Vlastní text zahajovaný parťákem nese oblast, kterou označila Bára (`topic`, #260). Šablona s odkazem nese odkaz
     * (`link`, #277): text má jen jeho zástupné místo. Nedoručená zpráva poslaná znovu jinudy nese ID té původní (`resend_of`, #2064).
     *
     * @return array{template?: string, proposal_id?: string, approved_by?: string, author_user_id?: string, claims?: list<array<string, mixed>>, topic?: string, link?: MessageLinkRef, resend_of?: string}
     */
    public function references(): array;
}
