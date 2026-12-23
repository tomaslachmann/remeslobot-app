<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Actions\Rejection;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\Outbound\Links\MessageLinkRef;
use App\Domain\Rooms\Outbound\Links\MessageLinks;
use App\Domain\Rooms\Outbound\Origins\MessageOrigin;
use App\Domain\Rooms\Outbound\Windows\Company\CompanyWindow;
use App\Support\Json\JsonObjects;
use Carbon\CarbonImmutable;

/**
 * Odpověď zákazníkovi, kterou schválil řemeslník návrhem (#31). Na text ji rozloží odchozí zprávy
 * při zařazení, takže řemeslník v okně na vrácení vidí přesně to, co odejde.
 *
 * Text je pole `text` beze změny: u odpovědi s tvrzeními (karta z `reply_customer`, #630) je to text
 * s doplněnými frázemi, u zprávy ze šablony z myšlení (#227) vykreslená šablona, vždy jak ji řemeslník na kartě
 * viděl; tvrzení ověří odložený příkaz při schválení znovu proti aktuálnímu scénáři dřív, než odpověď předá
 * (`CustomerReplyCommand`). Prázdný text odmítne (`unrenderable_reply`), stejně jako zástupné místo odkazu bez odkazu,
 * který karta nese (`link`, odkaz na přijetí nabídky z tvrzení, #1965), nebo víc než jednou ({@see MessageLinks::checked()}).
 */
final readonly class ApprovedReply implements OutboundContent
{
    /** Okno zpráv schválené odpovědi: okno firmy; podle něj čeká i volba „Ráno v …“ u karty (#465). */
    public const string WINDOW = CompanyWindow::NAME;

    /**
     * @param  array<string, mixed>  $reply  odpověď v tvaru `reply_customer`, beze změny
     */
    public function __construct(
        public string $proposalId,
        public array $reply,
        public string $approvedBy,
        /** Diktát řemeslníka, který schválil ({@see MessageOrigin::writtenByTradesman()}): jeho zpráva, ne zpráva parťáka (#1211). */
        public bool $writtenByTradesman = false,
        /** Do kdy zpráva dává smysl (lhůta šablony z myšlení, #227); `null` = platí stále. */
        public ?CarbonImmutable $validUntil = null,
        /** Vlastní text Báry ke schválení (`own_text`, #2072): pravidla zákazníka ho drží až do odeslání (#2064). */
        public bool $heldAsAssistant = false,
        /** Zákazy řemeslníka u téhle zprávy pustilo jeho „ano“ ({@see CustomerStop}, #2064); zákaz kontaktu ji drží dál. */
        public bool $releasedByTradesman = false,
    ) {}

    public function text(AssistantPersona $persona, ?string $recipientId = null): string
    {
        $text = $this->reply['text'] ?? null;

        if (! is_string($text) || trim($text) === '') {
            throw new Rejection('unrenderable_reply', 'Odpověď nemá text.');
        }

        return app(MessageLinks::class)->checked($text, $this->link());
    }

    /**
     * Odpověď schválil řemeslník sám, takže smí odejít i v režimu „mluvím jen já“. Vlastní text Báry ne: „mluvím jen já“ ho
     * zastaví i po schválení (zakladatel 17. 12. 2026: zákaz se ruší změnou pravidla, ne schválením karty); výjimkou je
     * jedna zpráva o zrušeném termínu, na kterou se ho Bára i přes zákaz výslovně zeptala (zakladatel 22. 12. 2026).
     */
    public function allowedWhenSilent(): bool
    {
        return ! $this->heldAsAssistant || $this->releasedByTradesman;
    }

    public function heldAsAssistant(): bool
    {
        return $this->heldAsAssistant;
    }

    /** Schválená odpověď je psaná zpráva, i na vzkaz z hovoru (ADR 0036). */
    public function partOfConversation(): bool
    {
        return false;
    }

    /** Odpověď složil parťák a řemeslník ji schválil; diktát řemeslníka je jeho zpráva. */
    public function author(): AuthorKind
    {
        return $this->writtenByTradesman ? AuthorKind::Tradesman : AuthorKind::Assistant;
    }

    public function sendWindow(): string
    {
        return self::WINDOW;
    }

    public function validUntil(): ?CarbonImmutable
    {
        return $this->validUntil;
    }

    public function references(): array
    {
        // U diktátu je autorem ten, kdo zprávu schválil; je to tentýž člen, který ji nadiktoval (#1211).
        return [
            'proposal_id' => $this->proposalId,
            'approved_by' => $this->approvedBy,
            ...($this->writtenByTradesman ? ['author_user_id' => $this->approvedBy] : []),
            ...$this->claims(),
            ...$this->template(),
            ...($this->link() === null ? [] : ['link' => $this->link()]),
        ];
    }

    /** Odkaz, který karta s odpovědí nese (`link`, #1965); bez něj `null`. */
    private function link(): ?MessageLinkRef
    {
        $link = $this->reply['link'] ?? null;

        return is_array($link) && is_string($link['kind'] ?? null) && is_string($link['ref'] ?? null) ? new MessageLinkRef($link['kind'], $link['ref']) : null;
    }

    /**
     * Tvrzení odpovědi z karty (#630), jak je řemeslník schválil, zůstanou u zprávy (#793); bez nich nic.
     *
     * @return array{claims?: list<array<string, mixed>>}
     */
    private function claims(): array
    {
        $claims = JsonObjects::listed($this->reply['claims'] ?? null);

        return $claims === [] ? [] : ['claims' => $claims];
    }

    /**
     * Šablona, ze které odpověď vznikla (karta se šablonou z myšlení, #227), zůstane u zprávy jako u každé šablony:
     * pojistky šablon (stejná šablona jednou za den, už poslaná šablona k téže zprávě) ji tak vidí. Bez ní nic.
     * Karta se šablonou nese vždy text z kódu (vykreslenou šablonu, upravit jde jen řádky faktury): převzetí podle
     * `template !== null` lepí pozdrav jen před text z kódu (`ClaimMessage`, #2033). Kdyby text karty se šablonou šel
     * upravit, musí to rozlišení dostat vlastní znak, jinak vznikne dvojí pozdrav.
     *
     * @return array{template?: string}
     */
    private function template(): array
    {
        $template = $this->reply['template'] ?? null;

        return is_string($template) ? ['template' => $template] : [];
    }
}
