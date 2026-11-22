<?php

namespace App\Domain\Contacts\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Contacts\Contacts;
use App\Domain\People\Person;
use App\Support\Tenancy\UserContext;

/**
 * Šev výmazu #236, volat PŘED odstraněním identifikátorů člověka: bez nich HMAC nejde přepočítat.
 * Neprovádí výmaz ostatních osobních údajů. Bez telefonních čísel stále vyčistí dřívější vstupy.
 *
 * TODO(#296): řízený výmaz člověka tuto akci zatím nevolá; má ji spustit za `Actor::system`
 * před odstraněním identifikátorů.
 */
final readonly class ErasePersonContacts implements Action, CustomerNever, FreeForUser
{
    public function __construct(public string $personId) {}

    public function handle(ActionContext $context): array
    {
        if ($context->actor->kind !== ActorKind::System) {
            throw new Rejection('system_required', 'Výmaz kontaktů je součást řízeného výmazu člověka.');
        }
        Contacts::lock();
        $person = Person::query()->findOrFail($this->personId);
        foreach (Contacts::memberIds() as $userId) {
            UserContext::run($userId, function () use ($context, $userId, $person): void {
                Contacts::forgetPerson($context, $userId, $person);
                Contacts::bump($context, $userId);
            });
        }

        return [];
    }
}
