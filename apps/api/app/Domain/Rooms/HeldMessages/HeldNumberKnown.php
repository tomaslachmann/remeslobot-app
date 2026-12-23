<?php

namespace App\Domain\Rooms\HeldMessages;

use App\Domain\Contacts\Contacts;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\People\Events\PersonIdentifierAdded;
use App\Domain\People\Identifiers\PersonIdentifier;
use App\Domain\Proposals\PhoneContact\PhoneContactQuestion;

/**
 * Firma se dozvěděla, čí je číslo, ze kterého čekají zadržené zprávy (#238): stáhne kartu „Je to zákazník?“, protože její
 * otázka už neplatí, a zprávy nechá doručit. Je to jediné místo, které doručení spouští, ať člověka založila odpověď na
 * kartě, řemeslník ručně, nebo další zpráva (třeba po vypnutí přístupu ke kontaktům).
 *
 * Zámek kontaktů čeká na souběžný příjem zprávy, takže se žádná zadržená neztratí. Job jde do fronty v transakci
 * konzumenta (fronta `database` je na stejném spojení), pád mezi nimi zprávy nezasekne.
 */
final readonly class HeldNumberKnown implements Consumer
{
    public function __construct(private PhoneContactQuestion $question) {}

    public function name(): string
    {
        return 'rooms.held_number_known';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        if (! $event->is(PersonIdentifierAdded::class)) {
            return;
        }
        // Jiný identifikátor než číslo (e-mail) žádná karta ani zadržená zpráva nemá.
        $phone = PersonIdentifier::query()->find($event->payload['identifier_id'] ?? null)?->value_normalized;
        if ($phone === null) {
            return;
        }
        Contacts::lock();
        $this->question->withdraw($phone);
        $heldId = Contacts::held()->where('phone', $phone)->value('id');
        if (is_string($heldId)) {
            dispatch(new DeliverHeldMessages($event->companyId, $heldId));
        }
    }
}
