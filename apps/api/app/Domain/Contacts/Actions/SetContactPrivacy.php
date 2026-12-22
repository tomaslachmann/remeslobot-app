<?php

namespace App\Domain\Contacts\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\ForgettableInput;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Contacts\Classification\ContactClassifier;
use App\Domain\Contacts\ContactKeys;
use App\Domain\Contacts\Contacts;
use App\Domain\Contacts\Events\ContactsChanged;
use App\Domain\People\Person;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Výslovné označení člena, platí i po vypnutí přístupu ke kontaktům. Zrušení označení smaže i čekající otázku k člověku,
 * který už žádné označené číslo nemá; číslo, které je pořád v kontaktech a nemá ve firmě člověka, zůstane soukromé
 * ({@see ContactClassifier}, #238).
 */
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
            $changed = DB::table('contact_privacy')->insertOrIgnore([
                'id' => (string) Str::uuid7(), 'company_id' => $context->companyId(),
                'user_id' => $userId, 'hmac' => $this->hmac,
            ]) > 0;
        } else {
            $changed = Contacts::privacy($userId)->where('hmac', $this->hmac)->delete() > 0;
            $this->dropStaleQuestions($userId);
        }

        // Na rozdíl od otázek označení verzi posouvá a vrací: telefon pokračuje s vrácenou verzí
        // a souběžná dávka se starší verzí dostane 409, takže se označení a seznam nepřekříží.
        // Rozhovoru se hlásí jen označení, které opravdu něco změnilo.
        $change = $changed ? ['change' => ContactsChanged::PRIVACY_CHANGED, 'private' => $this->private] : [];

        return ['private' => $this->private, 'version' => Contacts::bump($context, $userId, $change)];
    }

    /** Čekající otázka u člověka, kterého člen už nemá označeného jako soukromého, ztratila smysl. */
    private function dropStaleQuestions(string $userId): void
    {
        /** @var list<string> $people */
        $people = Contacts::questions($userId)->whereNull('use_for_work')->pluck('person_id')->all();
        foreach (Person::query()->whereIn('id', $people)->get() as $person) {
            if (! Contacts::marksPrivate($userId, $person)) {
                Contacts::questions($userId)->where('person_id', $person->id)->whereNull('use_for_work')->delete();
            }
        }
    }
}
