<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Contacts\Actions\ResolveContactConflict;
use App\Domain\Contacts\Actions\SetContactPrivacy;
use App\Domain\Contacts\Actions\SyncContacts;
use App\Domain\Contacts\ContactKeys;
use App\Domain\Contacts\Contacts;
use App\Domain\Memories\Actions\RememberMemory;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\People\Actions\RecordUnverifiedContact;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\Rules\Actions\EndRule;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Contacts\ContactQuestions;
use Tests\Support\Jobs;
use Tests\Support\Memories;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;
use Tests\Support\Rules;

/*
 * Šev 1 (#296, díl B): kroky výmazu kontaktů, paměti a dohod přes `ErasePerson`.
 *
 * | Data | Po výmazu |
 * |---|---|
 * | hashe (i neověřeného telefonu), soukromá označení a otázky u každého člena, vstupy kontaktových akcí | smazané, cizí zůstanou |
 * | paměť o člověku a jeho zakázkách, i zapomenutá a sloučeného | smazaná i se vstupy zápisů |
 * | starší znění u jiného subjektu | zbude kostra bez textu |
 * | oprava, která patří k jinému subjektu | zůstane, jen odpojená |
 * | poznámka od zákazníka, ze které paměť vznikla | bez jeho slov |
 * | dohody s rozsahem člověka a jeho zakázek, všechny verze, i na ID sloučeného | smazané, karta podle nich zůstane bez odkazu |
 * | paměť k zakázce vymazaného | `person_erased` |
 * | jiný člověk, jiná firma | beze změny |
 */

beforeEach(function () {
    config(['contacts.master_secret' => str_repeat('test-only-secret', 4)]);
});

function eraseWithDomains(Company $company, string $personId): void
{
    $result = CompanyActions::run($company, new ErasePerson($personId), actor: Actor::tradesman($company->id, (string) Str::uuid7()));

    expect($result->ok())->toBeTrue($result->reason ?? '');
}

/** Hash čísla klíčem člena, jak ho spočítá jeho telefon. */
function erasureHash(Company $company, string $user, string $number): string
{
    return CompanyContext::run($company->id, fn () => app(ContactKeys::class)->hash($user, $number));
}

/** @return array{hashes: list<string>, private: list<string>, version: int} co drží kontakty jednoho člena */
function erasureContacts(Company $company, string $user): array
{
    return CompanyContext::run($company->id, fn () => UserContext::run($user, fn () => [
        'hashes' => Contacts::hashes($user)->orderBy('hmac')->pluck('hmac')->all(),
        'private' => Contacts::privacy($user)->orderBy('hmac')->pluck('hmac')->all(),
        'version' => (int) Contacts::state($user)->value('version'),
    ]));
}

/** Řádky tabulky firmy, jak leží v databázi. */
function erasureTable(Company $company, string $table): array
{
    return CompanyContext::run($company->id, fn () => DB::table($table)->orderBy('id')->get()->map(fn (object $row) => (array) $row)->all());
}

it('kontakty každého člena zapomenou čísla člověka i sloučeného, otázky k němu a vstupy; cizí číslo zůstane', function () {
    [$a, $b] = Companies::two();
    $members = [ContactQuestions::member($a), ContactQuestions::member($a)];
    $theirs = ContactQuestions::member($b);
    $from = ContactQuestions::customer($a, '+420777000222', $members);
    $into = ContactQuestions::customer($a, '+420777000111', $members);
    $other = ContactQuestions::customer($a, '+420777000333', $members);
    $same = ContactQuestions::customer($b, '+420777000111', [$theirs]);
    $numbers = ['+420777000111', '+420777000222', '+420777000333'];
    foreach ($members as $user) {
        ContactQuestions::offer($a, $user, $into);
        ContactQuestions::offer($a, $user, $other);
        $hashes = array_map(fn (string $number) => erasureHash($a, $user, $number), $numbers);
        $synced = UserContext::run($user, fn () => CompanyActions::run($a, new SyncContacts('all', $hashes, [], erasureContacts($a, $user)['version']), actor: Actor::tradesman($a->id, $user)));
        expect($synced->ok())->toBeTrue($synced->reason ?? '');
    }
    ContactQuestions::offer($b, $theirs, $same);
    People::merge($a, $from, $into);
    $before = array_map(fn (string $user) => erasureContacts($a, $user)['version'], $members);
    $theirsBefore = [erasureContacts($b, $theirs), ContactQuestions::questions($b, $theirs)];
    expect(erasureContacts($a, $members[0])['hashes'])->toHaveCount(3)
        ->and(ContactQuestions::questions($a, $members[0]))->toHaveCount(2);

    eraseWithDomains($a, $into);

    foreach ($members as $index => $user) {
        $kept = [erasureHash($a, $user, '+420777000333')];
        expect(erasureContacts($a, $user))->toBe(['hashes' => $kept, 'private' => $kept, 'version' => $before[$index] + 1])
            ->and(ContactQuestions::questions($a, $user))->toBe([['person_id' => $other, 'use_for_work' => null]]);
    }
    foreach ([SyncContacts::class, SetContactPrivacy::class, ResolveContactConflict::class] as $type) {
        expect(array_filter(Memories::inputs($a, $type)))->toBe([], $type);
    }
    expect([erasureContacts($b, $theirs), ContactQuestions::questions($b, $theirs)])->toBe($theirsBefore);
});

it('z kontaktů zmizí i telefon, který zákazník jen uvedl a nikdo neověřil, i ten u sloučeného', function () {
    [$a] = Companies::two();
    $user = ContactQuestions::member($a);
    $from = People::create($a, 'Jana H.', '+420777000222');
    $into = People::create($a, 'Jana Horáková', '+420777000111');
    $kept = erasureHash($a, $user, '+420603000333');
    $hashes = [erasureHash($a, $user, '+420603000111'), erasureHash($a, $user, '+420603000222'), $kept];
    foreach ([$into => '603000111', $from => '603000222'] as $person => $phone) {
        expect(People::run($a, new RecordUnverifiedContact($person, null, ['phone' => $phone]))->ok())->toBeTrue();
    }
    $asUser = fn (Action $action) => UserContext::run($user, fn () => CompanyActions::run($a, $action, actor: Actor::tradesman($a->id, $user)));
    foreach ([new SyncContacts('all', $hashes, [], erasureContacts($a, $user)['version']), ...array_map(fn (string $hash) => new SetContactPrivacy($hash, true), $hashes)] as $action) {
        expect($asUser($action)->ok())->toBeTrue();
    }
    People::merge($a, $from, $into);

    eraseWithDomains($a, $into);

    expect(erasureContacts($a, $user))->toMatchArray(['hashes' => [$kept], 'private' => [$kept]]);
});

it('výmaz spuštěný v kontextu jednoho člena, který na kolegovy kontakty nedosáhne, nesmaže nic', function () {
    [$a] = Companies::two();
    $members = [ContactQuestions::member($a), ContactQuestions::member($a)];
    $person = ContactQuestions::customer($a, '+420777000111', $members);

    expect(fn () => UserContext::run($members[0], fn () => CompanyActions::run($a, new ErasePerson($person), actor: Actor::tradesman($a->id, $members[0]))))
        ->toThrow(LogicException::class);

    expect(People::load($a, $person)['person']->display_name)->not->toBeNull();
    foreach ($members as $user) {
        expect(erasureContacts($a, $user)['private'])->toHaveCount(1);
    }
});

it('paměť o člověku, sloučeném i jejich zakázkách zmizí všude, i zapomenutá a z odmítnutých pokusů', function () {
    [$a, $b] = Companies::two();
    $from = People::create($a, 'Jana H.', '+420777000222');
    $into = People::create($a, 'Jana Horáková', '+420777000111');
    $other = People::create($a, 'Petr Malý', '+420777000333');
    $theirs = People::create($b, 'Jana Horáková', '+420777000111');
    [$fromJob, $intoJob, $otherJob] = [Jobs::create($a, $from), Jobs::create($a, $into), Jobs::create($a, $other)];
    $old = Memories::id(Memories::remember($a, 'Tajemství jedna.', 'person', $from));
    Memories::id(Memories::remember($a, 'Tajemství dvě.', 'person', $from, supersedes: $old));
    Memories::forget($a, Memories::id(Memories::remember($a, 'Tajemství tři.', 'person', $into)));
    Memories::id(Memories::remember($a, 'Tajemství čtyři.', 'job', $fromJob));
    Memories::id(Memories::remember($a, 'Tajemství pět.', 'job', $intoJob));
    expect(Memories::remember($a, 'Tajemství šest.', 'person', $into, kind: 'nesmysl')->ok())->toBeFalse();
    $kept = [
        Memories::id(Memories::remember($a, 'Petr má rád kávu.', 'person', $other)),
        Memories::id(Memories::remember($a, 'Klíče u sousedky.', 'job', $otherJob)),
        Memories::id(Memories::remember($a, 'V pátek nejezdím.')),
    ];
    $keptRows = array_map(fn (string $id) => [Memories::stored($a, $id), Memories::writeInput($a, $id)], $kept);
    Memories::id(Memories::remember($b, 'Tajemství jinde.', 'person', $theirs));
    $theirsBefore = Memories::traces($b);
    People::merge($a, $from, $into);

    eraseWithDomains($a, $into);

    expect(array_column(Memories::all($a), 'id'))->toBe($kept)
        ->and(array_map(fn (string $id) => [Memories::stored($a, $id), Memories::writeInput($a, $id)], $kept))->toBe($keptRows)
        ->and(Memories::traces($a))->not->toContain('Tajemství')
        ->and(Memories::traces($b))->toBe($theirsBefore);
});

it('oprava k jinému subjektu zůstane odpojená a starší znění u jiného subjektu ztratí text', function () {
    [$a] = Companies::two();
    $erased = People::create($a, 'Jana Horáková', '+420777000111');
    $other = People::create($a, 'Petr Malý', '+420777000222');
    $older = Memories::id(Memories::remember($a, 'Paní Horáková má psa.'));
    $middle = Memories::id(Memories::remember($a, 'Jana má psa.', 'person', $erased, supersedes: $older));
    $newer = Memories::id(Memories::remember($a, 'Psa má Petr.', 'person', $other, supersedes: $middle));

    eraseWithDomains($a, $erased);

    expect(array_column(Memories::all($a), 'id'))->toBe([$older, $newer])
        ->and(Memories::stored($a, $older)['text'])->toBeNull()
        ->and(Memories::writeInput($a, $older))->toBe([])
        ->and(Memories::stored($a, $newer))->toMatchArray(['text' => 'Psa má Petr.', 'supersedes_id' => null, 'forgotten_at' => null])
        ->and(Memories::writeInput($a, $newer)['text'])->toBe('Psa má Petr.');
});

it('s pamětí z poznámky od zákazníka zmizí jeho slova i z otázky, jiná poznámka zůstane', function () {
    [$a] = Companies::two();
    $room = Proposals::room($a, '+420777000111');
    $person = (string) Rooms::room($a, $room)->person_id;
    $question = fn (string $text, string $roomId): string => Proposals::id(Proposals::raise($a, 'question', ['kind' => 'customer_note', 'text' => $text], $roomId));
    $note = $question('Zvoňte dvakrát.', $room);
    $foreign = $question('Klíče u sousedky.', Proposals::room($a, '+420777000222'));
    expect(CompanyActions::run($a, new RememberMemory('person', $person, 'fact', 'Zvoňte dvakrát.', 'from_customer', $note), actor: Memories::tradesman($a))->ok())->toBeTrue();

    eraseWithDomains($a, $person);

    expect(Proposals::load($a, $note)->payload['text'])->toBe('')
        ->and(Memories::traces($a))->not->toContain('Zvoňte dvakrát.')
        ->and(Proposals::load($a, $foreign)->payload['text'])->toBe('Klíče u sousedky.');
});

it('paměť k zakázce vymazaného zákazníka se odmítne, k zakázce jiného projde', function () {
    [$a] = Companies::two();
    $erased = People::create($a, 'Jana Horáková', '+420777000111');
    $job = Jobs::create($a, $erased);
    $otherJob = Jobs::create($a, People::create($a, 'Petr Malý', '+420777000222'));
    eraseWithDomains($a, $erased);

    expect(Memories::remember($a, 'Klíče pod rohožkou.', 'job', $job)->rejectionCode(''))->toBe(UnmergedPerson::ERASED)
        ->and(Memories::count($a))->toBe(0)
        ->and(Memories::remember($a, 'Klíče pod rohožkou.', 'job', $otherJob)->ok())->toBeTrue();
});

it('dohody s rozsahem člověka a jeho zakázek zmizí se všemi verzemi, i ty na ID sloučeného; jiné rozsahy a firmy zůstanou', function () {
    [$a, $b] = Companies::two();
    $from = People::create($a, 'Jana H.', '+420777000222');
    $into = People::create($a, 'Jana Horáková', '+420777000111');
    $other = People::create($a, 'Petr Malý', '+420777000333');
    $older = Rules::id(Rules::agree($a, 'tone', 'person', $from, 'Paní Horákové piš krátce.'));
    Rules::id(Rules::agree($a, 'tone', 'person', $from, 'Paní Horákové vykej.', supersedes: $older));
    // Ukončenou dohodu sloučení nepřevádí: zůstane jen na ID sloučeného.
    $over = Rules::id(Rules::agree($a, 'tone', 'person', $from, 'Paní Horákové posílej fotky.'));
    expect(CompanyActions::run($a, new EndRule($over), actor: Rules::tradesman($a))->ok())->toBeTrue();
    People::merge($a, $from, $into);
    $never = Rules::id(Rules::agree($a, 'never_initiate', 'person', $into, Rules::COMPOSED, ['forbids' => true]));
    CompanyActions::run($a, new RunStatement("update rules set state = 'disabled_auto' where id = ?", [Rules::version($a, $never)->rule_id]));
    $job = Jobs::create($a, $into);
    $olderJob = Rules::id(Rules::agree($a, 'free', 'job', $job, 'U Horákové vykej.'));
    Rules::id(Rules::agree($a, 'free', 'job', $job, 'U Horákové piš krátce.', supersedes: $olderJob));
    $kept = [Rules::id(Rules::agree($a, 'tone', 'person', $other, 'Petrovi tykej.')), Rules::id(Rules::agree($a, 'free', 'job', Jobs::create($a, $other), 'U Petra piš krátce.')), Rules::id(Rules::agree($a, 'tone', 'company', null, 'Piš stručně.'))];
    $keptRows = array_map(fn (string $id) => Rules::stored($a, $id), $kept);
    Rules::id(Rules::agree($b, 'tone', 'person', People::create($b, 'Jana Horáková', '+420777000111'), 'Paní Horákové vykej.'));
    $theirsBefore = [erasureTable($b, 'rules'), erasureTable($b, 'rule_versions')];
    $endedBefore = count(CompanyActions::events($a, 'rule.ended'));
    expect(Rules::count($a))->toBe(10);

    eraseWithDomains($a, $into);

    $ended = array_slice(CompanyActions::events($a, 'rule.ended'), $endedBefore);
    expect(array_column(erasureTable($a, 'rule_versions'), 'id'))->toBe($kept)
        ->and(array_map(fn (string $id) => Rules::stored($a, $id), $kept))->toBe($keptRows)
        ->and(array_column(erasureTable($a, 'rules'), 'id'))->toEqualCanonicalizing(array_column($keptRows, 'rule_id'))
        ->and(array_map(fn (array $event) => $event['payload']['kind'], $ended))->toBe(['tone', 'free'])
        ->and([erasureTable($b, 'rules'), erasureTable($b, 'rule_versions')])->toBe($theirsBefore);
});

it('karta podle smazané dohody zůstane, jen bez odkazu na ni; odkaz na jinou dohodu drží', function () {
    [$a] = Companies::two();
    $room = Proposals::room($a, '+420777000111');
    $person = (string) Rooms::room($a, $room)->person_id;
    $rule = Rules::id(Rules::agree($a, 'tone', 'person', $person, 'Paní Horákové vykej.'));
    $company = Rules::id(Rules::agree($a, 'tone', 'company', null, 'Piš stručně.'));
    $otherRoom = Proposals::room($a, '+420777000222');
    // Karty stojí v místnostech jiných lidí: kartu v místnosti vymazaného stáhne a vyprázdní krok návrhů (#296 díl C).
    $cards = [$rule => Proposals::question($a, $otherRoom), $company => Proposals::question($a, Proposals::room($a, '+420777000333'))];
    foreach ($cards as $version => $card) {
        CompanyActions::run($a, new RunStatement("update proposals set rule_version_id = ?, rule_subject_type = 'person', rule_subject_id = ? where id = ?", [$version, $person, $card]));
    }
    $before = Proposals::load($a, $cards[$rule])->getAttributes();

    eraseWithDomains($a, $person);

    expect(Proposals::load($a, $cards[$rule])->getAttributes())->toEqual([...$before, 'rule_version_id' => null, 'rule_subject_type' => null, 'rule_subject_id' => null])
        ->and(Proposals::load($a, $cards[$company])->rule_version_id)->toBe($company);
});
