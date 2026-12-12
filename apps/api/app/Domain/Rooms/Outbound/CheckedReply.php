<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\Outbound\Windows\Company\CompanyWindow;
use Carbon\CarbonImmutable;

/**
 * Text parťáka zákazníkovi po kontrole (invariant §1.3): text napsal model, fráze tvrzení doplnil kód a kontrolní
 * volání v něm nenašlo nic bez opory. Skládá ho jen nástroj, který text takhle ověřil (`reply_customer`; hlídá
 * architektonický test), jiný volný text parťáka ven nejde. Odpověď v rozhovoru je výchozí; text, kterým se parťák
 * ozývá sám od sebe (myšlení, #1281), je {@see initiated()}.
 */
final readonly class CheckedReply implements OutboundContent
{
    /**
     * @param  list<array<string, mixed>>  $claims  tvrzení odpovědi, jak je poslal model; zůstanou u ní, ať je kdo odešle zná
     * @param  string|null  $topic  oblast zahajovaného textu, kterou označila Bára (dohoda „nikdy nezahajuj“, #260)
     * @param  string|null  $via  kanál na přání zákazníka (#1593), jen z nabídky kanálů; `null` = výchozí pravidlo kanálu
     */
    public function __construct(private string $text, public array $claims = [], private bool $answering = true, private ?string $topic = null, public ?string $via = null) {}

    /**
     * Totéž jako zpráva, kterou parťák zahajuje sám (#1281): není odpovědí tahu v rozhovoru, takže po hovoru jde psaně
     * jako každá zahajovaná zpráva (`CustomerOutbox::send()`).
     */
    public function initiated(): self
    {
        return new self($this->text, $this->claims, false, $this->topic, $this->via);
    }

    public function text(AssistantPersona $persona): string
    {
        return $this->text;
    }

    /** V režimu „mluvím jen já“ smí jen šablona předání a to, co řemeslník sám schválil (návrh §1.3). */
    public function allowedWhenSilent(): bool
    {
        return false;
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
     * oblast, kterou Bára označila (#260), taky.
     */
    public function references(): array
    {
        return [...($this->claims === [] ? [] : ['claims' => $this->claims]), ...($this->topic === null ? [] : ['topic' => $this->topic])];
    }
}
