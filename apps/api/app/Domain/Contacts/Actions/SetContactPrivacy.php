<?php

namespace App\Domain\Contacts\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\ForgettableInput;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Contacts\Contacts;
use App\Domain\Contacts\Events\ContactsChanged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Výslovné potvrzení člena, nikdy automatický důsledek přítomnosti v kontaktech. */
final readonly class SetContactPrivacy implements Action, CustomerNever, ForgettableInput, FreeForUser
{
    public function __construct(public string $hmac, public bool $private) {}

    public function handle(ActionContext $context): array
    {
        $userId = Contacts::memberId();
        if ($context->actor->kind !== ActorKind::Tradesman || $context->actor->id !== $userId) {
            throw new Rejection('confirmation_required', 'Soukromý kontakt potvrzuje řemeslník sám.');
        }
        if (preg_match('/^[a-f0-9]{64}$/D', $this->hmac) !== 1) {
            throw new Rejection('invalid_contact_hash', 'Neplatný hash kontaktu.');
        }
        Contacts::lock();
        $state = app(Contacts::class)->ownState();
        if ($state['access'] === 'none') {
            throw new Rejection('contacts_access_required', 'Přístup ke kontaktům není povolený.');
        }
        if ($this->private) {
            DB::table('contact_privacy')->insertOrIgnore([
                'id' => (string) Str::uuid7(), 'company_id' => $context->companyId(),
                'user_id' => $userId, 'hmac' => $this->hmac,
            ]);
        } else {
            Contacts::privacy($userId)->where('hmac', $this->hmac)->delete();
        }
        /** @var object{id: string, version: int} $sync */
        $sync = Contacts::state($userId)->first();
        Contacts::state($userId)->update(['version' => $sync->version + 1]);
        $context->record(ContactsChanged::class, $sync->id, ['version' => $sync->version + 1]);

        return ['private' => $this->private, 'version' => $sync->version + 1];
    }
}
