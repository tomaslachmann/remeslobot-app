<?php

namespace App\Domain\Rooms\Screening\PrivateContact;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Contacts\Actions\HoldContactMessage;
use App\Domain\Contacts\Classification\ContactClassifier;
use App\Domain\People\Identifiers\Identifier;
use App\Domain\People\Identifiers\InvalidIdentifier;
use App\Domain\People\Identifiers\Phone\PhoneType;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\PhoneContact\PhoneContactQuestion;
use App\Domain\Proposals\Proposals;
use App\Domain\Rooms\HeldMessages\HeldMessageFailed;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\Screening\HoldsMessage;
use App\Domain\Rooms\Screening\SenderScreen;
use App\Support\Tenancy\CompanyContext;
use LogicException;
use RuntimeException;

/**
 * Soukromý kontakt kteréhokoli člena firmy (#237, #238). Co je soukromé číslo, rozhoduje jen {@see ContactClassifier}
 * (označené řemeslníkem, nebo z jeho kontaktů a ve firmě neznámé); výsledek „nevím“ filtr nezastaví, aby se zákazník
 * neztratil.
 *
 * Zpráva z označeného čísla se neuloží vůbec (zakladatel 2. 11. 2026). Zpráva z čísla, které je jen v kontaktech, se zadrží
 * mimo místnosti a Bára se řemeslníka kartou bez obsahu zprávy zeptá, jestli je to zákazník ({@see self::hold()},
 * zakladatel 23. 12. 2026: „Oznámení bez obsahu, rozhodnete Vy (Doporučeno)“).
 */
final readonly class PrivateContactScreen implements HoldsMessage, SenderScreen
{
    public const string NAME = 'private_contact';

    /** Výsledek {@see ContactClassifier::resolve()} u soukromého čísla. */
    private const string PRIVATE = 'private';

    public function __construct(
        private ContactClassifier $contacts,
        private Actions $actions,
        private PhoneContactQuestion $question,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    /** Čí je číslo, na které odesílatel píše (`$recipientUserId`), nerozhoduje: číslo parťáka patří firmě. */
    public function excludes(Identifier $sender, ?string $recipientUserId): bool
    {
        return $sender->type === PhoneType::NAME && $this->resolve($sender->value)['classification'] === self::PRIVATE;
    }

    public function hold(IncomingMessage $message): void
    {
        HeldMessageFailed::guard(fn () => $this->holdAndAsk($message));
    }

    private function holdAndAsk(IncomingMessage $message): void
    {
        ['ask' => $ask, 'number' => $phone] = $this->resolve((string) $message->senderAddress);
        if ($ask === null) {
            return;
        }
        $companyId = CompanyContext::active();
        $held = $this->actions->run(Actor::system($companyId), new HoldContactMessage(
            $phone, $message->channel, $message->provider, $message->providerMessageId, $message->body, $message->conversationKey,
        ));
        $heldId = $held->data['held_id'] ?? null;
        if (! is_string($heldId) || $this->question->asked($phone)) {
            return;
        }
        // Karty až tady: filtr se sestavuje s každou příchozí zprávou a s nimi by se sestavily i registry karet, příkazů a tahů.
        $card = app(Proposals::class)->raise(Actor::assistant($companyId), $this->question->card($ask, $phone, $heldId));
        if (! $card->ok() && RaiseProposal::pendingId($card) === null) {
            // Bez karty by zpráva zůstala zadržená a nikdo by o ní nevěděl: transakce se vrátí a poskytovatel ji pošle znovu.
            throw new RuntimeException("Otázku na číslo z kontaktů nejde založit: {$card->rejectionCode('')}.");
        }
    }

    /** @return array{classification: string, questions: list<array{user_id: string, person_id: string}>, ask: string|null, number: string} */
    private function resolve(string $phone): array
    {
        try {
            return $this->contacts->resolve($phone);
        } catch (InvalidIdentifier $invalid) {
            // Číslo odesílatele už normalizací prošlo; zpráva výjimky hodnotu nenese.
            throw new LogicException('Normalizované číslo odesílatele nejde rozlišit.', previous: $invalid);
        }
    }
}
