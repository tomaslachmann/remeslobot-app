<?php

use App\Domain\Ai\Effort;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Text;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Context\PersonaBrief;
use App\Domain\Assistant\StructuredTurns;
use App\Domain\Company\Persona\AssistantGender;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\Dictation\Passes\DictationPasses;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Dictation\DictationApi;
use Tests\Support\Dictation\DictationCorrections;
use Tests\Support\Dictation\DictationReplies;
use Tests\Support\People;
use Tests\Support\Persona\FixedPersonas;

/*
 * Diktát přes API (#268, ADR 0042, návrh §3.1): okna se zpracují sériově podle `seq`, POST okna
 * vrací stav slotů synchronně (kontrakt pro relé #108), po 40 oknech nebo 3 minutách živost
 * končí a blok dokončí finální průchod. Model je fake; skutečný model měří eval (#107).
 * Se skutečným commitem: tah zapisuje deník na spojení `pgsql_log`, které firmu z obalující
 * transakce testu nevidí.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    ['token' => $this->token, 'company' => $this->company, 'user' => $user] = CompanyDetailsApi::owner($this);
    $this->userId = $user->id;
});

/**
 * Slot `$key` z odpovědi okna nebo konce.
 *
 * @param  TestResponse<Response>  $response
 * @return array<string, mixed>|null
 */
function dictationSlot(TestResponse $response, string $key): ?array
{
    /** @var list<array<string, mixed>> $slots */
    $slots = $response->json('slots');

    return collect($slots)->firstWhere('slot', $key);
}

/** První zpráva otázky průchodu jako JSON (`final_pass`, `segments`). */
function dictationMessage(Prompt $prompt): array
{
    $text = $prompt->messages[0]->content[0];

    return json_decode($text instanceof Text ? $text->text : '', true, flags: JSON_THROW_ON_ERROR);
}

/** @return list<array{slot: string, discard_reason: string}> zahozené položky tahů diktátu */
function dictationDiscards(string $company): array
{
    return CompanyContext::run($company, fn () => DB::connection(Connections::LOG)->table('assistant_turn_steps')->where('kind', 'discard')->orderBy('created_at')->orderBy('seq')
        ->get(['slot', 'discard_reason'])->map(fn (object $step) => (array) $step)->all(), Connections::LOG);
}

it('POST okna vrací stav slotů synchronně: druh věty a komu hned po okně', function () {
    $novak = People::create(Companies::find($this->company), 'Jan Novák', '+420601123456');
    $who = ['kind' => 'person', 'person_id' => $novak, 'said' => 'Novák'];
    $model = FakeModel::swap([DictationReplies::router('appointment', $who)]);
    $id = DictationApi::started($this, $this->token, $this->company);

    $response = DictationApi::window($this, $this->token, $this->company, $id, 1, ['zaměření u Nováka']);

    $response->assertOk()->assertJson([
        'id' => $id, 'sentence_kind' => 'appointment', 'rows' => [], 'live' => true, 'finished' => false, 'last_seq' => 1, 'outcome' => 'processed', 'questions' => [],
    ]);
    expect(dictationSlot($response, 'who'))->toMatchArray(['state' => 'candidate', 'value' => $who])
        ->and(array_column($response->json('slots'), 'slot'))->toBe(['who'])
        ->and($model->remaining())->toBe(0)
        ->and($model->prompts()[0]->effort)->toBe(Effort::Low)
        ->and(dictationMessage($model->prompts()[0]))->toBe(['final_pass' => false, 'segments' => [['segment_id' => 's1', 'text' => 'zaměření u Nováka', 'new' => true]]]);
    ApiContract::matches($response, 'POST', DictationApi::WINDOW);
});

it('začátek diktátu vrátí prázdný blok a bez klíče z telefonu je odmítnutí', function () {
    $response = DictationApi::start($this, $this->token, $this->company);

    $response->assertOk()->assertJson(['sentence_kind' => null, 'rows' => [], 'slots' => [], 'live' => true, 'finished' => false, 'last_seq' => 0, 'outcome' => null, 'questions' => []]);
    ApiContract::matches($response, 'POST', DictationApi::START);
    $this->withToken($this->token)->postJson("/api/companies/{$this->company}/dictations")->assertStatus(422);
});

it('okno s nižším nebo stejným seq, než je poslední přijaté, se zahodí bez modelu a vrátí platný stav', function () {
    $model = FakeModel::swap([
        DictationReplies::router('appointment', null),
        DictationReplies::appointment(['changes' => [['slot' => 'about', 'value' => DictationReplies::about('koupelna')]]]),
    ]);
    $id = DictationApi::started($this, $this->token, $this->company);
    DictationApi::window($this, $this->token, $this->company, $id, 1, ['zaměření'])->assertOk();
    DictationApi::window($this, $this->token, $this->company, $id, 3, ['zaměření', 'koupelna'])->assertJsonPath('outcome', 'processed');

    $older = DictationApi::window($this, $this->token, $this->company, $id, 2, ['zaměření', 'koupelna', 'ne, kuchyň']);
    $repeated = DictationApi::window($this, $this->token, $this->company, $id, 3, ['zaměření', 'koupelna']);

    foreach ([$older, $repeated] as $stale) {
        $stale->assertOk()->assertJson(['outcome' => 'stale', 'last_seq' => 3]);
        expect(dictationSlot($stale, 'about')['value'])->toBe(DictationReplies::about('koupelna'));
    }
    expect($model->prompts())->toHaveCount(2)
        ->and(CompanyContext::run($this->company, fn () => DB::table('dictation_segments')->orderBy('position')->pluck('segment_id')->all()))->toBe(['s1', 's2'])
        ->and(CompanyContext::run($this->company, fn () => DB::table('dictation_windows')->orderBy('seq')->pluck('seq')->all()))->toBe([1, 3]);

    // Segment zahozeného okna přijde s dalším oknem a model ho dostane jako nový.
    $model->push(DictationReplies::appointment());
    DictationApi::window($this, $this->token, $this->company, $id, 4, ['zaměření', 'koupelna', 'ne, kuchyň'])->assertJsonPath('outcome', 'processed');
    expect(array_column(dictationMessage($model->prompts()[2])['segments'], 'new', 'segment_id'))->toBe(['s1' => false, 's2' => false, 's3' => true]);
});

it('po 40 oknech živost končí: další okno model nezpracuje a konec spustí finální průchod přes celý diktát', function () {
    $model = FakeModel::swap([DictationReplies::router('appointment', null), ...array_fill(0, 39, DictationReplies::appointment())]);
    $id = DictationApi::started($this, $this->token, $this->company);
    $texts = [];
    foreach (range(1, 40) as $seq) {
        $texts[] = "část {$seq}";
        $last = DictationApi::window($this, $this->token, $this->company, $id, $seq, $texts)->assertJsonPath('outcome', 'processed');
    }
    $texts[] = 'k čemu: koupelna';

    $late = DictationApi::window($this, $this->token, $this->company, $id, 41, $texts);

    expect($last->json('live'))->toBeFalse();
    $late->assertOk()->assertJson(['outcome' => 'not_live', 'live' => false, 'last_seq' => 41]);
    expect($model->prompts())->toHaveCount(40)
        ->and(dictationSlot($late, 'about'))->toBeNull();

    $model->push(DictationReplies::appointment(['changes' => [['slot' => 'about', 'value' => DictationReplies::about('koupelna')]]]));
    $finished = DictationApi::finish($this, $this->token, $this->company, $id);

    $finished->assertOk()->assertJson(['finished' => true, 'live' => false, 'outcome' => null]);
    $final = $model->prompts()[40];
    expect(dictationSlot($finished, 'about')['value'])->toBe(DictationReplies::about('koupelna'))
        ->and($final->effort)->toBe(Effort::Medium)
        ->and(dictationMessage($final)['final_pass'])->toBeTrue()
        ->and(array_column(dictationMessage($final)['segments'], 'segment_id'))->toHaveCount(41);
    ApiContract::matches($finished, 'POST', DictationApi::FINISH);
});

it('po 3 minutách od začátku živost končí i před 40 okny', function () {
    $this->travelTo('2026-11-09 08:00:00');
    $model = FakeModel::swap([DictationReplies::router('appointment', null), DictationReplies::appointment()]);
    $id = DictationApi::started($this, $this->token, $this->company);
    DictationApi::window($this, $this->token, $this->company, $id, 1, ['zaměření'])->assertJsonPath('outcome', 'processed');
    $this->travelTo('2026-11-09 08:02:59');
    DictationApi::window($this, $this->token, $this->company, $id, 2, ['zaměření', 'v pondělí'])->assertJsonPath('outcome', 'processed');
    $this->travelTo('2026-11-09 08:03:00');

    $late = DictationApi::window($this, $this->token, $this->company, $id, 3, ['zaměření', 'v pondělí', 'koupelna']);

    $late->assertOk()->assertJson(['outcome' => 'not_live', 'live' => false]);
    expect($model->prompts())->toHaveCount(2);
    $model->push(DictationReplies::appointment(['changes' => [['slot' => 'about', 'value' => DictationReplies::about('koupelna')]], 'remainder' => 'a zavolat Petrovi']));
    DictationApi::finish($this, $this->token, $this->company, $id)->assertOk()->assertJsonPath('finished', true);
    expect(dictationMessage($model->prompts()[2])['final_pass'])->toBeTrue()
        // Každé okno nese živost a výsledek; zbytek finálního průchodu zůstane u diktátu.
        ->and(CompanyContext::run($this->company, fn () => DB::table('dictation_windows')->orderBy('seq')->get(['seq', 'live', 'outcome'])->map(fn ($w) => [(int) $w->seq, (bool) $w->live, $w->outcome])->all()))
        ->toBe([[1, true, 'processed'], [2, true, 'processed'], [3, false, 'not_live']])
        ->and(CompanyContext::run($this->company, fn () => DB::table('dictations')->value('remainder')))->toBe('a zavolat Petrovi');
});

it('zahozené položky převodu výstupu i stabilizátoru zapíše tah', function () {
    FakeModel::swap([
        DictationReplies::router('appointment', ['kind' => 'person', 'person_id' => 'neznamy-clovek', 'said' => 'Novák']),
        DictationReplies::appointment(['corrections' => [['slots' => ['about'], 'segment_id' => 's2', 'from' => 0, 'to' => 3]]]),
    ]);
    $id = DictationApi::started($this, $this->token, $this->company);

    $first = DictationApi::window($this, $this->token, $this->company, $id, 1, ['zaměření u Nováka'])->assertOk();
    DictationApi::window($this, $this->token, $this->company, $id, 2, ['zaměření u Nováka', 'ne, kuchyň'])->assertOk();

    expect(dictationSlot($first, 'who'))->toBeNull()
        ->and(dictationDiscards($this->company))->toBe([
            ['slot' => 'who', 'discard_reason' => 'unknown_reference'],
            ['slot' => 'about', 'discard_reason' => 'correction_without_change'],
        ]);
});

it('po domluvení je z nejasného slotu i z opravy se dvěma sloty otázka', function () {
    $options = [['kind' => 'new_person', 'said' => 'Novák'], ['kind' => 'new_person', 'said' => 'Dvořák']];
    $model = FakeModel::swap([
        DictationReplies::router('appointment', null),
        DictationReplies::appointment(['changes' => [DictationCorrections::SURVEY], 'questions' => [['slot' => 'who', 'question' => 'Novák, nebo Dvořák?', 'options' => $options]]]),
        DictationReplies::appointment(['corrections' => [['slots' => ['who', 'about'], 'segment_id' => 's3', 'from' => 4, 'to' => 20]]]),
        DictationReplies::appointment(),
    ]);
    $id = DictationApi::started($this, $this->token, $this->company);
    DictationApi::window($this, $this->token, $this->company, $id, 1, ['zaměření'])->assertOk();
    DictationApi::window($this, $this->token, $this->company, $id, 2, ['zaměření', 'u Nováka'])->assertOk();
    $running = DictationApi::window($this, $this->token, $this->company, $id, 3, ['zaměření', 'u Nováka', 'ne, kuchyň u Dvořáka']);

    $finished = DictationApi::finish($this, $this->token, $this->company, $id);

    $running->assertJsonPath('questions', []);
    $finished->assertOk()->assertJsonPath('questions', [
        ['slots' => ['who'], 'question' => 'Novák, nebo Dvořák?', 'options' => $options, 'correction' => null],
        [
            'slots' => ['who', 'about'],
            'question' => 'Slyšela jsem „kuchyň u Dvořáka“, ale nevím, čeho se to týká. Mám změnit komu, nebo k čemu?',
            'options' => [['slot' => 'who', 'value' => null, 'cleared' => false], ['slot' => 'about', 'value' => null, 'cleared' => false]],
            'correction' => ['segment_id' => 's3', 'from' => 4, 'to' => 20],
        ],
    ]);
    expect($model->remaining())->toBe(0)
        ->and(array_column(dictationDiscards($this->company), 'discard_reason'))->toBe(['correction_multiple_slots', 'correction_multiple_slots']);
    ApiContract::matches($finished, 'POST', DictationApi::FINISH);
});

it('opakovaný konec vrátí, jak diktát skončil, a okno po konci je odmítnutí', function () {
    $model = FakeModel::swap([DictationReplies::router('appointment', null), DictationReplies::appointment()]);
    $id = DictationApi::started($this, $this->token, $this->company);
    DictationApi::window($this, $this->token, $this->company, $id, 1, ['zaměření']);
    $first = DictationApi::finish($this, $this->token, $this->company, $id)->assertOk();

    $again = DictationApi::finish($this, $this->token, $this->company, $id);

    $again->assertOk()->assertExactJson($first->json());
    DictationApi::window($this, $this->token, $this->company, $id, 2, ['zaměření', 'v pondělí'])
        ->assertStatus(422)->assertJson(['code' => 'dictation_finished']);
    expect($model->prompts())->toHaveCount(2);
});

it('selhání modelu okno nepřijme: tah skončí chybou a stejné okno projde znovu', function () {
    FakeModel::swap([fn () => throw ModelFailed::because('Výpadek poskytovatele.'), DictationReplies::router('appointment', null)]);
    $id = DictationApi::started($this, $this->token, $this->company);

    DictationApi::window($this, $this->token, $this->company, $id, 1, ['zaměření'])->assertStatus(500);
    $retried = DictationApi::window($this, $this->token, $this->company, $id, 1, ['zaměření']);

    $retried->assertOk()->assertJson(['outcome' => 'processed', 'last_seq' => 1, 'sentence_kind' => 'appointment']);
    expect(CompanyContext::run($this->company, fn () => DB::connection(Connections::LOG)->table('assistant_turns')->pluck('state')->sort()->values()->all(), Connections::LOG))
        ->toBe(['done', 'failed']);
});

it('NUL ve strukturované odpovědi je selhání modelu, ne neplatný vstup relé', function () {
    $this->travelTo('2026-11-09 08:00:00');
    $novak = People::create(Companies::find($this->company), 'Jan Novák', '+420601123456');
    $model = FakeModel::swap([
        DictationReplies::router('appointment', ['kind' => 'person', 'person_id' => $novak, 'said' => "No\0vák"]),
        DictationReplies::router('appointment', null),
    ]);
    $id = DictationApi::started($this, $this->token, $this->company);

    DictationApi::window($this, $this->token, $this->company, $id, 1, ['zaměření u Nováka'])->assertStatus(500);
    DictationApi::window($this, $this->token, $this->company, $id, 1, ['zaměření u Nováka'])
        ->assertOk()->assertJson(['outcome' => 'processed', 'last_seq' => 1, 'sentence_kind' => 'appointment']);

    expect($model->prompts())->toHaveCount(2);
});

it('okno s neplatnými segmenty je chyba validace', function (array $segments) {
    $id = DictationApi::started($this, $this->token, $this->company);

    $this->withToken($this->token)->postJson("/api/companies/{$this->company}/dictations/{$id}/windows", ['seq' => 1, 'segments' => $segments])->assertStatus(422);
})->with([
    'konec před začátkem' => [[['segment_id' => 's1', 'text' => 'zaměření', 'start_ms' => 900, 'end_ms' => 100]]],
    'stejné segment_id dvakrát' => [[...DictationApi::segments(['zaměření']), ...DictationApi::segments(['koupelna'])]],
    'žádný segment' => [[]],
]);

it('diktát vidí jen ten, kdo ho začal: kolega ve firmě i cizí firma dostanou 404', function () {
    $id = DictationApi::started($this, $this->token, $this->company);
    ['token' => $colleagueToken, 'user' => $colleague] = CompanyDetailsApi::owner($this);
    Companies::addMember(Companies::find($this->company), $colleague);
    ['token' => $otherToken, 'company' => $other] = CompanyDetailsApi::owner($this);
    FakeModel::swap();

    DictationApi::window($this, $colleagueToken, $this->company, $id, 1, ['zaměření'])->assertNotFound();
    DictationApi::finish($this, $colleagueToken, $this->company, $id)->assertNotFound();
    DictationApi::window($this, $otherToken, $other, $id, 1, ['zaměření'])->assertNotFound();
    DictationApi::finish($this, $otherToken, $this->company, $id)->assertNotFound();
    expect(CompanyContext::run($this->company, fn () => DB::table('dictations')->value('last_seq')))->toBe(0);
});

it('finální průchod nad blokem bez druhu věty se zeptá Routeru, pak druhu věty a vyplní sloty', function () {
    $this->travelTo('2026-11-09 08:00:00');
    $who = ['kind' => 'new_person', 'said' => 'Novák'];
    $model = FakeModel::swap([
        DictationReplies::router('appointment', $who),
        DictationReplies::appointment(['changes' => [['slot' => 'about', 'value' => DictationReplies::about('koupelna')]]]),
    ]);
    $id = DictationApi::started($this, $this->token, $this->company);
    $this->travelTo('2026-11-09 08:03:00');
    DictationApi::window($this, $this->token, $this->company, $id, 1, ['zaměření u Nováka, koupelna'])->assertJsonPath('outcome', 'not_live');

    $finished = DictationApi::finish($this, $this->token, $this->company, $id);

    $finished->assertOk()->assertJson(['sentence_kind' => 'appointment', 'finished' => true]);
    expect(array_map(fn (Prompt $prompt) => $prompt->outputSchema?->name, $model->prompts()))->toBe(['Router', 'AppointmentDelta'])
        ->and(dictationSlot($finished, 'who')['value'])->toBe($who)
        ->and(dictationSlot($finished, 'about')['value'])->toBe(DictationReplies::about('koupelna'));
});

it('segmenty okna, ve kterém model selhal, dostane finální průchod', function () {
    $model = FakeModel::swap([
        DictationReplies::router('appointment', null),
        fn () => throw ModelFailed::because('Výpadek poskytovatele.'),
        DictationReplies::appointment(),
    ]);
    $id = DictationApi::started($this, $this->token, $this->company);
    DictationApi::window($this, $this->token, $this->company, $id, 1, ['zaměření'])->assertOk();
    DictationApi::window($this, $this->token, $this->company, $id, 2, ['zaměření', 'v pondělí v deset'])->assertStatus(500);

    DictationApi::finish($this, $this->token, $this->company, $id)->assertOk()->assertJsonPath('last_seq', 1);

    expect(array_column(dictationMessage($model->prompts()[2])['segments'], 'text'))->toBe(['zaměření', 'v pondělí v deset']);
});

it('stav vrací jen sloty aktuálního druhu věty, ne sloty druhu, ze kterého řemeslník přešel', function () {
    FakeModel::swap([
        DictationReplies::router('appointment', ['kind' => 'new_person', 'said' => 'Novák']),
        DictationReplies::appointment(['sentence_kind' => 'item']),
    ]);
    $id = DictationApi::started($this, $this->token, $this->company);
    DictationApi::window($this, $this->token, $this->company, $id, 1, ['zaměření u Nováka'])->assertJsonPath('slots.0.slot', 'who');

    $switched = DictationApi::window($this, $this->token, $this->company, $id, 2, ['zaměření u Nováka', 'ne, přidej do ceníku kotvení']);

    $switched->assertOk()->assertJsonPath('sentence_kind', 'item')->assertJsonPath('slots', []);
    expect(array_column(CompanyContext::run($this->company, fn () => json_decode((string) DB::table('dictations')->value('block'), true))['slots'], 'slot'))->toBe(['who']);
});

it('tah diktátu, který po pádu požadavku zůstal běžet, konec ukončí jako abandoned', function () {
    $id = DictationApi::started($this, $this->token, $this->company);
    $turn = app(StructuredTurns::class)->start($this->company, AssistantMode::Dictation, DictationPasses::SUBJECT, $id, null, $id, DictationPasses::SUBJECT, []);

    DictationApi::finish($this, $this->token, $this->company, $id)->assertOk()->assertJsonPath('finished', true);

    expect(CompanyContext::run($this->company, fn () => DB::connection(Connections::LOG)->table('assistant_turns')->where('id', $turn->id)->first(['state', 'error']), Connections::LOG))
        ->toEqual((object) ['state' => 'failed', 'error' => StructuredTurns::ABANDONED]);
});

it('kontext firmy v okně diktátu nese personu parťáka (vrstva 4)', function () {
    $model = FakeModel::swap([DictationReplies::router('appointment', null)]);
    $id = DictationApi::started($this, $this->token, $this->company);

    DictationApi::window($this, $this->token, $this->company, $id, 1, ['zaměření'])->assertJsonPath('outcome', 'processed');

    expect(implode("\n", array_map(fn ($segment) => $segment->text, $model->prompts()[0]->stablePrefix)))->toContain(PersonaBrief::of(app(AssistantPersonas::class)->of($this->company)));
});

it('instrukce diktátu oslovují řemeslníka podle persony: s vykáním prompt netyká', function () {
    FixedPersonas::use(new AssistantPersona('Karel', AssistantGender::Male, TradesmanAddress::Formal));
    $model = FakeModel::swap([DictationReplies::router('appointment', null)]);
    $id = DictationApi::started($this, $this->token, $this->company);

    DictationApi::window($this, $this->token, $this->company, $id, 1, ['zaměření'])->assertJsonPath('outcome', 'processed');

    $prompt = $model->prompts()[0];
    $text = implode("\n", [...array_map(fn ($segment) => $segment->text, $prompt->stablePrefix), $prompt->system]);
    expect($text)->toContain('Řemeslníkovi vykáš')->not->toContain('tykáš');
});

it('okno bez nových segmentů během živosti je unchanged a model se nevolá', function () {
    $model = FakeModel::swap([DictationReplies::router('appointment', null)]);
    $id = DictationApi::started($this, $this->token, $this->company);
    DictationApi::window($this, $this->token, $this->company, $id, 1, ['zaměření'])->assertJsonPath('outcome', 'processed');

    $same = DictationApi::window($this, $this->token, $this->company, $id, 2, ['zaměření']);

    $same->assertOk()->assertJson(['outcome' => 'unchanged', 'live' => true, 'last_seq' => 2]);
    expect($model->prompts())->toHaveCount(1);
});
