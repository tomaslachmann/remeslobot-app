<?php

use App\Domain\Actions\Actor;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\TakeCues;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Decisions\Actions\RecordDecision;
use App\Domain\Assistant\Modes\Watcher\Decisions\DecisionKind;
use App\Domain\Assistant\Modes\Watcher\Decisions\DecisionReason;
use App\Domain\Assistant\Starts\Cue\CueStart;
use App\Domain\Company\Company;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Steps\Actions\RecordStep;
use App\Domain\Steps\StepKind;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApiContract;
use Tests\Support\Appointments;
use Tests\Support\Assistant\Turns;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Conversations;
use Tests\Support\Jobs;
use Tests\Support\Proposals;
use Tests\Support\Rooms;
use Tests\Support\Rules;

/*
 * Šev 1 a kontrakt (#197 díl 1): deník říká, proč se Bára ozvala a neozvala. Krok z myšlení nese podněty, dohodu
 * a rozhodnutí; mlčení je složené za den („Složene za den“, zakladatel 3. 11. 2026). Podněty, rozhodnutí, návrhy
 * i kroky tu vznikají akcemi tak, jak je zapisuje myslící tah; tah sám je zapsaný rovnou (mimo transakci testu,
 * proto čistá databáze). „Teď“ je pondělí 9. 11. 2026 10:00 v pásmu firmy.
 *
 * | Situace | Co deník ukáže |
 * |---|---|
 * | krok z myšlení podle dohody | `thinking`: podnět s typem události, dohoda s větou, rozhodnutí `acted` |
 * | krok z myšlení bez dohody, tah ještě nerozhodl | `thinking` s podnětem, `agreement` i `decision` `null` |
 * | krok z rozhovoru (tah bez podnětu a rozhodnutí) | `thinking` chybí |
 * | den: jednala, mlčela, mlčela, podívá se znovu | jeden řádek: zvažovala 4×, mlčela 3×; rozbalí se na ta tři od nejnovějšího |
 * | „podívám se znovu zítra“ | počítá se do dne, kdy rozhodla, ne do zítřka |
 * | mlčení s důvodem `no_decision` (tah skončil bez rozhodnutí) nebo `other` | počítá se do „mlčela“ jako každé jiné |
 * | mlčení nad zakázkou / nad firmou | místnost a člověk zákazníka zakázky / bez místnosti |
 * | den, kdy jen jednala | řádek s mlčením 0×, bez rozbalení |
 * | den bez zvažování | řádek nemá |
 * | víc dnů než stránka | `next_cursor` je poslední den stránky, další stránka pokračuje před ním |
 * | kolega ve firmě | vidí totéž mlčení |
 * | jiná firma | nevidí nic; kdo ve firmě není, dostane 404 |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    ['token' => $this->token, 'company' => $this->company, 'user' => $this->user] = CompanyDetailsApi::owner($this);
    $this->firm = Companies::find($this->company);
    $this->room = (string) Rooms::sms($this->firm, '+420777123456', 'Dobrý den, kdy přijedete?')->roomId;
});

/** Zapsaný myslící tah nad subjektem; vrátí jeho ID. */
function thinkingTurn(Company $company, string $subjectId, string $type = 'room'): string
{
    return Turns::finished($company, AssistantMode::Watcher, $subjectId, $type, CueStart::TRIGGER);
}

/** Podnět nad subjektem ze zdroje `$source`, který tah `$turn` vzal. */
function thinkingCue(Company $company, string $turn, string $subjectId, CueKind $kind, string $source, string $type = 'room'): void
{
    CompanyActions::run($company, new RecordCue($type, $subjectId, $kind, $source, now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())));
    expect(CompanyActions::run($company, new TakeCues($type, $subjectId, $turn))->ok())->toBeTrue();
}

/** Rozhodnutí myslícího tahu nad subjektem; vrátí ID tahu. */
function thinkingDecision(Company $company, string $subjectId, DecisionKind $kind, DecisionReason $reason, ?string $revisitAt = null, string $type = 'room', ?string $turn = null, ?string $proposalId = null): string
{
    $turn ??= thinkingTurn($company, $subjectId, $type);
    $result = CompanyActions::run($company, new RecordDecision($turn, $type, $subjectId, $kind, $reason, (string) $company->timezone->localDate($revisitAt === null ? now() : CarbonImmutable::parse($revisitAt)), $revisitAt, $proposalId), actor: Actor::assistant($company->id));
    expect($result->ok())->toBeTrue()->and($result->data['recorded'])->toBeTrue();

    return $turn;
}

/** Karta z tahu `$turn` (volitelně podle dohody `$version`) a její krok „navrhl“ v rozhovoru řemeslníka; vrátí ID kroku a návrhu. */
function thinkingStep(mixed $test, string $turn, ?string $version = null): array
{
    $made = Proposals::make('approval', ['text' => 'Připomenout Novákovi nabídku?', 'command' => ['type' => 'test_command', 'input' => []]], $test->room, turnId: $turn);
    $proposal = Proposals::id(Proposals::send($test->firm, new RaiseProposal($made->type, $made->subjectType, $made->subjectId, $made->payload, $made->idempotencyKey,
        turnId: $made->turnId, toolCallId: $made->toolCallId, agentVersion: $made->agentVersion, ruleVersionId: $version, about: $made->about)));
    $step = (string) CompanyActions::run($test->firm, new RecordStep(StepKind::Proposed, $proposal, turnId: $turn))->data['step_id'];
    Conversations::append(Actor::system($test->firm->id), $test->user->id, 'step_ref', [], stepId: $step);

    return [$step, $proposal];
}

/** Řádek kroku `$step`, jak ho čte řemeslník v deníku. */
function thinkingRow(mixed $test, string $step): array
{
    $response = $test->withToken($test->token)->getJson("/api/companies/{$test->company}/drawer/steps")->assertOk();
    ApiContract::matches($response, 'GET', '/companies/{company}/drawer/steps');

    return collect($response->json('items'))->firstWhere('id', $step);
}

/** Dny se zvažováním, jak je čte člen firmy. */
function silentDays(mixed $test, array $query = [], ?string $token = null, ?string $company = null): TestResponse
{
    return $test->withToken($token ?? $test->token)->getJson('/api/companies/'.($company ?? $test->company).'/drawer/steps/silence?'.http_build_query($query));
}

it('krok z myšlení podle dohody nese podnět s typem události, dohodu s větou a rozhodnutí', function () {
    $event = CompanyContext::run($this->firm->id, fn () => DB::table('domain_events')->orderByDesc('seq')->first());
    $version = Rules::id(Rules::agree($this->firm, 'free', 'company', null, 'Nabídky urguj po pěti dnech.'));
    $turn = thinkingTurn($this->firm, $this->room);
    thinkingCue($this->firm, $turn, $this->room, CueKind::Event, $event->id);
    [$step, $proposal] = thinkingStep($this, $turn, $version);
    thinkingDecision($this->firm, $this->room, DecisionKind::Acted, DecisionReason::Other, turn: $turn, proposalId: $proposal);

    $thinking = thinkingRow($this, $step)['thinking'];

    expect($thinking['cues'])->toBe([['kind' => 'event', 'due_at' => '2026-11-09T10:00:00+01:00', 'event' => $event->type]])
        ->and($thinking['agreement'])->toBe(['id' => $version, 'rule_id' => Rules::version($this->firm, $version)->rule_id, 'sentence' => 'Nabídky urguj po pěti dnech.'])
        ->and($thinking['decision'])->toBe(['at' => '2026-11-09T10:00:00+01:00', 'kind' => 'acted', 'reason' => 'other', 'note' => null, 'revisit_at' => null]);
});

it('krok z myšlení bez dohody, než tah rozhodne, nese jen podněty; podnět bez události typ události nemá', function () {
    $turn = thinkingTurn($this->firm, $this->room);
    thinkingCue($this->firm, $turn, $this->room, CueKind::Timer, 'quote:'.Str::uuid7().':expired');
    [$step] = thinkingStep($this, $turn);

    expect(thinkingRow($this, $step)['thinking'])->toBe([
        'cues' => [['kind' => 'timer', 'due_at' => '2026-11-09T10:00:00+01:00', 'event' => null]],
        'agreement' => null,
        'decision' => null,
    ]);
});

it('krok z rozhovoru, jehož tah nemyslel, proč se Bára ozvala nenese', function () {
    [$step] = thinkingStep($this, Turns::finished($this->firm, AssistantMode::Customer, $this->room));

    expect(thinkingRow($this, $step))->not->toHaveKey('thinking');
});

it('mlčení je složené za den: kolikrát zvažovala, kolikrát mlčela, a rozbalí se na mlčení a „podívám se znovu“', function () {
    $customer = CompanyContext::run($this->firm->id, fn () => RoomCustomer::of($this->room));
    $job = Jobs::create($this->firm, $customer, 'Koupelna Nováková');
    [, $proposal] = thinkingStep($this, $acted = thinkingTurn($this->firm, $this->room));
    thinkingDecision($this->firm, $this->room, DecisionKind::Acted, DecisionReason::Other, turn: $acted, proposalId: $proposal);
    $this->travelTo(Appointments::at('2026-11-09 11:00'));
    thinkingDecision($this->firm, $this->room, DecisionKind::Silent, DecisionReason::WaitingForCustomer);
    $this->travelTo(Appointments::at('2026-11-09 12:00'));
    thinkingDecision($this->firm, $job, DecisionKind::Silent, DecisionReason::NothingNew, type: 'job');
    $this->travelTo(Appointments::at('2026-11-09 23:30'));
    thinkingDecision($this->firm, $this->firm->id, DecisionKind::Revisit, DecisionReason::OutsideHours, '2026-11-10T09:00:00+01:00', 'company');

    $response = silentDays($this)->assertOk();
    ApiContract::matches($response, 'GET', '/companies/{company}/drawer/steps/silence');
    [$day] = $response->json('items');
    $person = ['id' => $customer];

    expect($response->json('items'))->toHaveCount(1)
        ->and($response->json('next_cursor'))->toBeNull()
        ->and(array_diff_key($day, ['decisions' => true]))->toBe(['date' => '2026-11-09', 'considered' => 4, 'silent' => 3])
        ->and(array_map(fn (array $decision) => array_diff_key($decision, ['id' => true, 'customer' => true]), $day['decisions']))->toBe([
            ['at' => '2026-11-09T23:30:00+01:00', 'kind' => 'revisit', 'reason' => 'outside_hours', 'note' => null, 'revisit_at' => '2026-11-10T09:00:00+01:00', 'subject_type' => 'company', 'subject_id' => $this->firm->id],
            ['at' => '2026-11-09T12:00:00+01:00', 'kind' => 'silent', 'reason' => 'nothing_new', 'note' => null, 'revisit_at' => null, 'subject_type' => 'job', 'subject_id' => $job, 'room_id' => $this->room],
            ['at' => '2026-11-09T11:00:00+01:00', 'kind' => 'silent', 'reason' => 'waiting_for_customer', 'note' => null, 'revisit_at' => null, 'subject_type' => 'room', 'subject_id' => $this->room, 'room_id' => $this->room],
        ])
        ->and($day['decisions'][0])->not->toHaveKey('customer')
        ->and(array_intersect_key($day['decisions'][1]['customer'], $person))->toBe($person)
        ->and(array_intersect_key($day['decisions'][2]['customer'], $person))->toBe($person);
});

it('den, kdy Bára jen jednala, má řádek bez mlčení; den bez zvažování řádek nemá a stránky jdou po dnech', function () {
    thinkingDecision($this->firm, $this->room, DecisionKind::Silent, DecisionReason::NothingNew);
    $this->travelTo(Appointments::at('2026-11-11 10:00'));
    [, $proposal] = thinkingStep($this, $acted = thinkingTurn($this->firm, $this->room));
    thinkingDecision($this->firm, $this->room, DecisionKind::Acted, DecisionReason::Other, turn: $acted, proposalId: $proposal);
    $this->travelTo(Appointments::at('2026-11-12 10:00'));
    thinkingDecision($this->firm, $this->room, DecisionKind::Silent, DecisionReason::NoDecision);

    $all = silentDays($this)->assertOk();
    $first = silentDays($this, ['limit' => 2])->assertOk();
    $second = silentDays($this, ['limit' => 2, 'cursor' => $first->json('next_cursor')])->assertOk();
    $summary = fn (TestResponse $page) => array_map(fn (array $day) => [$day['date'], $day['considered'], $day['silent'], count($day['decisions'])], $page->json('items'));

    expect($summary($all))->toBe([['2026-11-12', 1, 1, 1], ['2026-11-11', 1, 0, 0], ['2026-11-09', 1, 1, 1]])
        ->and($all->json('next_cursor'))->toBeNull()
        ->and($summary($first))->toBe([['2026-11-12', 1, 1, 1], ['2026-11-11', 1, 0, 0]])
        ->and($first->json('next_cursor'))->toBe('2026-11-11')
        ->and($summary($second))->toBe([['2026-11-09', 1, 1, 1]])
        ->and($second->json('next_cursor'))->toBeNull();
});

it('firma bez zvažování nemá žádný den', function () {
    expect(silentDays($this)->assertOk()->json())->toBe(['items' => [], 'next_cursor' => null]);
});

it('mlčení vidí kolega stejně jako majitel; jiná firma ho nevidí a cizí člen se k němu nedostane', function () {
    thinkingDecision($this->firm, $this->room, DecisionKind::Silent, DecisionReason::NothingNew);
    ['token' => $colleague, 'user' => $member, 'company' => $other] = CompanyDetailsApi::owner($this);
    Companies::addMember($this->firm, $member, 'member');
    ['token' => $stranger] = CompanyDetailsApi::owner($this);

    expect(silentDays($this, token: $colleague)->assertOk()->json('items.0.silent'))->toBe(1)
        ->and(silentDays($this, token: $colleague, company: $other)->assertOk()->json('items'))->toBe([]);
    silentDays($this, token: $stranger)->assertNotFound();
});
