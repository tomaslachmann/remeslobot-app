<?php

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\BusinessRegister\BusinessAddress;
use App\Domain\Company\Company;
use App\Domain\Jobs\Actions\CreateJob;
use App\Domain\Memories\Actions\RememberMemory;
use App\Domain\People\Actions\AddPersonIdentifier;
use App\Domain\People\Actions\AddPersonRole;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\People\Actions\MergePersons;
use App\Domain\People\Actions\NamePerson;
use App\Domain\People\Actions\RecordPersonNameForms;
use App\Domain\People\Actions\RecordUnverifiedContact;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\People\Actions\SetPersonBillingDetails;
use App\Domain\People\Actions\SetPreferredChannel;
use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Erasure\ErasureSteps;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\People\Person;
use App\Domain\People\Roles\PersonRole;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\Issuing;
use Tests\Support\People;
use Tests\Support\PersonalData;

/*
 * Šev 1 (#296, díl A): výmaz osobních údajů člověka přes `Actions::run`.
 *
 * | Data | Po výmazu |
 * |---|---|
 * | jméno, tvary, kontakty, fakturační údaje, i u lidí sloučených do něj | vyprázdněné nebo smazané |
 * | log událostí | beze změny, přibudou jen události výmazu bez osobních údajů |
 * | vystavený doklad | beze změny |
 * | zápis k vymazanému člověku | `person_erased`, nic se nevrátí |
 * | člověk jiné firmy | 404, beze změny |
 */

const ERASE_TRADESMAN = '0190a000-0000-7000-8000-000000000001';

const ERASE_FORMS = ['short_name' => 'Horáková', 'initial' => 'H', 'genitive' => 'Horákové', 'dative' => 'Horákové', 'accusative' => 'Horákovou', 'instrumental' => 'Horákovou', 'gender' => 'female'];

const ERASE_PERSONAL = ['Jana Horáková', 'paní Jano', 'Horákové', 'Horákovou', '+420777000111', '+420602111222', 'jana@example.cz', 'soukroma@example.cz', 'Horáková interiéry', 'Lipová', 'Kolín', '08812349', 'CZ08812349'];

function erase(Company $company, string $personId, ?Actor $actor = null): Result
{
    return CompanyActions::run($company, new ErasePerson($personId), actor: $actor ?? Actor::tradesman($company->id, ERASE_TRADESMAN));
}

/** Člověk se vším, co o něm modul lidí drží. */
function erasablePerson(Company $company, string $phone, string $email): string
{
    $id = People::create($company, 'Jana Horáková', $phone);
    $version = fn (): int => People::load($company, $id)['person']->version;
    foreach ([
        new NamePerson($id, 'Jana Horáková', ERASE_FORMS, 'paní Jano'),
        new AddPersonIdentifier($id, 'email', $email),
        new RecordUnverifiedContact($id, null, ['phone' => '+420602111222']),
        new SetContactRefusal($id, true),
    ] as $action) {
        expect(People::run($company, $action)->ok())->toBeTrue($action::class);
    }
    $billing = SetPersonBillingDetails::withoutSignature($id, 'Horáková interiéry', new BusinessAddress('Lipová', '12', 'Kolín', '28002', 'CZ'), '08812349', 'CZ08812349', $version());
    expect(People::run($company, $billing)->ok())->toBeTrue('fakturační údaje');

    return $id;
}

/** Řádky lidí a jejich identifikátorů, jak leží v databázi firmy. */
function erasureRows(Company $company): array
{
    return CompanyContext::run($company->id, fn () => [
        'persons' => DB::table('persons')->orderBy('id')->get()->map(fn (object $row) => (array) $row)->all(),
        'identifiers' => DB::table('person_identifiers')->orderBy('id')->get()->map(fn (object $row) => (array) $row)->all(),
    ]);
}

it('výmaz vyprázdní všechny osobní údaje člověka i toho, kdo se do něj sloučil, a nechá kostru', function () {
    [$a] = Companies::two();
    $first = erasablePerson($a, '+420777000111', 'jana@example.cz');
    $second = erasablePerson($a, '+420777000222', 'soukroma@example.cz');
    $into = People::create($a, 'Jana Horáková', '+420777000333');
    People::merge($a, $first, $second);
    People::merge($a, $second, $into);
    $needles = [...ERASE_PERSONAL, '+420777000222', '+420777000333'];
    expect(PersonalData::found(erasureRows($a), $needles))->not->toBe([]);
    $version = People::load($a, $into)['person']->version;

    $result = erase($a, strtoupper($into));

    $kept = People::load($a, $into);
    expect($result->ok())->toBeTrue($result->reason ?? '')
        ->and($result->data)->toEqual(['person_id' => $into, 'erased' => true, 'version' => $version + 1])
        ->and(PersonalData::found(erasureRows($a), $needles))->toBe([])
        ->and($kept['identifiers'])->toBe([])
        ->and($kept['roles'])->toBe(['customer'])
        ->and($kept['person']->contact_refused)->toBeTrue()
        ->and($kept['person']->shownName())->toBeNull();
    foreach ([$first, $second, $into] as $id) {
        expect(People::load($a, $id)['person']->erased_at)->not->toBeNull();
    }
});

it('výmaz se netkne jiného člověka firmy ani stejného čísla v jiné firmě', function () {
    [$a, $b] = Companies::two();
    $erased = erasablePerson($a, '+420777000111', 'jana@example.cz');
    $other = erasablePerson($a, '+420777000222', 'jina@example.cz');
    erasablePerson($b, '+420777000111', 'jana@example.cz');
    $otherBefore = [People::load($a, $other)['person']->getAttributes(), People::load($a, $other)['identifiers']];
    $theirsBefore = erasureRows($b);

    expect(erase($a, $erased)->ok())->toBeTrue()
        ->and([People::load($a, $other)['person']->getAttributes(), People::load($a, $other)['identifiers']])->toBe($otherBefore)
        ->and(erasureRows($b))->toBe($theirsBefore);
});

it('firma A nevymaže člověka firmy B: 404 a nic se nezmění', function () {
    [$a, $b] = Companies::two();
    $theirs = erasablePerson($b, '+420777000111', 'jana@example.cz');
    $before = erasureRows($b);

    expect(fn () => erase($a, $theirs))->toThrow(ModelNotFoundException::class)
        ->and(fn () => erase($a, 'neni-uuid'))->toThrow(ModelNotFoundException::class)
        ->and(erasureRows($b))->toBe($before);
});

it('log událostí zůstane a přibudou jen události bez osobních údajů', function () {
    [$a] = Companies::two();
    $id = erasablePerson($a, '+420777000111', 'jana@example.cz');
    $before = People::events($a, '');

    erase($a, $id);

    $events = People::events($a, '');
    $added = array_slice($events, count($before));
    expect(array_slice($events, 0, count($before)))->toBe($before)
        ->and(array_column($added, 'type'))->toBe(['person.identifier_removed', 'person.identifier_removed', 'person.erased'])
        ->and($added[2])->toBe(['type' => 'person.erased', 'aggregate_id' => $id, 'payload' => []])
        ->and(PersonalData::found($added, ERASE_PERSONAL))->toBe([]);
});

it('vystavený doklad se výmazem odběratele nezmění', function () {
    [$a] = Companies::two();
    $issued = Issuing::issue($a, [Issuing::freeRow()]);
    expect($issued->ok())->toBeTrue($issued->reason ?? '');
    $rows = fn (): array => CompanyContext::run($a->id, fn () => [DB::table('documents')->get()->all(), DB::table('document_lines')->orderBy('id')->get()->all()]);
    $before = $rows();
    $customer = CompanyContext::run($a->id, fn () => Person::query()->sole()->id);

    expect(PersonalData::found($before, ['Jan Novák']))->toContain('Jan Novák')
        ->and(erase($a, $customer)->ok())->toBeTrue()
        ->and($rows())->toEqual($before);
});

it('opakovaný výmaz nic nezmění a sloučeného vymazat nejde, jen výsledného', function () {
    [$a] = Companies::two();
    $from = People::create($a, 'Jana H.', '+420777000222');
    $into = People::create($a, 'Jana Horáková', '+420777000111');
    People::merge($a, $from, $into);

    $refused = erase($a, $from);
    expect($refused->rejectionCode(''))->toBe(UnmergedPerson::MERGED)
        ->and($refused->data['person_id'])->toBe($into)
        ->and(People::load($a, $from)['person']->display_name)->toBe('Jana H.');

    erase($a, $into);
    $before = [erasureRows($a), People::events($a)];
    $again = erase($a, $into);
    expect($again->ok())->toBeTrue()
        ->and($again->data['erased'])->toBeFalse()
        ->and([erasureRows($a), People::events($a)])->toBe($before);
});

it('vymaže ho řemeslník nebo systém; Bára sama ani zákazník ne', function () {
    [$a] = Companies::two();
    $id = People::create($a, 'Jana Horáková', '+420777000111');
    $member = Companies::user();
    Companies::addMember($a, $member);

    expect(erase($a, $id, Actor::assistantFor($a->id, $member->id))->rejectionCode(''))->toBe('tradesman_only')
        ->and(erase($a, $id, Actor::customerLink($a->id, $id))->rejectionCode(''))->toBe('forbidden_for_customer')
        ->and(People::load($a, $id)['person']->display_name)->toBe('Jana Horáková')
        ->and(erase($a, $id, Actor::system($a->id))->ok())->toBeTrue();
});

it('zápis k vymazanému člověku se odmítne a nic se mu nevrátí', function (Closure $action) {
    [$a] = Companies::two();
    $id = erasablePerson($a, '+420777000111', 'jana@example.cz');
    $living = People::create($a, 'Petr Malý', '+420777000444');
    erase($a, $id);
    $before = [erasureRows($a), People::events($a, '')];

    $result = CompanyActions::run($a, $action($id, $living, People::load($a, $id)['person']->version), actor: Actor::tradesman($a->id, ERASE_TRADESMAN));

    expect($result->outcome)->toBe(Outcome::Rejected)
        ->and($result->rejectionCode(''))->toBe(UnmergedPerson::ERASED)
        ->and([erasureRows($a), People::events($a, '')])->toBe($before);
})->with([
    'jméno' => [fn (string $id) => new NamePerson($id, 'Jana Horáková', ERASE_FORMS)],
    'pozdní tvary jména' => [fn (string $id) => new RecordPersonNameForms($id, ERASE_FORMS)],
    'identifikátor' => [fn (string $id) => new AddPersonIdentifier($id, 'phone', '+420777000111')],
    'neověřený kontakt' => [fn (string $id) => new RecordUnverifiedContact($id, null, ['email' => 'jana@example.cz'])],
    'fakturační údaje' => [fn (string $id, string $living, int $version) => SetPersonBillingDetails::withoutSignature($id, null, null, '08812349', null, $version)],
    'přání kanálu' => [fn (string $id) => new SetPreferredChannel($id, 'sms')],
    'role' => [fn (string $id) => new AddPersonRole($id, PersonRole::Shop)],
    'paměť' => [fn (string $id) => new RememberMemory('person', $id, 'fact', 'Má rád kávu.', 'said')],
    'zakázka' => [fn (string $id) => new CreateJob($id, 'Koupelna')],
    'sloučení živého do něj' => [fn (string $id, string $living) => new MergePersons($living, $id)],
    'sloučení do živého' => [fn (string $id, string $living) => new MergePersons($id, $living)],
]);

it('databáze osobní údaj vymazanému člověku nepustí, ani mimo stráž', function (string $assignment) {
    [$a] = Companies::two();
    $id = People::create($a, 'Jana Horáková', '+420777000111');
    erase($a, $id);

    expect(fn () => CompanyActions::run($a, new RunStatement("update persons set {$assignment} where id = ?", [$id])))
        ->toThrow(QueryException::class, 'persons_erased_empty_check');
})->with([
    "display_name = 'Jana'", "vocative = 'paní Jano'", "unverified_contacts = '{\"email\": \"jana@example.cz\"}'", "billing_name = 'Horáková'", "billing_street = 'Lipová'",
    "billing_building_number = '12'", "billing_city = 'Kolín'", "billing_postal_code = '28002'", "billing_country = 'CZ'", "ico = '08812349'", "dic = 'CZ08812349'",
]);

it('další zpráva z vymazaného čísla založí nového člověka', function () {
    [$a] = Companies::two();
    $id = People::create($a, 'Jana Horáková', '+420777000111');
    erase($a, $id);

    $new = People::messageFrom($a, '+420777000111');

    expect($new)->not->toBe($id)
        ->and(People::load($a, $id)['identifiers'])->toBe([])
        ->and(People::load($a, $new)['person']->display_name)->toBeNull();
});

it('krok výmazu dostane člověka ještě s identifikátory a ID všech sloučených', function () {
    [$a] = Companies::two();
    $first = People::create($a, 'J. H.', '+420777000333');
    $second = People::create($a, 'Jana H.', '+420777000222');
    $into = People::create($a, 'Jana Horáková', '+420777000111');
    People::merge($a, $first, $second);
    People::merge($a, $second, $into);
    $step = new class implements ErasureStep
    {
        public ?string $name = null;

        /** @var list<string> */
        public array $phones = [];

        /** @var list<string> */
        public array $personIds = [];

        public function name(): string
        {
            return 'recording';
        }

        public function erase(ActionContext $context, Person $person, array $personIds): void
        {
            $this->name = $person->display_name;
            $this->phones = $person->identifiers()->orderBy('value_normalized')->pluck('value_normalized')->all();
            $this->personIds = $personIds;
        }
    };
    app()->instance(ErasureSteps::class, new ErasureSteps([$step]));

    expect(erase($a, $into)->ok())->toBeTrue()
        ->and($step->name)->toBe('Jana Horáková')
        ->and($step->phones)->toBe(['+420777000111', '+420777000222', '+420777000333'])
        ->and($step->personIds)->toEqualCanonicalizing([$into, $second, $first]);
});

it('odmítnutí kteréhokoli kroku vrátí celý výmaz, nic se nesmaže napůl', function () {
    [$a] = Companies::two();
    $id = erasablePerson($a, '+420777000111', 'jana@example.cz');
    $before = [erasureRows($a), People::events($a)];
    $step = fn (string $name, string $sql) => new class($name, $sql) implements ErasureStep
    {
        public function __construct(private string $name, private string $sql) {}

        public function name(): string
        {
            return $this->name;
        }

        public function erase(ActionContext $context, Person $person, array $personIds): void
        {
            $this->sql === '' ? throw new Rejection('erasure_refused', 'Krok výmazu odmítl.') : DB::statement($this->sql);
        }
    };
    app()->instance(ErasureSteps::class, new ErasureSteps([$step('deleting', 'delete from person_identifiers'), $step('refusing', '')]));

    expect(erase($a, $id)->rejectionCode(''))->toBe('erasure_refused')
        ->and([erasureRows($a), People::events($a)])->toBe($before);
});
