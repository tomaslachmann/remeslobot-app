<?php

namespace App\Domain\Contacts\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Contacts\PersonErasure\ContactsErasureStep;
use App\Domain\People\Person;

/**
 * Výmaz jen kontaktů člověka (#236), spouští ho systém. Neprovádí výmaz ostatních osobních údajů. Bez telefonních
 * čísel stále vyčistí dřívější vstupy. Celý výmaz člověka tuhle akci nevolá, má tentýž krok {@see ContactsErasureStep}.
 */
final readonly class ErasePersonContacts implements Action, CustomerNever, FreeForUser
{
    public function __construct(public string $personId) {}

    public function handle(ActionContext $context): array
    {
        if ($context->actor->kind !== ActorKind::System) {
            throw new Rejection('system_required', 'Výmaz kontaktů je součást řízeného výmazu člověka.');
        }
        $person = Person::query()->findOrFail($this->personId);
        (new ContactsErasureStep)->erase($context, $person, [$person->id]);

        return [];
    }
}
