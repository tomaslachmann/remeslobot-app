<?php

namespace App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\InvoiceNextReminder;

use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\AskedOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\HeldOffer;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Offers\InvoiceReminder\InvoiceReminderOffer;
use App\Domain\Documents\Messages\Reminder\Next\InvoiceNextReminderTemplate;
use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use Carbon\CarbonInterface;

/**
 * Další připomínka platby faktury z myšlení ({@see InvoiceNextReminderTemplate}, #1522; zakladatel 23. 12. 2026:
 * „Připravit další připomínku na kartu“). Stejná faktura a stejné podržení jako u první ({@see InvoiceReminderOffer}),
 * jen opačná podmínka: k faktuře už musí připomínka zákazníkovi odejít a žádná nesmí čekat na odeslání. Kdy ji
 * připravit, rozhoduje Bára; kód dny ani pořadí nepočítá, jen drží, že nejde o první.
 */
final readonly class InvoiceNextReminderOffer implements AskedOffer, HeldOffer
{
    /** TODO(#746): text pro model bez evalu. */
    public const string NONE_SENT = 'K faktuře %s ještě žádná připomínka neodešla; připrav první (invoice_reminder). Nic neodešlo.';

    /** TODO(#746): text pro model bez evalu. */
    public const string ONE_WAITS = 'K faktuře %s už připomínka čeká na odeslání a zatím neodešla; další teď nevznikne.';

    public function __construct(private InvoiceReminderOffer $first) {}

    public function name(): string
    {
        return InvoiceNextReminderTemplate::NAME;
    }

    /** TODO(#746): text pro model bez evalu. */
    public function description(): string
    {
        return 'další připomínka nezaplacené faktury zákazníkovi, ke které už dřív jedna připomínka odešla, když ti řemeslník řekne, že zákazník nezaplatil a máš mu to připomenout (tvrzení invoice: document_id faktury k úhradě ze složky)';
    }

    public function claimKinds(): array
    {
        return $this->first->claimKinds();
    }

    public function claims(array $ids, array $focus): array|string
    {
        $claim = $this->first->open($ids, $focus);
        if (is_string($claim)) {
            return $claim;
        }
        $id = $ids['invoice'] ?? '';
        if ($this->first->reminded($id, [OutboundStatus::Queued])) {
            return sprintf(self::ONE_WAITS, $id);
        }

        return $this->first->reminded($id, OutboundStatus::left()) ? [$claim] : sprintf(self::NONE_SENT, $id);
    }

    public function held(array $focus): ?string
    {
        return $this->first->held($focus);
    }

    public function waitingQuestion(array $ids): ?Proposal
    {
        return $this->first->waitingQuestion($ids);
    }

    public function sentAbout(RoomMessage $message): ?string
    {
        return $this->first->sentAbout($message);
    }

    public function supersededSince(array $ids, CarbonInterface $since): ?string
    {
        return $this->first->supersededSince($ids, $since);
    }

    public function jobId(array $ids): ?string
    {
        return $this->first->jobId($ids);
    }

    public function messageKey(array $ids, string $key): string
    {
        return $this->first->messageKey($ids, $key);
    }
}
