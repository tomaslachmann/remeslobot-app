<?php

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
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\People\Roles\PersonRole;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Companies;
use Tests\Support\People;

/*
 * Šev 1 (#1113, D4, review #1370 S1): otázka člena u soukromého kontaktu (`contact_questions`) ke sloučenému
 * patří po sloučení výslednému a odpověď přes ID sloučeného se odmítne.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | otázka jen u sloučeného (u každého člena zvlášť) | patří výslednému a člen se to dozví, odpověď přes staré ID `person_merged`, přes nové projde |
 * | otázka u obou | zůstane otázka výsledného; odpověď sloučeného převezme, jen když výsledný čeká |
 * | systém nabídne otázku sloučenému | nabídne ji výslednému |
 */

beforeEach(function () {
    config(['contacts.master_secret' => str_repeat('test-only-secret', 4)]);
});

/** Člen firmy se synchronizací kontaktů. */
function mergedContactsMember(Company $company): string
{
    $user = Companies::user();
    Companies::addMember($company, $user);
    UserContext::run($user->id, fn () => app(Actions::class)->run(Actor::tradesman($company->id, $user->id), new SyncContacts('all', [], [], 0)));

    return $user->id;
}

/** Zákazník s číslem, které má každý z `$members` výslovně jako soukromé. */
function mergedContactsCustomer(Company $company, string $number, array $members): string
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

function mergedContactsOffer(Company $company, string $user, string $person): Result
{
    return app(Actions::class)->run(Actor::system($company->id), new ResolveContactConflict($user, $person));
}

function mergedContactsAnswer(Company $company, string $user, string $person, bool $useForWork): Result
{
    return UserContext::run($user, fn () => app(Actions::class)->run(Actor::tradesman($company->id, $user), new ResolveContactConflict($user, $person, $useForWork)));
}

/** @return list<array{person_id: string, use_for_work: bool|null}> */
function mergedContactsQuestions(Company $company, string $user): array
{
    return CompanyContext::run($company->id, fn () => UserContext::run($user, fn () => DB::table('contact_questions')->orderBy('person_id')
        ->get(['person_id', 'use_for_work'])->map(fn (object $row) => (array) $row)->all()));
}

it('otázka u sloučeného patří u každého člena výslednému a odpověď přes staré ID se odmítne', function () {
    $company = Companies::create('Hájek podlahy');
    $members = [mergedContactsMember($company), mergedContactsMember($company)];
    $from = mergedContactsCustomer($company, '+420777000222', $members);
    $into = mergedContactsCustomer($company, '+420777000111', []);
    foreach ($members as $user) {
        mergedContactsOffer($company, $user, $from);
    }
    mergedContactsAnswer($company, $members[1], $from, false);
    $changed = fn () => CompanyContext::run($company->id, fn () => DB::table('domain_events')->where('type', 'contacts.changed')->count());
    $before = $changed();

    People::merge($company, $from, $into);
    // Telefon každého člena se o změně otázek dozví bez posunu verze synchronizace.
    expect($changed() - $before)->toBe(2);
    $stale = mergedContactsAnswer($company, $members[0], strtoupper($from), true);

    expect($stale->rejectionCode(''))->toBe(UnmergedPerson::MERGED)
        ->and($stale->data['person_id'])->toBe($into)
        ->and(mergedContactsQuestions($company, $members[1]))->toBe([['person_id' => $into, 'use_for_work' => false]])
        ->and(mergedContactsAnswer($company, $members[0], $into, true)->ok())->toBeTrue()
        ->and(mergedContactsQuestions($company, $members[0]))->toBe([['person_id' => $into, 'use_for_work' => true]]);
});

it('otázka u obou zůstane výslednému a odpověď sloučeného převezme, jen když výsledný čeká', function (?bool $from, ?bool $into, ?bool $kept) {
    $company = Companies::create('Hájek podlahy');
    $user = mergedContactsMember($company);
    $people = ['from' => mergedContactsCustomer($company, '+420777000222', [$user]), 'into' => mergedContactsCustomer($company, '+420777000111', [$user])];
    foreach (['from' => $from, 'into' => $into] as $side => $answer) {
        mergedContactsOffer($company, $user, $people[$side]);
        if ($answer !== null) {
            mergedContactsAnswer($company, $user, $people[$side], $answer);
        }
    }

    People::merge($company, $people['from'], $people['into']);

    expect(mergedContactsQuestions($company, $user))->toBe([['person_id' => $people['into'], 'use_for_work' => $kept]]);
})->with([
    'obě čekají' => [null, null, null],
    'zodpovězená jen u sloučeného' => [true, null, true],
    'zodpovězená jen u výsledného' => [null, false, false],
    'zodpovězené obě' => [true, false, false],
]);

it('systém nabídne otázku sloučenému výslednému', function () {
    $company = Companies::create('Hájek podlahy');
    $user = mergedContactsMember($company);
    $from = mergedContactsCustomer($company, '+420777000222', [$user]);
    $into = mergedContactsCustomer($company, '+420777000111', []);
    People::merge($company, $from, $into);

    expect(mergedContactsOffer($company, $user, $from)->data['asked'])->toBeTrue()
        ->and(mergedContactsQuestions($company, $user))->toBe([['person_id' => $into, 'use_for_work' => null]]);
});
