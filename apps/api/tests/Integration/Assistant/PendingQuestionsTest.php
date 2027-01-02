<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\TurnFollowUps;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Assistant\Subjects\TurnInput;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnQuestion;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Company\Company;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

uses(CleanDatabase::class);

beforeEach(fn () => $this->travelTo('2026-11-09 08:00:00'));

/** @param list<Reply> $replies */
function boilerTurn(Company $company, string $text, array $replies): FakeModel
{
    $room = Rooms::sms($company, '+420777123456', $text)->roomId;
    $model = FakeModel::swap($replies);
    Turns::run($company, (string) $room);

    return $model;
}

function boilerProposals(Company $company): array
{
    return CompanyContext::run($company->id, fn () => Proposal::query()->orderBy('created_at')->orderBy('id')->get()->all());
}

/** @param array<string, mixed> $payload */
function questionFrom(Company $company, string $room, array $payload, ?string $turnId): string
{
    return Proposals::id(Proposals::send($company, new RaiseProposal('question', RoomSubject::NAME, $room, $payload, (string) Str::uuid7(), turnId: $turnId, toolCallId: 'call_seed', about: About::card())));
}

/** Doběhlý tah zákazníka nad místností, který neposouvá kurzor: další zpráva dál čeká na tah. */
function customerAsked(Company $company, string $room): string
{
    return Turns::finished($company, AssistantMode::Customer, $room, trigger: TurnFollowUps::TRIGGER);
}

/** @param array<string, mixed> $input */
function askDirectly(Company $company, string $room, array $input, AssistantMode $mode = AssistantMode::Customer): ToolOutcome
{
    $id = (string) Str::uuid7();
    $turn = new AssistantTurn($id, $company->id, $mode, RoomSubject::NAME, $room, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());
    $call = new ToolCall('call_direct', AskTradesmanTool::NAME, json_encode($input, JSON_THROW_ON_ERROR));

    return app(AskTradesmanTool::class)->run($call, new ToolRun($turn, TurnKey::call($id, 1, 0), Actor::assistant($company->id)));
}

function backNotices(Company $company): array
{
    return array_values(array_filter(boilerProposals($company), fn (Proposal $proposal) => $proposal->type === NoticeType::NAME));
}

function pendingContext(FakeModel $model): string
{
    $system = $model->prompts()[0]->system;

    return explode("\n", substr($system, (int) strpos($system, 'Místnost, ve které')), 2)[1];
}

it('předá modelu jen otázky místnosti, novou informací nahradí starou a na Tak co se neptá', function () {
    $company = Companies::create('Hájek instalatérství');
    $otherRoom = Proposals::room($company, '+420777123457');
    Proposals::id(Proposals::raise($company, 'question', ['kind' => 'text', 'text' => 'Otázka z jiné místnosti'], $otherRoom));
    $foreign = Companies::create('Jiná firma');
    Proposals::id(Proposals::raise($foreign, 'question', ['kind' => 'text', 'text' => 'Otázka z jiné firmy'], Proposals::room($foreign)));

    boilerTurn($company, 'Odvezete starý kotel?', [
        Reply::withToolCall(AskTradesmanTool::NAME, ['topic_kind' => 'other', 'question' => 'Odvezeš starý kotel?', 'options' => ['Odvezu ho', 'Neodvezu ho']]),
        Reply::withText('Zeptám se.'),
        ReplyTurns::forcedFails(),
    ]);
    $prior = boilerProposals($company)[1];
    $this->travel(30)->minutes();

    $model = boilerTurn($company, 'Je to Junkers, asi 20 let.', [
        Reply::withToolCall(AskTradesmanTool::NAME, ['topic_kind' => 'other', 'question' => 'Odvezeš starý kotel Junkers, asi 20 let?', 'replaces' => $prior->id]),
        Reply::withText('Doplnila jsem to.'),
        ReplyTurns::forcedFails(),
    ]);
    $context = $model->prompts()[0]->system;
    expect($context)->toContain($prior->id, 'Odvezeš starý kotel?', '2026-11-09T09:00:00+01:00')
        ->not->toContain('Otázka z jiné místnosti', 'Otázka z jiné firmy', 'Odvezu ho', 'pending_proposal');
    $this->travel(10)->minutes();
    $next = boilerProposals($company)[2];
    $waiting = boilerTurn($company, 'Tak co, už víte něco?', [
        Reply::withToolCall(AskTradesmanTool::NAME, ['waiting_for' => $next->id]),
        Reply::withText('Pořád čekám na odpověď.'),
        ReplyTurns::forcedFails(),
    ]);

    [, $old, $new] = boilerProposals($company);
    expect(boilerProposals($company))->toHaveCount(4)
        ->and($old->status)->toBe(ProposalStatus::Withdrawn)
        ->and($new->status)->toBe(ProposalStatus::Pending)
        ->and($new->supersedes_id)->toBe($old->id)
        ->and($new->follow_up_at?->equalTo($prior->follow_up_at))->toBeTrue()
        ->and($waiting->prompts()[0]->system)->toContain($new->id, 'Junkers')
        ->not->toContain($old->id);

    Artisan::call('events:work', ['--once' => true]);
    $trace = CompanyContext::run($company->id, fn () => DB::table('assistant_steps')->where('proposal_id', $old->id)->where('kind', 'discarded')->value('result'));
    // Nahrazení stáhl systém bez člověka (#1717 A3): Bára ve složce vidí i proč.
    expect(json_decode((string) $trace, true))->toBe(['successor_id' => $new->id, 'withdrawn_because' => 'system']);
});

it('nahrazení respektuje vyřízenou, cizí a nenahraditelnou otázku a vrátí neplatnou náhradu', function () {
    $company = Companies::create('Hájek instalatérství');
    $room = Proposals::room($company);
    $other = Proposals::room($company, '+420777123457');
    $foreign = Companies::create('Jiná firma');
    $actor = Actor::assistant($company->id);
    $domain = app(DomainProposals::class);
    $decided = Proposals::question($company, $room);
    $pending = Proposals::question($company, $room);
    $unreplaceable = Proposals::id(Proposals::raise($company, 'question', ['kind' => 'weekend_reminders'], $room));
    $handoff = Proposals::id(Proposals::raise($company, 'question', ['kind' => 'handoff', 'reason' => 'tool_limit', 'after_input_id' => null, 'last_input_id' => (string) Str::uuid7(), 'pending_tools' => [], 'customer_notified' => false], $room));
    $otherId = Proposals::question($company, $other);
    $foreignId = Proposals::question($foreign, Proposals::room($foreign));
    $owner = Companies::user();
    Companies::addMember($company, $owner);
    expect(Proposals::answer($company, $owner->id, $decided, ['option' => 'zítra'])->ok())->toBeTrue();

    foreach ([$decided => 'already_decided', $otherId => 'invalid_predecessor', $foreignId => 'invalid_predecessor', $unreplaceable => 'supersede_not_allowed', $handoff => 'supersede_not_allowed'] as $id => $code) {
        $replacement = Proposals::make('question', ['kind' => 'text', 'text' => 'Nová informace.'], $room);
        expect($domain->supersede($actor, $id, $replacement)->rejectionCode(''))->toBe($code);
    }
    $invalid = Proposals::make('question', ['kind' => 'text', 'text' => ''], $room);
    expect($domain->supersede($actor, $pending, $invalid)->ok())->toBeFalse()
        ->and(Proposals::load($company, $pending)->status)->toBe(ProposalStatus::Pending)
        ->and(boilerProposals($company))->toHaveCount(5);

    $replacement = Proposals::make('question', ['kind' => 'text', 'text' => 'Nová informace.'], $room, key: (string) Str::uuid7());
    $first = $domain->supersede($actor, $pending, $replacement);
    $replay = $domain->supersede($actor, $pending, $replacement);
    expect($first->ok())->toBeTrue()->and($replay->replayed)->toBeTrue()->and($replay->data)->toBe($first->data)
        ->and(boilerProposals($company))->toHaveCount(6);
});

it('kontext tahu zákazníka nese text jen z otázek tahů zákazníka, bez možností a vnitřních druhů', function () {
    $company = Companies::create('Hájek instalatérství');
    $room = Proposals::room($company);
    $customerTurn = customerAsked($company, $room);
    $own = questionFrom($company, $room, ['kind' => 'text', 'text' => 'Odvezeš starý kotel?', 'options' => ['Odvezu ho', 'Neodvezu ho']], $customerTurn);
    $internal = [
        questionFrom($company, $room, ['kind' => 'text', 'text' => 'Půjde sleva? Naše marže je 30 %.', 'options' => ['Sleva ano']], Turns::finished($company, AssistantMode::Tradesman)),
        questionFrom($company, $room, ['kind' => 'text', 'text' => 'Hlídač: sleva pro dlužníka?'], Turns::finished($company, AssistantMode::Watcher)),
        questionFrom($company, $room, ['kind' => 'text', 'text' => 'Bez záznamu tahu: marže?'], (string) Str::uuid7()),
        questionFrom($company, $room, ['kind' => 'text', 'text' => 'Bez tahu: sleva?'], null),
        questionFrom($company, $room, ['kind' => 'customer_note', 'text' => 'Soused říkal, že mu dal slevu.'], $customerTurn),
        questionFrom($company, $room, ['kind' => 'weekend_reminders'], null),
        questionFrom($company, $room, ['kind' => 'initiated_limit', 'local_date' => '2026-11-09', 'limit' => 3], null),
    ];

    $context = pendingContext(boilerTurn($company, 'Tak co?', [Reply::withText('Zatím nic.'), ReplyTurns::forcedFails()]));
    $pending = json_decode($context, true, flags: JSON_THROW_ON_ERROR)['room']['pending_questions'];

    expect($pending)->toHaveCount(8)
        ->and($pending[0])->toBe(['id' => $own, 'created_at' => '2026-11-09T09:00:00+01:00', 'text' => 'Odvezeš starý kotel?', 'replaceable' => true])
        ->and(array_column(array_slice($pending, 1), 'id'))->toBe($internal);
    foreach (array_slice($pending, 1) as $question) {
        expect(array_keys($question))->toEqualCanonicalizing(['id', 'created_at']);
    }
    expect($context)->not->toContain('sleva', 'slevu', 'marže', 'options', 'Odvezu ho', 'kind', 'weekend_reminders', 'initiated_limit', 'customer_note', 'Hlídač', 'Soused');
});

it('otázku odjinud tah nenahradí: zůstane čekat a nová nevznikne', function (Closure $seed) {
    $company = Companies::create('Hájek instalatérství');
    $room = Proposals::room($company);
    $question = $seed($company, $room);

    $outcome = askDirectly($company, $room, ['topic_kind' => 'other', 'question' => 'Nová informace.', 'replaces' => $question]);

    expect($outcome->isError)->toBeTrue()
        ->and($outcome->text)->toContain('Tuhle otázku nahradit nejde')
        ->and(Proposals::load($company, $question)->status)->toBe(ProposalStatus::Pending)
        ->and(boilerProposals($company))->toHaveCount(1);
})->with([
    'tah řemeslníka' => [fn (Company $c, string $r) => questionFrom($c, $r, ['kind' => 'text', 'text' => 'Sleva?'], Turns::finished($c, AssistantMode::Tradesman))],
    'chybí záznam tahu' => [fn (Company $c, string $r) => questionFrom($c, $r, ['kind' => 'text', 'text' => 'Sleva?'], (string) Str::uuid7())],
    'poznámka z tahu zákazníka' => [fn (Company $c, string $r) => questionFrom($c, $r, ['kind' => 'customer_note', 'text' => 'Poznámka'], Turns::finished($c, AssistantMode::Customer))],
    'předání z tahu zákazníka' => [fn (Company $c, string $r) => questionFrom($c, $r, ['kind' => 'handoff', 'reason' => 'tool_limit', 'after_input_id' => null, 'last_input_id' => (string) Str::uuid7(), 'pending_tools' => [], 'customer_notified' => false], Turns::finished($c, AssistantMode::Customer))],
]);

it('waiting_for na jakoukoli čekající otázku nezaloží novou otázku ani předání', function (array $payload) {
    $company = Companies::create('Hájek instalatérství');
    $room = Proposals::room($company);
    $waiting = questionFrom($company, $room, $payload, null);

    boilerTurn($company, 'Tak co?', [
        Reply::withToolCall(AskTradesmanTool::NAME, ['waiting_for' => $waiting]),
        Reply::withText('Čekám.'),
        ReplyTurns::forcedFails(),
    ]);

    $questions = array_values(array_filter(boilerProposals($company), fn (Proposal $proposal) => $proposal->type === 'question'));
    expect($questions)->toHaveCount(1)
        ->and($questions[0]->id)->toBe($waiting)
        ->and($questions[0]->status)->toBe(ProposalStatus::Pending);
})->with([
    'žádost o termín' => [['kind' => 'appointment_request', 'appointment_id' => '00000000-0000-4000-8000-000000000001', 'version' => 1]],
    'předání' => [['kind' => 'handoff', 'reason' => 'tool_limit', 'after_input_id' => null, 'last_input_id' => '00000000-0000-4000-8000-000000000002', 'pending_tools' => [], 'customer_notified' => false]],
    'poznámka' => [['kind' => 'customer_note', 'text' => 'Poznámka']],
]);

it('tah s waiting_for nechá řemeslníkovi oznámení o místnosti, jedno, dokud ho nevezme na vědomí', function () {
    $company = Companies::create('Hájek instalatérství');
    $room = Proposals::room($company);
    $waiting = questionFrom($company, $room, ['kind' => 'text', 'text' => 'Odvezeš kotel?'], customerAsked($company, $room));
    $back = fn (string $text) => boilerTurn($company, $text, [
        Reply::withToolCall(AskTradesmanTool::NAME, ['waiting_for' => $waiting]),
        Reply::withText('Čekám.'),
        ReplyTurns::forcedFails(),
    ]);

    // Model nesouvisející dotaz přehlédl a nic dalšího nepoložil: řemeslník se to přesto dozví.
    $back('Tak co? A kolik bude stát montáž a přijedete v sobotu?');
    [$notice] = backNotices($company);
    expect($notice->payload)->toMatchArray(['text' => TurnQuestion::CUSTOMER_BACK])
        ->and($notice->subject_type)->toBe(RoomSubject::NAME)
        ->and($notice->subject_id)->toBe($room)
        ->and($notice->status)->toBe(ProposalStatus::Pending);

    $back('Haló?');
    expect(backNotices($company))->toHaveCount(1);

    expect(Proposals::answer($company, Proposals::tradesman($company), $notice->id, ['acknowledged' => true])->ok())->toBeTrue();
    $back('Ještě jednou, přijedete?');
    expect(backNotices($company))->toHaveCount(2)
        ->and(boilerProposals($company))->toHaveCount(3);
});

it('jiné oznámení k místnosti ani oznámení z jiné místnosti to své nenahradí', function () {
    $company = Companies::create('Hájek instalatérství');
    $room = Proposals::room($company);
    $other = Proposals::room($company, '+420777123457');
    Proposals::id(Proposals::raise($company, NoticeType::NAME, ['text' => 'Provedeno bez ptaní.'], $room));
    Proposals::id(Proposals::raise($company, NoticeType::NAME, ['text' => TurnQuestion::CUSTOMER_BACK], $other));
    $waiting = questionFrom($company, $room, ['kind' => 'weekend_reminders'], null);

    expect(askDirectly($company, $room, ['waiting_for' => $waiting])->proposalId)->not->toBeNull()
        ->and(array_map(fn (Proposal $notice) => [$notice->subject_id, $notice->payload['text']], backNotices($company)))->toContain([$room, TurnQuestion::CUSTOMER_BACK]);
});

it('smíšená zpráva: po waiting_for model slyší, že další rozhodnutí má položit hned, a smí to', function () {
    $company = Companies::create('Hájek instalatérství');
    $room = Proposals::room($company);
    $waiting = questionFrom($company, $room, ['kind' => 'text', 'text' => 'Odvezeš kotel?'], customerAsked($company, $room));
    $another = 'Jestli od řemeslníka potřebuješ ještě jiné rozhodnutí, polož další otázku hned.';

    $model = boilerTurn($company, 'Tak co? A kolik bude stát montáž?', [
        Reply::withToolCall(AskTradesmanTool::NAME, ['waiting_for' => $waiting]),
        Reply::withToolCall(AskTradesmanTool::NAME, ['topic_kind' => 'other', 'question' => 'Kolik bude stát montáž?']),
        Reply::withText('Zeptám se.'),
        ReplyTurns::forcedFails(),
    ]);

    $questions = array_values(array_filter(boilerProposals($company), fn (Proposal $proposal) => $proposal->type === 'question'));
    expect(json_encode($model->prompts()[1]->messages, JSON_UNESCAPED_UNICODE))->toContain($another)
        ->and(app(TurnTools::class)->get(AskTradesmanTool::NAME)->definition()->description)->toContain($another)
        ->and($questions)->toHaveCount(2)
        ->and($questions[0]->status)->toBe(ProposalStatus::Pending)
        ->and(backNotices($company))->toHaveCount(1);
});

it('odkaz na čekající otázku musí být text a smí ho jen režim, který čekající otázky vidí', function (array $input, AssistantMode $mode, string $error) {
    $company = Companies::create('Hájek instalatérství');
    $room = Proposals::room($company);
    $outcome = askDirectly($company, $room, $input, $mode);

    expect($outcome->isError)->toBeTrue()
        ->and($outcome->text)->toContain($error)
        ->and(boilerProposals($company))->toBe([]);
})->with([
    'replaces číslo' => [['topic_kind' => 'other', 'question' => 'Otázka?', 'replaces' => 123], AssistantMode::Customer, 'ID otázky jako text'],
    'replaces seznam' => [['topic_kind' => 'other', 'question' => 'Otázka?', 'replaces' => ['a']], AssistantMode::Customer, 'ID otázky jako text'],
    'waiting_for číslo' => [['waiting_for' => 123], AssistantMode::Customer, 'ID otázky jako text'],
    'replaces v Hlídači' => [['topic_kind' => 'other', 'question' => 'Otázka?', 'replaces' => '00000000-0000-4000-8000-000000000001'], AssistantMode::Watcher, 'jen v tahu zákazníka'],
    'waiting_for v Hlídači' => [['waiting_for' => '00000000-0000-4000-8000-000000000001'], AssistantMode::Watcher, 'jen v tahu zákazníka'],
]);

it('čekající otázky jsou v kontextu jen u režimu, který je vidí', function (AssistantMode $mode, bool $sees) {
    // Skutečný režim řemeslníka tah nad místností odmítne (patří k rozhovoru člena), tah řemeslníka nad místností má jen testovací režim.
    Turns::registerTestModules();
    $company = Companies::create('Hájek instalatérství');
    $room = Proposals::room($company);
    $turn = new AssistantTurn((string) Str::uuid7(), $company->id, $mode, RoomSubject::NAME, $room, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());
    $inputs = new TurnInputs([new TurnInput((string) Str::uuid7(), 'sms', 'Tak co?', CarbonImmutable::now())], null);

    $context = CompanyContext::run($company->id, fn () => app(RoomTurnSubject::class)->describe($turn, $inputs));

    expect(str_contains($context, 'pending_questions'))->toBe($sees);
})->with([
    'zákazník' => [AssistantMode::Customer, true],
    'řemeslník' => [AssistantMode::Tradesman, false],
    'Hlídač' => [AssistantMode::Watcher, false],
    'diktát' => [AssistantMode::Dictation, false],
]);

it('nahrazení přes nástroj: otázka mezitím vyřízená je pro model chyba a nová nevznikne', function () {
    $company = Companies::create('Hájek instalatérství');
    $room = Proposals::room($company);
    $question = questionFrom($company, $room, ['kind' => 'text', 'text' => 'Odvezeš kotel?'], customerAsked($company, $room));
    expect(Proposals::answer($company, Proposals::tradesman($company), $question, ['text' => 'Odvezu.'])->ok())->toBeTrue();

    $outcome = askDirectly($company, $room, ['topic_kind' => 'other', 'question' => 'Odvezeš kotel Junkers?', 'replaces' => $question]);

    expect($outcome->isError)->toBeTrue()
        ->and($outcome->text)->toContain('Otázka už je vyřízená')
        ->and(boilerProposals($company))->toHaveCount(1)
        ->and(Proposals::load($company, $question)->status)->not->toBe(ProposalStatus::Withdrawn);
});

it('nástupce po připomenutí předchůdce znovu nepřipomíná', function () {
    $company = Companies::create('Hájek instalatérství');
    $room = Proposals::room($company);
    $question = questionFrom($company, $room, ['kind' => 'text', 'text' => 'Odvezeš kotel?'], customerAsked($company, $room));
    $this->travel(2)->hours();
    $this->travel(1)->seconds();
    Proposals::followUp();
    $reminded = Proposals::load($company, $question);
    expect($reminded->reminded_at)->not->toBeNull()->and($reminded->follow_up_at)->toBeNull();

    $outcome = askDirectly($company, $room, ['topic_kind' => 'other', 'question' => 'Odvezeš kotel Junkers?', 'replaces' => $question]);
    $successor = Proposals::load($company, (string) $outcome->proposalId);
    expect($successor->supersedes_id)->toBe($question)
        ->and($successor->reminded_at?->equalTo($reminded->reminded_at))->toBeTrue()
        ->and($successor->follow_up_at)->toBeNull();

    $this->travel(3)->hours();
    Proposals::followUp();
    expect(Proposals::load($company, $successor->id)->reminded_at?->equalTo($reminded->reminded_at))->toBeTrue();
});

it('velká písmena v ID otázky nic neobejdou: cizí otázku nenahradí, vlastní najdou', function () {
    $company = Companies::create('Hájek instalatérství');
    $room = Proposals::room($company);
    $foreign = questionFrom($company, $room, ['kind' => 'text', 'text' => 'Půjde sleva?'], Turns::finished($company, AssistantMode::Tradesman));
    $own = questionFrom($company, $room, ['kind' => 'text', 'text' => 'Odvezeš kotel?'], customerAsked($company, $room));

    $refused = askDirectly($company, $room, ['topic_kind' => 'other', 'question' => 'Nová informace.', 'replaces' => strtoupper($foreign)]);
    expect($refused->isError)->toBeTrue()
        ->and($refused->text)->toContain('Tuhle otázku nahradit nejde')
        ->and(Proposals::load($company, $foreign)->status)->toBe(ProposalStatus::Pending);

    $waiting = askDirectly($company, $room, ['waiting_for' => strtoupper($own)]);
    expect($waiting->isError)->toBeFalse()->and($waiting->cards->pendingQuestion)->toBe('text');

    $replaced = askDirectly($company, $room, ['topic_kind' => 'other', 'question' => 'Odvezeš kotel Junkers?', 'replaces' => strtoupper($own)]);
    expect(Proposals::load($company, (string) $replaced->proposalId)->supersedes_id)->toBe($own);
});

it('waiting_for spolu s další otázkou je chyba: model se to dozví a otázka se neztratí potichu', function (array $extra) {
    $company = Companies::create('Hájek instalatérství');
    $room = Proposals::room($company);
    $waiting = questionFrom($company, $room, ['kind' => 'text', 'text' => 'Odvezeš kotel?'], customerAsked($company, $room));

    $outcome = askDirectly($company, $room, ['waiting_for' => $waiting, ...$extra]);

    expect($outcome->isError)->toBeTrue()
        ->and($outcome->text)->toContain('jen waiting_for')
        ->and(boilerProposals($company))->toHaveCount(1)
        ->and(Proposals::load($company, $waiting)->status)->toBe(ProposalStatus::Pending);
})->with([
    'otázka' => [['topic_kind' => 'other', 'question' => 'Kolik bude stát montáž?']],
    'možnosti' => [['options' => ['Ano', 'Ne']]],
    'nahrazení' => [['replaces' => '00000000-0000-4000-8000-000000000001']],
]);
