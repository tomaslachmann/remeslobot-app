<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\Outbound\Links\MessageLinkRef;
use App\Domain\Rooms\Outbound\Links\MessageLinks;
use App\Domain\Rooms\Outbound\Windows\Company\CompanyWindow;
use Carbon\CarbonImmutable;

/**
 * Text parťáka zákazníkovi po kontrole (invariant §1.3): text napsal model, fráze tvrzení doplnil kód a kontrolní
 * volání v něm nenašlo nic bez opory. Skládá ho jen nástroj, který text takhle ověřil (`reply_customer`; hlídá
 * architektonický test), jiný volný text parťáka ven nejde. Odpověď v rozhovoru je výchozí; text, kterým se parťák
 * ozývá sám od sebe (myšlení, #1281), je {@see initiated()}. Odpověď s tvrzením, jehož fráze je zástupné místo odkazu
 * (odkaz na přijetí nabídky, #1965), nese i odkaz; adresu složí až odeslání kanálem.
 */
final readonly class CheckedReply implements OutboundContent
{
    /**
     * @param  list<array<string, mixed>>  $claims  tvrzení odpovědi, jak je poslal model; zůstanou u ní, ať je kdo odešle zná
     * @param  string|null  $topic  oblast zahajovaného textu, kterou označila Bára (dohoda „nikdy nezahajuj“, #260)
     * @param  string|null  $via  kanál na přání zákazníka (#1593), jen z nabídky kanálů; `null` = výchozí pravidlo kanálu
     * @param  MessageLinkRef|null  $link  odkaz, jehož zástupné místo text nese právě jednou (#1965)
     * @param  string|null  $replyTo  zpráva kontaktní osoby, které zahajovaný text patří místo člověka místnosti (#137, `ContactThread`)
     * @param  string|null  $resendOf  nedoručená zpráva, kterou tahle posílá znovu jinudy (#2064); podruhé ji zařazení nepustí
     */
    public function __construct(private string $text, public array $claims = [], private bool $answering = true, private ?string $topic = null, public ?string $via = null, private ?MessageLinkRef $link = null, public ?string $replyTo = null, private ?string $resendOf = null) {}

    /**
     * Totéž jako zpráva, kterou parťák zahajuje sám (#1281): není odpovědí tahu v rozhovoru, takže po hovoru jde psaně
     * jako každá zahajovaná zpráva (`CustomerOutbox::send()`).
     */
    public function initiated(): self
    {
        return new self($this->text, $this->claims, false, $this->topic, $this->via, $this->link, $this->replyTo, $this->resendOf);
    }

    /** Zástupné místo odkazu jen s odkazem a právě jednou ({@see MessageLinks::checked()}), jinak `unrenderable_reply`. */
    public function text(AssistantPersona $persona, ?string $recipientId = null): string
    {
        return app(MessageLinks::class)->checked($this->text, $this->link);
    }

    /** V režimu „mluvím jen já“ smí jen šablona předání a to, co řemeslník sám schválil (návrh §1.3). */
    public function allowedWhenSilent(): bool
    {
        return false;
    }

    /** Zahajovaný text Báry ({@see initiated()}), i na pokyn řemeslníka; odpověď v rozhovoru ne. */
    public function heldAsAssistant(): bool
    {
        return ! $this->partOfConversation();
    }

    /** Odpověď tahu v rozhovoru, stejně jako šablona předání; zahajovaná zpráva ne. */
    public function partOfConversation(): bool
    {
        return $this->answering;
    }

    public function author(): AuthorKind
    {
        return AuthorKind::Assistant;
    }

    public function sendWindow(): string
    {
        return CompanyWindow::NAME;
    }

    public function validUntil(): ?CarbonImmutable
    {
        return null;
    }

    /**
     * Text není ze šablony ani z návrhu: odkud je, říká krok tahu pod klíčem zprávy. Tvrzení zůstanou u zprávy (#793),
     * oblast, kterou Bára označila (#260), taky, odkaz z tvrzení (#1965) a zpráva, kterou posílá znovu (#2064).
     */
    public function references(): array
    {
        return [...($this->claims === [] ? [] : ['claims' => $this->claims]), ...($this->topic === null ? [] : ['topic' => $this->topic]), ...($this->link === null ? [] : ['link' => $this->link]), ...($this->resendOf === null ? [] : ['resend_of' => $this->resendOf])];
    }
}
