<?php

namespace App\Domain\Contacts\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Company\Membership;
use App\Domain\Contacts\ContactKeys;
use App\Domain\Contacts\Contacts;
use App\Domain\Contacts\Events\ContactsChanged;
use App\Domain\People\Person;
use App\Support\Tenancy\UserContext;

/**
 * Šev výmazu #236, volat PŘED odstraněním identifikátorů člověka (#296/#73).
 * Neprovádí výmaz ostatních osobních údajů. Prázdný seznam čísel stále vyčistí delta vstupy.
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
        /** @var list<string> $numbers */
        $numbers = $person->identifiers()->where('type', 'phone')->pluck('value_normalized')->all();
        // I bývalí členové: výmaz nesmí záviset na aktivním členství.
        /** @var list<string> $users */
        $users = Membership::query()->orderBy('user_id')->pluck('user_id')->unique()->values()->all();
        foreach ($users as $userId) {
            UserContext::run($userId, function () use ($context, $userId, $numbers, $person): void {
                $hashes = [];
                if ($numbers !== [] && (Contacts::hashes($userId)->exists() || Contacts::privacy($userId)->exists())) {
                    $key = app(ContactKeys::class)->forUser($userId);
                    $hashes = array_map(fn (string $number) => hash_hmac('sha256', $number, $key), $numbers);
                }
                Contacts::hashes($userId)->whereIn('hmac', $hashes)->delete();
                Contacts::privacy($userId)->whereIn('hmac', $hashes)->delete();
                Contacts::questions($userId)->where('person_id', $person->id)->delete();
                Contacts::forgetSyncInputs($context, $userId);
                /** @var object{id: string, version: int}|null $state */
                $state = Contacts::state($userId)->first();
                if ($state !== null) {
                    Contacts::state($userId)->update(['version' => $state->version + 1]);
                    $context->record(ContactsChanged::class, $state->id, ['version' => $state->version + 1]);
                }
            });
        }

        return [];
    }
}
