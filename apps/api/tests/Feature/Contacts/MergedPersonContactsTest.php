<?php

use App\Domain\People\Merge\UnmergedPerson;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Companies;
use Tests\Support\Contacts\ContactQuestions;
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

it('otázka u sloučeného patří u každého člena výslednému a odpověď přes staré ID se odmítne', function () {
    $company = Companies::create('Hájek podlahy');
    $members = [ContactQuestions::member($company), ContactQuestions::member($company)];
    $from = ContactQuestions::customer($company, '+420777000222', $members);
    $into = ContactQuestions::customer($company, '+420777000111', []);
    foreach ($members as $user) {
        ContactQuestions::offer($company, $user, $from);
    }
    ContactQuestions::answer($company, $members[1], $from, false);
    $changed = fn () => CompanyContext::run($company->id, fn () => DB::table('domain_events')->where('type', 'contacts.changed')->count());
    $before = $changed();

    People::merge($company, $from, $into);
    // Telefon každého člena se o změně otázek dozví bez posunu verze synchronizace.
    expect($changed() - $before)->toBe(2);
    $stale = ContactQuestions::answer($company, $members[0], strtoupper($from), true);

    expect($stale->rejectionCode(''))->toBe(UnmergedPerson::MERGED)
        ->and($stale->data['person_id'])->toBe($into)
        ->and(ContactQuestions::questions($company, $members[1]))->toBe([['person_id' => $into, 'use_for_work' => false]])
        ->and(ContactQuestions::answer($company, $members[0], $into, true)->ok())->toBeTrue()
        ->and(ContactQuestions::questions($company, $members[0]))->toBe([['person_id' => $into, 'use_for_work' => true]]);
});

it('otázka u obou zůstane výslednému a odpověď sloučeného převezme, jen když výsledný čeká', function (?bool $from, ?bool $into, ?bool $kept) {
    $company = Companies::create('Hájek podlahy');
    $user = ContactQuestions::member($company);
    $people = ['from' => ContactQuestions::customer($company, '+420777000222', [$user]), 'into' => ContactQuestions::customer($company, '+420777000111', [$user])];
    foreach (['from' => $from, 'into' => $into] as $side => $answer) {
        ContactQuestions::offer($company, $user, $people[$side]);
        if ($answer !== null) {
            ContactQuestions::answer($company, $user, $people[$side], $answer);
        }
    }

    People::merge($company, $people['from'], $people['into']);

    expect(ContactQuestions::questions($company, $user))->toBe([['person_id' => $people['into'], 'use_for_work' => $kept]]);
})->with([
    'obě čekají' => [null, null, null],
    'zodpovězená jen u sloučeného' => [true, null, true],
    'zodpovězená jen u výsledného' => [null, false, false],
    'zodpovězené obě' => [true, false, false],
]);

it('systém nabídne otázku sloučenému výslednému', function () {
    $company = Companies::create('Hájek podlahy');
    $user = ContactQuestions::member($company);
    $from = ContactQuestions::customer($company, '+420777000222', [$user]);
    $into = ContactQuestions::customer($company, '+420777000111', []);
    People::merge($company, $from, $into);

    expect(ContactQuestions::offer($company, $user, $from)->data['asked'])->toBeTrue()
        ->and(ContactQuestions::questions($company, $user))->toBe([['person_id' => $into, 'use_for_work' => null]]);
});
