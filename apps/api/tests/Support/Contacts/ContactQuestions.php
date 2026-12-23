<?php

namespace Tests\Support\Contacts;

use App\Domain\AccessGrants\Actions\GrantAccess;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Contacts\Actions\ResolveContactConflict;
use App\Domain\Contacts\Actions\SetContactPrivacy;
use App\Domain\Contacts\Actions\SyncContacts;
use App\Domain\Contacts\ContactKeys;
use App\Domain\People\Actions\AddPersonIdentifier;
use App\Domain\People\Actions\AddPersonRole;
use App\Domain\People\Actions\CreatePerson;
use App\Domain\People\Roles\PersonRole;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Companies;

/** Otázky členů u soukromých kontaktů (#236) v testech sloučení lidí. Volající nastaví `contacts.master_secret`. */
final class ContactQuestions
{
    /** Přístup ke kontaktům, který člen povolil: bez něj server synchronizaci nepřijme (#1636). */
    public static function grantAccess(string $company, string $user): void
    {
        $result = app(Actions::class)->run(Actor::tradesman($company, $user), new GrantAccess('contacts'));
        expect($result->ok())->toBeTrue($result->reason ?? '');
    }

    /** Člen firmy se synchronizací kontaktů. */
    public static function member(Company $company): string
    {
        $user = Companies::user();
        Companies::addMember($company, $user);
        self::grantAccess($company->id, $user->id);
        UserContext::run($user->id, fn () => app(Actions::class)->run(Actor::tradesman($company->id, $user->id), new SyncContacts('all', [], [], 0)));

        return $user->id;
    }

    /** Zákazník s číslem, které má každý z `$members` výslovně jako soukromé. */
    public static function customer(Company $company, string $number, array $members): string
    {
        $person = app(Actions::class)->run(Actor::system($company->id), new CreatePerson('individual'))->data['person_id'];
        app(Actions::class)->run(Actor::system($company->id), new AddPersonIdentifier($person, 'phone', $number));
        app(Actions::class)->run(Actor::system($company->id), new AddPersonRole($person, PersonRole::Customer));
        foreach ($members as $user) {
            $hash = CompanyContext::run($company->id, fn () => app(ContactKeys::class)->hash($user, $number));
            UserContext::run($user, fn () => app(Actions::class)->run(Actor::tradesman($company->id, $user), new SetContactPrivacy($hash, true)));
        }

        return $person;
    }

    public static function offer(Company $company, string $user, string $person): Result
    {
        return app(Actions::class)->run(Actor::system($company->id), new ResolveContactConflict($user, $person));
    }

    public static function answer(Company $company, string $user, string $person, bool $useForWork): Result
    {
        return UserContext::run($user, fn () => app(Actions::class)->run(Actor::tradesman($company->id, $user), new ResolveContactConflict($user, $person, $useForWork)));
    }

    /** @return list<array{person_id: string, use_for_work: bool|null}> */
    public static function questions(Company $company, string $user): array
    {
        return CompanyContext::run($company->id, fn () => UserContext::run($user, fn () => DB::table('contact_questions')->orderBy('person_id')
            ->get(['person_id', 'use_for_work'])->map(fn (object $row) => (array) $row)->all()));
    }
}
