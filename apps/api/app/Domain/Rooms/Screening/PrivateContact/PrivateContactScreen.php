<?php

namespace App\Domain\Rooms\Screening\PrivateContact;

use App\Domain\Contacts\Classification\ContactClassifier;
use App\Domain\People\Identifiers\Identifier;
use App\Domain\People\Identifiers\InvalidIdentifier;
use App\Domain\People\Identifiers\Phone\PhoneType;
use App\Domain\Rooms\Screening\SenderScreen;
use LogicException;

/**
 * Soukromý kontakt člena, kterému patří číslo, na které odesílatel píše nebo volá (#237).
 * Co je soukromé číslo, rozhoduje jen {@see ContactClassifier} (označené řemeslníkem, nebo z jeho kontaktů
 * a ve firmě neznámé, #238); výsledek „nevím“ filtr nezastaví, aby se zákazník neztratil.
 * Zpráva soukromého kontaktu se neuloží vůbec (zakladatel 2. 11. 2026).
 *
 * Bez člena, kterému číslo patří, nejde rozhodnout, čí kontakty platí, a filtr nikoho nevyřadí.
 */
final readonly class PrivateContactScreen implements SenderScreen
{
    public const string NAME = 'private_contact';

    /** Výsledek {@see ContactClassifier::resolve()} u soukromého čísla. */
    private const string PRIVATE = 'private';

    public function __construct(private ContactClassifier $contacts) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function excludes(Identifier $sender, ?string $recipientUserId): bool
    {
        if ($recipientUserId === null || $sender->type !== PhoneType::NAME) {
            return false;
        }

        try {
            return $this->contacts->resolve($sender->value, $recipientUserId)['classification'] === self::PRIVATE;
        } catch (InvalidIdentifier $invalid) {
            // Číslo odesílatele už normalizací prošlo; zpráva výjimky hodnotu nenese.
            throw new LogicException('Normalizované číslo odesílatele nejde rozlišit.', previous: $invalid);
        }
    }
}
