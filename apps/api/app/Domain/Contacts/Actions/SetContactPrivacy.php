<?php

namespace App\Domain\Contacts\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\ForgettableInput;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Contacts\ContactKeys;
use App\Domain\Contacts\Contacts;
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
        if (! ContactKeys::isHash($this->hmac)) {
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

        return ['private' => $this->private, 'version' => Contacts::bump($context, $userId)];
    }
}
