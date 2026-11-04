<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Actions\Rejection;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\Outbound\Windows\Company\CompanyWindow;
use Carbon\CarbonImmutable;

/**
 * Odpověď zákazníkovi v tvaru `reply_customer` (tvrzení, #104), kterou schválil řemeslník
 * návrhem (#31). Na text ji rozloží odchozí zprávy při zařazení, takže řemeslník v okně na
 * vrácení vidí přesně to, co odejde.
 *
 * Do #104 (tvrzení a jejich fráze) umí jen odpověď bez tvrzení: pole `text` beze změny.
 * Odpověď s tvrzeními zatím odmítne (`unrenderable_reply`), aby zákazník nedostal zástupná
 * místa `{claim:n}` (moje rozhodnutí, implementace #36).
 */
final readonly class ApprovedReply implements OutboundContent
{
    /**
     * @param  array<string, mixed>  $reply  odpověď v tvaru `reply_customer`, beze změny
     */
    public function __construct(
        public string $proposalId,
        public array $reply,
        public string $approvedBy,
    ) {}

    public function text(AssistantPersona $persona): string
    {
        $text = $this->reply['text'] ?? null;

        if (! is_string($text) || trim($text) === '' || ($this->reply['claims'] ?? []) !== []) {
            throw new Rejection('unrenderable_reply', 'Odpověď s tvrzeními zatím nejde složit do textu (#104).');
        }

        return $text;
    }

    /** Odpověď schválil řemeslník sám, takže smí odejít i v režimu „mluvím jen já“. */
    public function allowedWhenSilent(): bool
    {
        return true;
    }

    /** Schválená odpověď je psaná zpráva, i na vzkaz z hovoru (ADR 0036). */
    public function partOfConversation(): bool
    {
        return false;
    }

    /** Odpověď složil parťák; řemeslník ji jen schválil. */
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

    public function references(): array
    {
        return ['proposal_id' => $this->proposalId, 'approved_by' => $this->approvedBy];
    }
}
