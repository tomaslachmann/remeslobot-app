<?php

namespace App\Domain\People\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\People\Events\PersonReplyModeChanged;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\People\PersonCustomer;
use App\Domain\People\ReplyMode;

/**
 * Řemeslník zapne nebo vypne u člověka režim „mluvím jen já“ (#182, invariant návrhu §1.3):
 * v něm zákazník dostane jen šablonu předání a odpověď parťáka jde řemeslníkovi jako návrh.
 * Mění samostatnost parťáka, proto ji parťák jen navrhne a zákazník ji neprovede nikdy
 * ({@see AlwaysConfirm}). Stejný režim znovu nic nezapíše.
 */
final readonly class SetReplyMode implements Action, AlwaysConfirm, ConcernsCustomer
{
    public function __construct(public string $personId, public ReplyMode $mode) {}

    public function customerId(): string
    {
        return PersonCustomer::of($this->personId);
    }

    public function handle(ActionContext $context): array
    {
        $person = UnmergedPerson::lock($this->personId);

        if ($person->reply_mode !== $this->mode) {
            $person->reply_mode = $this->mode;
            AggregateVersion::advance($person, $person->version);
            $person->save();
            $context->record(PersonReplyModeChanged::class, $person->id, ['reply_mode' => $this->mode->value]);
        }

        return ['person_id' => $person->id, 'reply_mode' => $person->reply_mode->value, 'version' => $person->version];
    }
}
