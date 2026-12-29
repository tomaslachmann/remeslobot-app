<?php

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Actions\Risk\Verdict;
use App\Domain\Company\Company;
use App\Domain\People\Actions\AddPersonIdentifier;
use App\Domain\People\Actions\MergePersons;
use App\Domain\People\Actions\NamePerson;
use App\Domain\People\Actions\RecordUnverifiedContact;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\People\Actions\SetReplyMode;
use App\Domain\People\Merge\MergeStep;
use App\Domain\People\Merge\MergeSteps;
use App\Domain\People\Merge\People\PeopleMergeStep;
use App\Domain\People\Merge\PersonMerge;
use App\Domain\People\Person;
use App\Domain\People\ReplyMode;
use App\Domain\People\Roles\PersonRole;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\People;
use Tests\Support\PersonalData;

/*
 * Šev 1 (#1110): jádro sloučení lidí přes `Actions::run`. Sloučený záznam zůstane a vede z něj
 * přesměrování; identifikátory, role a jméno přejdou na výsledný záznam podle pravidel ticketu.
 */

const MERGE_TRADESMAN = '0190a000-0000-7000-8000-000000000001';

function merge(Company $company, string $from, string $into, ?Actor $actor = null): Result
{
    return CompanyActions::run($company, new MergePersons($from, $into), actor: $actor ?? Actor::tradesman($company->id, MERGE_TRADESMAN));
}

/** Tvary jména, jak by je dodal model. */
function mergeForms(string $short): array
{
    return ['short_name' => $short, 'initial' => $short[0], 'genitive' => "{$short}a", 'dative' => "{$short}ovi", 'accusative' => "{$short}a", 'instrumental' => "{$short}em"];
}

function mergeNamed(Company $company, string $name, string $phone, string $short, array $roles = [PersonRole::Customer]): string
{
    $person = People::create($company, $name, $phone, $roles);
    expect(People::run($company, new NamePerson($person, null, mergeForms($short)))->ok())->toBeTrue();

    return $person;
}

it('po sloučení má výsledný člověk identifikátory a role obou bez duplicit a vlastní jméno s tvary', function () {
    [$a] = Companies::two();
    $into = mergeNamed($a, 'Jana Horáková', '+420777000111', 'Horáková');
    $from = mergeNamed($a, 'Jana H.', '+420777000222', 'Hák', [PersonRole::Customer, PersonRole::Colleague]);
    // Oslovení ani rod sloučeného se nepřebírá, když má výsledný člověk jméno vlastní (#56).
    People::run($a, new NamePerson($from, null, [...mergeForms('Hák'), 'gender' => 'female'], 'paní Háková'));
    People::run($a, new AddPersonIdentifier($from, 'email', 'Jana@Example.cz'));
    $versions = [People::load($a, $from)['person']->version, People::load($a, $into)['person']->version];

    $result = merge($a, $from, $into);

    $merged = People::load($a, $into);
    $old = People::load($a, $from);
    expect($result->ok())->toBeTrue()
        ->and($result->data)->toEqual(['unanswered_ids' => [], 'person_id' => $into, 'merged_person_id' => $from, 'version' => $versions[1] + 1])
        ->and($merged['identifiers'])->toBe(['email:jana@example.cz', 'phone:+420777000111', 'phone:+420777000222'])
        ->and($merged['roles'])->toBe(['colleague', 'customer'])
        ->and($merged['person']->display_name)->toBe('Jana Horáková')
        ->and([$merged['person']->vocative, $merged['person']->gender])->toBe([null, null])
        ->and($merged['person']->nameShapes())->toEqual(['short_name' => 'Horáková', 'initial' => 'H', 'name_forms' => array_slice(mergeForms('Horáková'), 2)])
        // Bez příznaků u žádného z nich zůstanou výchozí a bez kontaktů zůstane `null`, ne prázdný seznam.
        ->and($merged['person']->only(['reply_mode', 'contact_refused', 'unverified_contacts']))->toBe(['reply_mode' => ReplyMode::Normal, 'contact_refused' => false, 'unverified_contacts' => null])
        // Starý záznam zůstane jako přesměrování, bez rolí a identifikátorů.
        ->and($old)->toMatchArray(['roles' => [], 'identifiers' => []])
        ->and($old['person']->version)->toBe($versions[0] + 1)
        ->and(CompanyContext::run($a->id, fn () => PersonMerge::query()->sole()->only(['from_person_id', 'into_person_id', 'merged_by'])))
        ->toBe(['from_person_id' => $from, 'into_person_id' => $into, 'merged_by' => MERGE_TRADESMAN]);
});

it('když výsledný člověk jméno nemá, převezme jméno sloučeného i s tvary', function () {
    [$a] = Companies::two();
    $into = People::messageFrom($a, '+420777000111');
    $from = mergeNamed($a, 'Pavel Novák', '+420777000222', 'Novák');
    People::run($a, new NamePerson($from, null, [...mergeForms('Novák'), 'gender' => 'male'], 'pane Nováku'));

    expect(merge($a, $from, $into)->ok())->toBeTrue();

    $person = People::load($a, $into)['person'];
    expect($person->display_name)->toBe('Pavel Novák')
        ->and([$person->vocative, $person->gender?->value])->toBe(['pane Nováku', 'male'])
        ->and($person->nameShapes())->toEqual(['short_name' => 'Novák', 'initial' => 'N', 'name_forms' => array_slice(mergeForms('Novák'), 2)])
        ->and(array_slice(People::events($a), -2))->toBe([
            ['type' => 'person.named', 'aggregate_id' => $into, 'payload' => []],
            ['type' => 'person.merged', 'aggregate_id' => $into, 'payload' => ['from_person_id' => $from]],
        ]);
});

it('neověřené kontakty sloučí, u druhu vyhraje výsledný a kontakt, který má jako identifikátor, zahodí', function () {
    [$a] = Companies::two();
    $into = People::create($a, 'Jana Horáková', '+420777000111');
    $from = People::create($a, 'Jana H.', '+420777000222');
    People::run($a, new RecordUnverifiedContact($into, null, ['phone' => '+420777000222', 'email' => 'jana@example.cz']));
    People::run($a, new RecordUnverifiedContact($from, null, ['email' => 'jiny@example.cz']));

    expect(merge($a, $from, $into)->ok())->toBeTrue()
        ->and(People::load($a, $into)['person']->unverified_contacts)->toBe(['email' => 'jana@example.cz']);

    $other = People::create($a, 'Petr Malý', '+420777000333');
    People::run($a, new RecordUnverifiedContact($other, null, ['phone' => '+420602111222']));
    expect(merge($a, $other, $into)->ok())->toBeTrue()
        ->and(People::load($a, $into)['person']->unverified_contacts)->toEqual(['email' => 'jana@example.cz', 'phone' => '+420602111222']);

    // Jediný neověřený kontakt, který výsledný dostane jako identifikátor, se zahodí a zůstane `null`.
    $lone = People::create($a, 'Karel Malý', '+420777000444');
    $five = People::create($a, 'K. Malý', '+420777000555');
    People::run($a, new RecordUnverifiedContact($lone, null, ['phone' => '+420777000555']));
    expect(merge($a, $five, $lone)->ok())->toBeTrue()
        ->and(People::load($a, $lone)['person']->unverified_contacts)->toBeNull();
});

it('„mluvím jen já“ a zákaz kontaktu platí, když je má aspoň jeden z lidí', function (bool $onInto) {
    [$a] = Companies::two();
    $into = People::create($a, 'Jana Horáková', '+420777000111');
    $from = People::create($a, 'Jana H.', '+420777000222');
    $flagged = $onInto ? $into : $from;
    CompanyActions::run($a, new SetReplyMode($flagged, ReplyMode::Silent), actor: Actor::tradesman($a->id, MERGE_TRADESMAN));
    People::run($a, new SetContactRefusal($flagged, true));

    expect(merge($a, $from, $into)->ok())->toBeTrue()
        ->and(People::load($a, $into)['person']->only(['reply_mode', 'contact_refused']))->toBe(['reply_mode' => ReplyMode::Silent, 'contact_refused' => true]);
})->with(['má je sloučený' => false, 'má je výsledný' => true]);

it('čtení přes staré ID vede na výsledného člověka, i přes víc sloučení za sebou', function () {
    [$a] = Companies::two();
    $first = People::create($a, 'Jana Horáková', '+420777000111');
    $second = People::create($a, 'Jana H.', '+420777000222');
    $third = People::create($a, 'Horáková', '+420777000333');

    merge($a, $first, $second);
    merge($a, $second, $third);

    expect(CompanyContext::run($a->id, fn () => [PersonMerge::currentId($first), PersonMerge::currentId(strtoupper($second)), PersonMerge::currentId(strtoupper($third)), PersonMerge::currentId('neni-uuid')]))
        ->toBe([$third, $third, $third, 'neni-uuid'])
        ->and(People::load($a, $third)['identifiers'])->toBe(['phone:+420777000111', 'phone:+420777000222', 'phone:+420777000333']);
});

it('člověka, který už je sloučený, znovu sloučit nejde, ani do něj, a nic se nezmění', function () {
    [$a] = Companies::two();
    $into = People::create($a, 'Jana Horáková', '+420777000111');
    $from = People::create($a, 'Jana H.', '+420777000222');
    $other = People::create($a, 'Petr Malý', '+420777000333');
    merge($a, $from, $into);
    $events = count(People::events($a));

    foreach ([[$from, $other], [$other, $from], [$into, $from]] as [$source, $target]) {
        $result = merge($a, $source, $target);
        expect($result->outcome)->toBe(Outcome::Rejected)->and($result->rejectionCode(''))->toBe('person_already_merged');
    }
    expect(People::count($a, 'person_merges'))->toBe(1)
        ->and(People::load($a, $other)['identifiers'])->toBe(['phone:+420777000333'])
        ->and(People::events($a))->toHaveCount($events);
});

it('sloučit člověka se sebou nejde a slučuje jen řemeslník', function () {
    [$a] = Companies::two();
    $into = People::create($a, 'Jana Horáková', '+420777000111');
    $from = People::create($a, 'Jana H.', '+420777000222');

    expect(merge($a, $into, strtoupper($into))->rejectionCode(''))->toBe('same_person')
        ->and(merge($a, $from, $into, Actor::system($a->id))->rejectionCode(''))->toBe('tradesman_only')
        ->and(merge($a, $from, $into, Actor::customerLink($a->id, $from))->rejectionCode(''))->toBe('forbidden_for_customer')
        ->and(People::count($a, 'person_merges'))->toBe(0);
});

it('Bára sloučení jen navrhne, i s povolenou oblastí: nic se nesloučí', function () {
    [$a] = Companies::two();
    $into = People::create($a, 'Jana Horáková', '+420777000111');
    $from = People::create($a, 'Jana H.', '+420777000222');
    $member = Companies::user();
    Companies::addMember($a, $member);
    $assistant = Actor::assistantFor($a->id, $member->id)->under(VerdictCeiling::gate(Verdict::ExecuteAndNotify, $into, true));

    $result = merge($a, $from, $into, $assistant);

    expect($result->rejectionCode(''))->toBe(VerdictCeiling::ABOVE_CEILING)
        ->and($result->data['risk_class'])->toBe('always_confirm')
        ->and(People::count($a, 'person_merges'))->toBe(0)
        ->and(People::load($a, $from)['identifiers'])->toBe(['phone:+420777000222']);
});

it('sloučení dvou lidí beze jména nikoho nepojmenuje', function () {
    [$a] = Companies::two();
    $into = People::messageFrom($a, '+420777000111');
    $from = People::messageFrom($a, '+420777000222');
    $events = count(People::events($a));

    expect(merge($a, $from, $into)->ok())->toBeTrue()
        ->and(People::load($a, $into)['person']->display_name)->toBeNull()
        ->and(array_column(array_slice(People::events($a), $events), 'type'))->toBe(['person.merged']);
});

it('přesměrování odmítne cyklus, který by do databáze zapsal někdo jiný než sloučení', function () {
    [$a] = Companies::two();
    $first = People::create($a, 'Jana Horáková', '+420777000111');
    $second = People::create($a, 'Jana H.', '+420777000222');
    foreach ([[$first, $second], [$second, $first]] as [$from, $into]) {
        People::run($a, new InsertRow('person_merges', ['id' => (string) Str::uuid7(), 'company_id' => $a->id, 'from_person_id' => $from, 'into_person_id' => $into, 'merged_by' => MERGE_TRADESMAN]));
    }

    expect(fn () => CompanyContext::run($a->id, fn () => PersonMerge::currentId($first)))->toThrow(LogicException::class, 'cyklus');
});

it('odmítnutí kteréhokoli kroku vrátí celé sloučení, nic se nezmění', function () {
    [$a] = Companies::two();
    $into = People::create($a, 'Jana Horáková', '+420777000111');
    $from = People::create($a, 'Jana H.', '+420777000222');
    app()->instance(MergeSteps::class, new MergeSteps([new PeopleMergeStep, new class implements MergeStep
    {
        public function name(): string
        {
            return 'refusing';
        }

        public function merge(ActionContext $context, Person $from, Person $into): void
        {
            throw new Rejection('merge_refused', 'Krok sloučení odmítl.');
        }
    }]));

    expect(merge($a, $from, $into)->rejectionCode(''))->toBe('merge_refused')
        ->and(People::load($a, $from)['identifiers'])->toBe(['phone:+420777000222'])
        ->and(People::load($a, $into)['identifiers'])->toBe(['phone:+420777000111'])
        ->and(People::count($a, 'person_merges'))->toBe(0);
});

it('událost sloučení nese jen ID, žádné osobní údaje', function () {
    [$a] = Companies::two();
    $into = People::messageFrom($a, '+420777000111');
    $from = mergeNamed($a, 'Pavel Novák', '+420777000222', 'Novák');
    People::run($a, new AddPersonIdentifier($from, 'email', 'pavel@example.cz'));

    merge($a, $from, $into);

    $events = People::events($a, 'person.merged');
    expect($events)->toBe([['type' => 'person.merged', 'aggregate_id' => $into, 'payload' => ['from_person_id' => $from]]])
        ->and(PersonalData::found($events, ['Pavel Novák', 'Novák', '+420777000222', '+420777000111', 'pavel@example.cz']))->toBe([]);
});

it('firma A nesloučí lidi firmy B a sloučení firmy B nevidí', function () {
    [$a, $b] = Companies::two();
    $ours = People::create($a, 'Jana Horáková', '+420777000111');
    $theirs = People::create($b, 'Jana H.', '+420777000222');
    $theirsToo = People::create($b, 'Petr Malý', '+420777000333');

    expect(fn () => merge($a, $theirs, $ours))->toThrow(ModelNotFoundException::class)
        ->and(fn () => merge($a, $ours, $theirs))->toThrow(ModelNotFoundException::class)
        ->and(fn () => merge($a, 'neni-uuid', $ours))->toThrow(ModelNotFoundException::class)
        ->and(merge($b, $theirs, $theirsToo)->ok())->toBeTrue()
        ->and(People::count($a, 'person_merges'))->toBe(0)
        ->and(CompanyContext::run($a->id, fn () => PersonMerge::currentId($theirs)))->toBe($theirs);
});

it('databáze odmítne sloučení s člověkem jiné firmy, se sebou i druhé sloučení téhož člověka', function () {
    [$a, $b] = Companies::two();
    $from = People::create($a, 'Jana Horáková', '+420777000111');
    $into = People::create($a, 'Jana H.', '+420777000222');
    $theirs = People::create($b, 'Petr Malý', '+420777000333');
    $row = fn (string $target) => new InsertRow('person_merges', ['id' => (string) Str::uuid7(), 'company_id' => $a->id, 'from_person_id' => $from, 'into_person_id' => $target, 'merged_by' => MERGE_TRADESMAN]);

    expect(fn () => People::run($a, $row($theirs)))->toThrow(QueryException::class, 'foreign key')
        ->and(fn () => People::run($a, $row($from)))->toThrow(QueryException::class, 'person_merges_distinct_check');
    People::run($a, $row($into));
    expect(fn () => People::run($a, $row($into)))->toThrow(QueryException::class, 'unique');
});
