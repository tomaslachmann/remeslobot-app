<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Tools\GetRecord\GetRecordTool;
use App\Domain\Assistant\Tools\ListRecords\ListRecordsTool;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Drawer\Records\RecordPage;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Drawer\Records\TextQuery;
use App\Domain\People\Actions\MergePersons;
use App\Domain\Rules\Actions\EndRule;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\PhoneTestMode;
use Tests\Support\Assistant\RecordTools;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rules;

/*
 * Druh záznamu `agreements` (#1618, story #194): Bára přečte dohody firmy v rozhovoru i při hledání, ze stejné knihy dohod
 * (`RuleBook`) jako přihrádka Dohody.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „co smíš sama?“ | výpis dohod o samostatnosti; bez nich prázdný výpis |
 * | „jaké máme dohody u Nováka?“ | dohody s rozsahem Novák a firma, ne dohody jiného člověka ani zakázky |
 * | dohody u zakázky | i dohody jejího zákazníka a firmy |
 * | čtení člověka a zakázky | `agreements_beyond_company`: jejich dohody (u zakázky i zákazníka), ne firmy ani jiného člověka; ukončená zmizí |
 * | firma „ptá se“ × Novák „sama“ | výpis nese obě a v řádku rozsah, podle kterého se pozná, která platí (konkrétnější přebíjí) |
 * | `person_id` a dohody role, skupiny | dohody role a skupiny člověka jsou ve výpisu |
 * | `person_id` sloučeného člověka | dohody toho, do koho byl sloučen |
 * | „mluvím jen já“ | výpis nese dohody firmy a člověka (brána z nich nepovolí nic) |
 * | verze dohody v řádcích stránky | kniha dohod se čte jednou na stránku, ne po řádku |
 * | ukončená a nahrazená dohoda | ve výpisu, hledání ani čtení není |
 * | hledání textem | najde větu dohody |
 * | detail | věta, rozsah, původ, id verze pro `end_rule`, druh a adresa toho, pro koho platí |
 * | firma B | dohody firmy A nevidí |
 * | zákazník, hovor | druh přes nástroje nedostane |
 */

uses(CleanDatabase::class);

beforeEach(fn () => TradesmanTurns::install());

/**
 * @template T
 *
 * @param  Closure(RecordKinds, Actor): T  $read
 * @return T
 */
function inAgreements(Appointments $scene, Closure $read): mixed
{
    return CompanyContext::run($scene->company->id, fn () => $read(app(RecordKinds::class), $scene->assistantFor()));
}

/**
 * @param  array<string, mixed>  $filters
 */
function agreementsListed(Appointments $scene, array $filters = []): RecordPage
{
    return inAgreements($scene, fn (RecordKinds $kinds, Actor $as) => $kinds->list($kinds->query('agreements', $filters), $as));
}

/**
 * @param  array<string, mixed>  $filters
 */
function agreementsFound(Appointments $scene, string $text, array $filters = []): RecordPage
{
    return inAgreements($scene, fn (RecordKinds $kinds, Actor $as) => $kinds->search(new TextQuery($text), $kinds->query('agreements', $filters), $as));
}

/** @return list<string> ID verzí na stránce, jak jdou za sebou */
function agreementIds(RecordPage $page): array
{
    return array_map(fn (RecordRow $row) => $row->address->id, $page->items);
}

it('„co smíš sama?“: výpis nese dohody o samostatnosti od nejnovější; věta, pod ní rozsah a od kdy platí; firma bez dohod má prázdný výpis', function () {
    $this->travelTo(Appointments::at('2026-11-04 09:00'));
    $scene = Appointments::scene();
    expect(agreementsListed($scene)->count)->toBe(0);

    $messages = Rules::id(Rules::agree($scene->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'alone', 'area' => 'messages']));
    $this->travelTo(Appointments::at('2026-11-04 10:00'));
    $money = Rules::id(Rules::agree($scene->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'ask', 'area' => 'money']));

    $listed = agreementsListed($scene);

    expect(agreementIds($listed))->toBe([$money, $messages])
        ->and($listed->count)->toBe(2)
        ->and($listed->items[1]->subtitle)->toBe('celá firma')
        ->and($listed->items[1]->title)->not->toBe(Rules::COMPOSED)->not->toBe('')
        ->and($listed->items[0]->toArray())->toMatchArray(['kind' => 'agreements', 'address' => "agreements/{$money}", 'date' => '2026-11-04T10:00:00+01:00'])
        ->and($listed->items[0]->toArray())->not->toHaveKeys(['origin', 'status']);
});

it('„jaké máme dohody u Nováka?“: dohody s rozsahem on a firma, ne dohody jiného člověka ani zakázky; u zakázky i dohody zákazníka', function () {
    $scene = Appointments::scene();
    $other = $scene->otherCustomer();
    $firm = Rules::id(Rules::agree($scene->company, 'tone', 'company', null, 'Zákazníkům vykám.'));
    $mine = Rules::id(Rules::agree($scene->company, 'never_initiate', 'person', $scene->customerId, Rules::COMPOSED, ['forbids' => true]));
    $theirs = Rules::id(Rules::agree($scene->company, 'never_initiate', 'person', $other->customerId, Rules::COMPOSED, ['forbids' => true]));
    $onJob = Rules::id(Rules::agree($scene->company, 'free', 'job', $scene->jobId, 'Tady tykám.'));

    expect(agreementIds(agreementsListed($scene, ['person_id' => $scene->customerId])))->toEqualCanonicalizing([$firm, $mine])
        ->and(agreementIds(agreementsListed($scene, ['person_id' => $other->customerId])))->toEqualCanonicalizing([$firm, $theirs])
        ->and(agreementIds(agreementsListed($scene, ['job_id' => $scene->jobId])))->toEqualCanonicalizing([$firm, $mine, $onJob])
        ->and(agreementIds(agreementsListed($scene, ['job_id' => $other->jobId])))->toEqualCanonicalizing([$firm, $theirs])
        // Zakázka někoho jiného než zadaný člověk nedá nic.
        ->and(agreementsListed($scene, ['person_id' => $other->customerId, 'job_id' => $scene->jobId])->count)->toBe(0)
        ->and(agreementIds(agreementsFound($scene, 'vykám', ['person_id' => $scene->customerId])))->toBe([$firm])
        ->and(agreementsListed($scene)->count)->toBe(4);
});

it('čtení člověka a zakázky nese dohody jen pro ně: ne dohody firmy ani jiného člověka; ukončená zmizí', function () {
    $this->travelTo(Appointments::at('2026-11-04 09:00'));
    $scene = Appointments::scene();
    $other = $scene->otherCustomer();
    Rules::agree($scene->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'do_and_tell', 'area' => 'messages']);
    $mine = Rules::id(Rules::agree($scene->company, 'autonomy', 'person', $scene->customerId, Rules::COMPOSED, ['level' => 'ask', 'area' => 'messages']));
    Rules::agree($scene->company, 'never_initiate', 'person', $other->customerId, Rules::COMPOSED, ['forbids' => true]);
    $onJob = Rules::id(Rules::agree($scene->company, 'free', 'job', $scene->jobId, 'Tady tykám.'));
    $read = fn (string $address): array => inAgreements($scene, fn (RecordKinds $kinds, Actor $as) => $kinds->readForModel($address, $as))['agreements_beyond_company'];

    $person = $read("people/{$scene->customerId}");
    $job = $read("jobs/{$scene->jobId}");
    $this->travelTo(Appointments::at('2026-11-04 10:00'));
    CompanyActions::run($scene->company, new EndRule($mine), actor: $scene->tradesman());

    expect(array_column($person, 'address'))->toBe(["agreements/{$mine}"])
        ->and($person[0]['sentence'])->toBe('Ve věcech o zprávách zákazníkům vlastními slovy se nejdřív zeptej.')
        ->and($person[0]['applies_to'])->not->toBe('celá firma')
        ->and(array_column($job, 'address'))->toEqualCanonicalizing(["agreements/{$mine}", "agreements/{$onJob}"])
        ->and($read("people/{$scene->customerId}"))->toBe([])
        ->and($read("people/{$other->customerId}"))->toHaveCount(1);
});

it('ukončená a nahrazená dohoda ve výpisu, hledání ani čtení není', function () {
    $this->travelTo(Appointments::at('2026-11-04 09:00'));
    $scene = Appointments::scene();
    $old = Rules::id(Rules::agree($scene->company, 'tone', 'company', null, 'Zákazníkům tykám.'));
    $this->travelTo(Appointments::at('2026-11-04 10:00'));
    $new = Rules::id(Rules::agree($scene->company, 'tone', 'company', null, 'Zákazníkům vykám.', supersedes: $old));
    $ended = Rules::id(Rules::agree($scene->company, 'never_initiate', 'person', $scene->customerId, Rules::COMPOSED, ['forbids' => true]));
    $this->travelTo(Appointments::at('2026-11-04 11:00'));
    expect(CompanyActions::run($scene->company, new EndRule($ended), actor: $scene->tradesman())->ok())->toBeTrue();

    expect(agreementIds(agreementsListed($scene)))->toBe([$new])
        ->and(agreementsListed($scene)->count)->toBe(1)
        ->and(agreementsFound($scene, 'tykám')->count)->toBe(0)
        ->and(agreementsFound($scene, 'nezahajuj')->count)->toBe(0)
        ->and(inAgreements($scene, fn (RecordKinds $kinds, Actor $as) => $kinds->read("agreements/{$old}", $as)))->toBeNull()
        ->and(inAgreements($scene, fn (RecordKinds $kinds, Actor $as) => $kinds->read("agreements/{$ended}", $as)))->toBeNull()
        ->and(inAgreements($scene, fn (RecordKinds $kinds, Actor $as) => $kinds->row("agreements/{$ended}", $as)))->toBeNull();
});

it('hledání najde větu dohody bez háčků i v jiném pořadí slov; stránkuje se od nejnovější s kurzorem', function () {
    $this->travelTo(Appointments::at('2026-11-04 09:00'));
    $scene = Appointments::scene();
    $ids = [];
    foreach (['Zákazníkům vykám.', 'Nabídky urguj po pěti dnech.', 'Faktury posílej v pátek.'] as $i => $sentence) {
        $this->travelTo(Appointments::at('2026-11-04 1'.$i.':00'));
        $ids[] = Rules::id(Rules::agree($scene->company, 'free', 'company', null, $sentence));
    }

    expect(agreementIds(agreementsFound($scene, 'urguj nabidky')))->toBe([$ids[1]])
        ->and(agreementsFound($scene, 'pátek faktury')->items[0]->title)->toBe('Faktury posílej v pátek.')
        ->and(agreementsFound($scene, 'záruka')->count)->toBe(0);

    $first = inAgreements($scene, fn (RecordKinds $kinds, Actor $as) => $kinds->list($kinds->query('agreements', [], null, 2), $as));
    $second = inAgreements($scene, fn (RecordKinds $kinds, Actor $as) => $kinds->list($kinds->query('agreements', [], null, 2, $first->nextCursor), $as));

    expect(agreementIds($first))->toBe([$ids[2], $ids[1]])
        ->and($first->count)->toBe(3)
        ->and(agreementIds($second))->toBe([$ids[0]])
        ->and($second->nextCursor)->toBeNull();
});

it('detail nese větu, rozsah, původ, id verze pro end_rule, druh a adresu toho, pro koho dohoda platí', function () {
    $this->travelTo(Appointments::at('2026-11-04 09:00'));
    $scene = Appointments::scene();
    $mine = Rules::id(Rules::agree($scene->company, 'never_initiate', 'person', $scene->customerId, Rules::COMPOSED, ['forbids' => true]));
    $firm = Rules::id(Rules::agree($scene->company, 'tone', 'company', null, 'Zákazníkům vykám.'));
    $read = fn (string $id) => inAgreements($scene, fn (RecordKinds $kinds, Actor $as) => $kinds->readForModel("agreements/{$id}", $as));

    expect($read($mine))->toMatchArray([
        'address' => "agreements/{$mine}", 'id' => $mine, 'sentence' => 'Sama nezahajuj zprávy.', 'origin' => 'sentence', 'enforced' => true,
        'kind' => 'never_initiate', 'scope_type' => 'person', 'scope' => "people/{$scene->customerId}", 'valid_from' => '2026-11-04T09:00:00+01:00',
    ])
        ->and($read($mine)['applies_to'])->toContain('+420 777 123 456')
        ->and($read($firm))->toMatchArray(['sentence' => 'Zákazníkům vykám.', 'enforced' => false, 'applies_to' => 'celá firma', 'scope_type' => 'company', 'scope' => null])
        ->and($read('019a0000-0000-7000-8000-000000000001'))->toBeNull();
});

it('firma B dohody firmy A nevidí ani ve výpisu, ani v hledání, ani ve čtení', function () {
    $a = Appointments::scene();
    $b = Appointments::scene(Companies::create('Novák instalace'), '777999888');
    $foreign = Rules::id(Rules::agree($a->company, 'tone', 'company', null, 'Zákazníkům vykám.'));
    $own = Rules::id(Rules::agree($b->company, 'tone', 'company', null, 'Zákazníkům tykám.'));

    expect(agreementIds(agreementsListed($b)))->toBe([$own])
        ->and(agreementsFound($b, 'vykám')->count)->toBe(0)
        ->and(agreementsListed($b, ['person_id' => $a->customerId])->count)->toBe(0)
        ->and(agreementsListed($b, ['job_id' => $a->jobId])->count)->toBe(0)
        ->and(inAgreements($b, fn (RecordKinds $kinds, Actor $as) => $kinds->read("agreements/{$foreign}", $as)))->toBeNull();
});

it('Bára dohody přečte nástroji: výpis i hledání bez druhu, čtení; druh je v přihrádce Dohody', function () {
    $scene = Appointments::scene();
    $id = Rules::id(Rules::agree($scene->company, 'tone', 'company', null, 'Zákazníkům vykám.'));
    BlindFake::knows($id, 'dohoda z výsledku výpisu a hledání v předchozích zprávách; čtení je samostatný tah, adresu z paměti nástrojů bere ToolMemoryDrawerTest');

    $listed = RecordTools::body(RecordTools::ask($scene, ListRecordsTool::NAME, ['kind' => 'agreements'])['text']);
    $found = RecordTools::body(RecordTools::ask($scene, SearchRecordsTool::NAME, ['query' => 'vykám'])['text']);
    $read = RecordTools::body(RecordTools::ask($scene, GetRecordTool::NAME, ['address' => "agreements/{$id}"])['text']);

    expect(array_column($listed['items'], 'title', 'address'))->toBe(["agreements/{$id}" => 'Zákazníkům vykám.'])
        ->and(array_column($found['items'], 'address'))->toBe(["agreements/{$id}"])
        ->and($found['counts']['agreements'])->toBe(1)
        ->and($read['record'])->toMatchArray(['id' => $id, 'sentence' => 'Zákazníkům vykám.'])
        ->and(app(TurnTools::class)->get(SearchRecordsTool::NAME)->definition()->description)->toContain('agreements (přihrádka agreements): person_id, job_id')
        ->and(app(RecordKinds::class)->get('agreements')->section())->toBe('agreements');
});

it('v tahu zákazníka ani v hovoru dohody přes nástroje nejdou: brána volání odmítne a nic se nepřečte', function (string $tool, array $input, AssistantMode $mode) {
    $scene = Appointments::scene();
    $id = Rules::id(Rules::agree($scene->company, 'tone', 'company', null, 'Zákazníkům vykám.'));
    Turns::registerTestModules();
    Proposals::registerTestModules();
    if ($mode === AssistantMode::Phone) {
        PhoneTestMode::register();
    }
    $input = array_map(fn (mixed $value) => $value === ':address' ? "agreements/{$id}" : $value, $input);
    BlindFake::knows($id, 'schválně adresa dohody, kterou tah nemá jak znát: brána volání odmítne, protože tah nástroj nemá');
    $model = FakeModel::swap([Reply::withToolCall($tool, $input, id: 'call_records'), Reply::withText('Zeptám se řemeslníka.'), ReplyTurns::forcedFails()]);

    Turns::run($scene->company, HoldTurns::room($scene), $mode);
    $result = RecordTools::results($model)[0];

    expect(array_column(Turns::all($scene->company), 'mode'))->toBe([$mode->value])
        ->and($result['error'])->toBeTrue()
        ->and($result['text'])->toBe("Nástroj {$tool} tu nemáš. Pokračuj bez něj.")
        ->and(Turns::steps($scene->company))->toContain('gate_decision:reject')->not->toContain('gate_decision:execute');
})->with([
    'hledání' => [SearchRecordsTool::NAME, ['query' => 'vykám', 'kinds' => ['agreements']]],
    'výpis' => [ListRecordsTool::NAME, ['kind' => 'agreements']],
    'čtení' => [GetRecordTool::NAME, ['address' => ':address']],
])->with(['zákazník' => AssistantMode::Customer, 'hovor' => AssistantMode::Phone]);

it('firma „ptá se“ a Novák „sama“ u téže oblasti: výpis nese obě, každá se svým rozsahem v řádku; platí konkrétnější a brána ji použije', function () {
    $this->travelTo(Appointments::at('2026-11-04 09:00'));
    $scene = Appointments::scene();
    $firm = Rules::id(Rules::agree($scene->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'ask', 'area' => 'money']));
    $mine = Rules::id(Rules::agree($scene->company, 'autonomy', 'person', $scene->customerId, Rules::COMPOSED, ['level' => 'alone', 'area' => 'money']));

    $rows = collect(agreementsListed($scene, ['person_id' => $scene->customerId])->items)->keyBy(fn (RecordRow $row) => $row->address->id);

    expect($rows->keys()->all())->toEqualCanonicalizing([$firm, $mine])
        ->and($rows[$firm]->subtitle)->toBe('celá firma')
        ->and($rows[$mine]->subtitle)->not->toBe('celá firma')->not->toBe('')
        ->and(Rules::inEffect($scene->company, 'autonomy', Rules::customer($scene->customerId))?->versionId)->toBe($mine);
});

it('person_id: dohody role a skupiny člověka jsou ve výpisu, cizí role a skupiny ne', function () {
    $scene = Appointments::scene();
    $role = Rules::id(Rules::agree($scene->company, 'never_initiate', 'role', 'customer', Rules::COMPOSED, ['forbids' => true]));
    $group = Rules::id(Rules::agree($scene->company, 'never_initiate', 'group', 'new', Rules::COMPOSED, ['forbids' => true]));
    $foreignRole = Rules::id(Rules::agree($scene->company, 'never_initiate', 'role', 'shop', Rules::COMPOSED, ['forbids' => true]));
    $foreignGroup = Rules::id(Rules::agree($scene->company, 'never_initiate', 'group', 'regular', Rules::COMPOSED, ['forbids' => true]));

    $ids = agreementIds(agreementsListed($scene, ['person_id' => $scene->customerId]));

    expect($ids)->toContain($role, $group)->not->toContain($foreignRole, $foreignGroup)
        ->and(agreementIds(agreementsListed($scene, ['job_id' => $scene->jobId])))->toContain($role, $group)->not->toContain($foreignRole, $foreignGroup);
});

it('person_id sloučeného člověka: dohody toho, do koho byl sloučen', function () {
    $scene = Appointments::scene();
    $into = People::create($scene->company, 'Jana Horáková', '+420602000111');
    $mine = Rules::id(Rules::agree($scene->company, 'never_initiate', 'person', $into, Rules::COMPOSED, ['forbids' => true]));
    $firm = Rules::id(Rules::agree($scene->company, 'tone', 'company', null, 'Zákazníkům vykám.'));
    expect(CompanyActions::run($scene->company, new MergePersons($scene->customerId, $into), actor: Actor::tradesman($scene->company->id, (string) Str::uuid7()))->ok())->toBeTrue();

    expect(agreementIds(agreementsListed($scene, ['person_id' => $scene->customerId])))->toEqualCanonicalizing([$mine, $firm]);
});

it('zákazník „mluvím jen já“: výpis dá dohody firmy a jeho (brána z nich nepovolí nic, řádky jen říkají, co je zapsáno)', function () {
    $scene = Appointments::scene();
    $firm = Rules::id(Rules::agree($scene->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'alone', 'area' => 'messages']));
    $mine = Rules::id(Rules::agree($scene->company, 'autonomy', 'person', $scene->customerId, Rules::COMPOSED, ['level' => 'alone', 'area' => 'messages']));
    CompanyActions::run($scene->company, new RunStatement("update persons set reply_mode = 'silent' where id = ?", [$scene->customerId]));

    expect(agreementIds(agreementsListed($scene, ['person_id' => $scene->customerId])))->toEqualCanonicalizing([$firm, $mine]);
});

it('stránka dohod nečte knihu dohod po řádku: počet čtení verzí dohod nezávisí na počtu řádků', function () {
    $scene = Appointments::scene();
    $queries = function () use ($scene): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        agreementsListed($scene);
        DB::disableQueryLog();

        // Popisek rozsahu čte RuleBook sám po dohodě (TODO(#119) výkon); počítá se čtení verzí dohod, to řádky nesmí opakovat.
        return count(array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains((string) $query['query'], 'from "rule_versions"')));
    };
    Rules::agree($scene->company, 'free', 'company', null, 'Zákazníkům vykám.');
    $few = $queries();
    foreach (['Nabídky urguj po pěti dnech.', 'Faktury posílej v pátek.', 'Po sedmé nevolej.'] as $sentence) {
        Rules::agree($scene->company, 'free', 'company', null, $sentence);
    }

    expect($queries())->toBe($few);
});
