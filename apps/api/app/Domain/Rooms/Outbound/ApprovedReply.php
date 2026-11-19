<?php

namespace App\Domain\Rooms\Outbound;

use App\Domain\Actions\Rejection;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\Outbound\Origins\MessageOrigin;
use App\Domain\Rooms\Outbound\Windows\Company\CompanyWindow;
use Carbon\CarbonImmutable;

/**
 * Odpověď zákazníkovi, kterou schválil řemeslník návrhem (#31). Na text ji rozloží odchozí zprávy
 * při zařazení, takže řemeslník v okně na vrácení vidí přesně to, co odejde.
 *
 * Text je pole `text` beze změny: u odpovědi s tvrzeními (karta z `reply_customer`, #630) je to text
 * s doplněnými frázemi, který řemeslník na kartě viděl; tvrzení ověří odložený příkaz při schválení
 * znovu proti aktuálnímu scénáři dřív, než odpověď předá (`CustomerReplyCommand`). Prázdný text
 * odmítne (`unrenderable_reply`).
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
        /** Diktát řemeslníka, který schválil ({@see MessageOrigin::writtenByTradesman()}): jeho zpráva, ne zpráva parťáka (#1211). */
        public bool $writtenByTradesman = false,
    ) {}

    public function text(AssistantPersona $persona): string
    {
        $text = $this->reply['text'] ?? null;

        if (! is_string($text) || trim($text) === '') {
            throw new Rejection('unrenderable_reply', 'Odpověď nemá text.');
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

    /** Odpověď složil parťák a řemeslník ji schválil; diktát řemeslníka je jeho zpráva. */
    public function author(): AuthorKind
    {
        return $this->writtenByTradesman ? AuthorKind::Tradesman : AuthorKind::Assistant;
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
        // U diktátu je autorem ten, kdo zprávu schválil; je to tentýž člen, který ji nadiktoval (#1211).
        return [
            'proposal_id' => $this->proposalId,
            'approved_by' => $this->approvedBy,
            ...($this->writtenByTradesman ? ['author_user_id' => $this->approvedBy] : []),
            ...$this->claims(),
        ];
    }

    /**
     * Tvrzení odpovědi z karty (#630), jak je řemeslník schválil, zůstanou u zprávy (#793); bez nich nic.
     *
     * @return array{claims?: list<array<string, mixed>>}
     */
    private function claims(): array
    {
        $claims = $this->reply['claims'] ?? null;
        if (! is_array($claims) || $claims === []) {
            return [];
        }
        /** @var list<array<string, mixed>> $listed */
        $listed = array_values(array_map(fn (mixed $claim): array => is_array($claim) ? $claim : [], $claims));

        return ['claims' => $listed];
    }
}
