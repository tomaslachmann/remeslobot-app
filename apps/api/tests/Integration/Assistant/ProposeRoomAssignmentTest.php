<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\Effort;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Thinking;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Tools\ProposeRoomAssignment\ProposeRoomAssignmentTool;
use App\Domain\Assistant\Tools\ProposeRoomAssignment\RoomAssignmentMatch;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Commands\AssignRoom\AssignRoomCommand;
use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\IncomingMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Návrh přiřazení místnosti bez člověka (#478, zakladatel: „Zeptá se, pak navrhne“) přes šev tahu s fake
 * modelem: Bára pošle, podle čeho pisatele poznat, koho to popisuje, posoudí samostatné volání modelu
 * a řemeslník dostane kartu schválení. Sama nikdy nepřiřadí; neznámý se o možném člověku nic nedozví.
 * Že model volá nástroj, když má, a kandidáta vybírá dobře, měří eval.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    $this->company = Companies::create('Hájek instalatérství');
    $this->novakova = People::create($this->company, 'Jana Nováková', '+420777123456');
    Jobs::create($this->company, $this->novakova, 'Rekonstrukce koupelny', 'Lipová 12, Brno');
    $this->room = (string) Rooms::sms($this->company, null, 'Dobrý den, jak to vypadá s koupelnou v Lipové?')->roomId;
});

afterEach(fn () => Turns::repairInserts());

/** Tah zákazníka, ve kterém model zavolá `propose_room_assignment` a kontrola stranou odpoví `$match`. */
function proposeTurn(Company $company, string $room, ?string $match, array $input = ['clues' => 'píše o koupelně v Lipové']): FakeModel
{
    $answers = $match === null ? [] : [Reply::withText(json_encode(['person' => $match], JSON_THROW_ON_ERROR))];
    $model = FakeModel::swap([Reply::withToolCall(ProposeRoomAssignmentTool::NAME, $input, id: 'call_propose'), ...$answers, Reply::withText('Hotovo.'), ReplyTurns::forcedFails()]);
    Turns::run($company, $room);

    return $model;
}

/**
 * Karty přiřazení ve firmě.
 *
 * @return list<array{id: string, payload: array<string, mixed>, subject: string, status: string}>
 */
function assignmentCards(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'approval')->whereRaw("payload->'command'->>'type' = ?", [AssignRoomCommand::NAME])
        ->orderBy('created_at')->get()->map(fn (object $p) => ['id' => $p->id, 'payload' => json_decode($p->payload, true), 'subject' => "{$p->subject_type}:{$p->subject_id}", 'status' => $p->status])->all());
}

/** @return list<Prompt> volání modelu tahu se zákazníkem (bez kontroly stranou) */
function customerTurnPrompts(FakeModel $model): array
{
    return array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN));
}

it('z volání vznikne karta schválení s příkazem assign_room k místnosti tahu; místnost zůstane bez člověka', function () {
    $model = proposeTurn($this->company, $this->room, $this->novakova);
    [$card] = assignmentCards($this->company);
    [$match] = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === RoomAssignmentMatch::PURPOSE));

    expect(assignmentCards($this->company))->toHaveCount(1)
        ->and($card['subject'])->toBe("room:{$this->room}")
        ->and($card['status'])->toBe('pending')
        ->and($card['payload']['command'])->toBe(['type' => AssignRoomCommand::NAME, 'input' => ['person_id' => $this->novakova]])
        ->and($card['payload']['text'])->toBe('Píše někdo, koho neznám: „píše o koupelně v Lipové“. Myslím, že je to Jana Nováková, +420 777 123 456. Mám zprávy přiřadit k tomuto člověku?')
        ->and(Rooms::room($this->company, $this->room)->person_id)->toBeNull()
        ->and(Rooms::room($this->company, $this->room)->assigned_room_id)->toBeNull()
        ->and(ReplyTurns::results($model)[0])->toBe([ProposeRoomAssignmentTool::HANDED_OVER."\n\nV tomto tahu ti zbývá volání nástrojů: ".(Turns::customerLimit() - 1).".", false])
        // Kontrola stranou dostane, co Bára o pisateli ví, a lidi firmy s otevřenými zakázkami.
        ->and(ReplyTurns::firstMessage($match))->toContain('píše o koupelně v Lipové', 'Jana Nováková', 'Rekonstrukce koupelny', 'Lipová 12, Brno');
});

it('neznámý se o možném člověku nic nedozví: tah se zákazníkem nedostane jméno ani zakázku kandidáta', function () {
    $model = proposeTurn($this->company, $this->room, $this->novakova);

    expect(customerTurnPrompts($model))->toHaveCount(2);
    foreach (customerTurnPrompts($model) as $prompt) {
        $text = json_encode([$prompt->system, $prompt->messages], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        // Každá jehla zvlášť: `not->toContain(a, b)` selže, jen když jsou v textu všechny.
        foreach (['Nováková', 'Rekonstrukce koupelny', 'Lipová 12', '777 123 456', '777123456', $this->novakova] as $needle) {
            expect($text)->not->toContain($needle);
        }
    }
});

it('po souhlasu řemeslníka přiřadí místnost přiřazení za řemeslníka, ne za parťáka', function () {
    proposeTurn($this->company, $this->room, $this->novakova);
    $user = Proposals::tradesman($this->company);

    expect(Proposals::answer($this->company, $user, assignmentCards($this->company)[0]['id'], ['decision' => 'approve'])->ok())->toBeTrue();
    app(EventConsumers::class)->run();
    $invocation = CompanyContext::run($this->company->id, fn () => DB::table('action_invocations')->where('command_type', AssignRoom::class)->sole());

    expect(Rooms::room($this->company, $this->room)->assigned_room_id)->not->toBeNull()
        ->and(Rooms::room($this->company, (string) Rooms::room($this->company, $this->room)->assigned_room_id)->person_id)->toBe($this->novakova)
        ->and($invocation->actor_kind)->toBe('tradesman')
        ->and($invocation->actor_id)->toBe($user)
        ->and($invocation->outcome)->toBe('ok');
});

it('zamítnutá karta nic nepřiřadí', function () {
    proposeTurn($this->company, $this->room, $this->novakova);

    Proposals::answer($this->company, Proposals::tradesman($this->company), assignmentCards($this->company)[0]['id'], ['decision' => 'decline']);
    app(EventConsumers::class)->run();

    expect(Rooms::room($this->company, $this->room)->assigned_room_id)->toBeNull()
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('action_invocations')->where('command_type', AssignRoom::class)->count()))->toBe(0);
});

it('bez přesvědčivé shody návrh nevznikne a místnost zůstane bez člověka', function () {
    $model = proposeTurn($this->company, $this->room, RoomAssignmentMatch::NOBODY);

    expect(assignmentCards($this->company))->toBe([])
        ->and(Rooms::room($this->company, $this->room)->assigned_room_id)->toBeNull()
        ->and(ReplyTurns::results($model)[0])->toBe([ProposeRoomAssignmentTool::HANDED_OVER."\n\nV tomto tahu ti zbývá volání nástrojů: ".(Turns::customerLimit() - 1).".", false]);
});

it('místnost s člověkem nic nenavrhuje a kontrolu stranou nezaplatí', function () {
    $room = (string) Rooms::sms($this->company, '+420777123456', 'Jak to vypadá s koupelnou?')->roomId;

    $model = proposeTurn($this->company, $room, null);

    expect(assignmentCards($this->company))->toBe([])
        ->and(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === RoomAssignmentMatch::PURPOSE))->toBe([])
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(ReplyTurns::results($model)[0][0])->toStartWith(ProposeRoomAssignmentTool::HAS_PERSON);
});

it('druhý návrh k téže místnosti nevznikne, dokud první čeká, a kontrolu stranou nezaplatí', function () {
    $model = FakeModel::swap([
        Reply::withToolCall(ProposeRoomAssignmentTool::NAME, ['clues' => 'píše o koupelně v Lipové'], id: 'call_first'),
        Reply::withText(json_encode(['person' => $this->novakova], JSON_THROW_ON_ERROR)),
        Reply::withToolCall(ProposeRoomAssignmentTool::NAME, ['clues' => 'koupelna v Lipové, obklad'], id: 'call_second'),
        Reply::withText('Hotovo.'),
    ]);

    Turns::run($this->company, $this->room);

    expect(assignmentCards($this->company))->toHaveCount(1)
        ->and(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === RoomAssignmentMatch::PURPOSE))->toHaveCount(1)
        ->and(ReplyTurns::results($model)[1][0])->toStartWith(ProposeRoomAssignmentTool::HANDED_OVER);
});

it('kandidáti jsou jen lidé firmy tahu', function () {
    $b = Companies::create('Dvořák podlahy');
    $foreign = People::create($b, 'Karel Svoboda', '+420602111222');
    Jobs::create($b, $foreign, 'Koupelna Lipová', 'Lipová 14, Brno');

    $model = proposeTurn($this->company, $this->room, RoomAssignmentMatch::NOBODY);
    [$match] = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === RoomAssignmentMatch::PURPOSE));

    expect(ReplyTurns::firstMessage($match))->toContain('Jana Nováková');
    foreach (['Karel Svoboda', 'Koupelna Lipová', 'Lipová 14', $foreign] as $needle) {
        expect(ReplyTurns::firstMessage($match))->not->toContain($needle);
    }
});

it('kartu přiřazení nejde založit pro člověka jiné firmy, místnost s člověkem ani jiný subjekt než místnost', function (Closure $card, string $code) {
    $b = Companies::create('Dvořák podlahy');
    [$personId, $roomId, $subject] = $card($this, People::create($b, 'Karel Svoboda', '+420602111222'));

    $result = Proposals::raise($this->company, 'approval', ['text' => 'Přiřadit?', 'command' => ['type' => AssignRoomCommand::NAME, 'input' => ['person_id' => $personId]]], $roomId, subjectType: $subject);

    expect($result->ok())->toBeFalse()
        ->and($result->data['code'])->toBe($code)
        ->and(assignmentCards($this->company))->toBe([]);
})->with([
    'člověk jiné firmy' => [fn ($test, string $foreign) => [$foreign, $test->room, 'room'], 'invalid_payload'],
    'místnost s člověkem' => [fn ($test) => [$test->novakova, (string) Rooms::sms($test->company, '+420777123456', 'Ahoj.')->roomId, 'room'], 'invalid_subject'],
    'jiný subjekt' => [fn ($test) => [$test->novakova, $test->room, 'test_subject'], 'invalid_subject'],
]);

it('shoda i neshoda skončí pro neznámého stejně: stejný výsledek volání, stejná odpověď nebo záloha', function (string $channel, bool $matches, array $sent) {
    Outbound::registerTestModules();
    $room = $channel === 'email'
        ? (string) Rooms::receive($this->company, new IncomingMessage('email', 'postmark', (string) Str::uuid7(), 'Dobrý den, jak to vypadá s koupelnou v Lipové?'))->roomId
        : $this->room;
    $model = FakeModel::swap([
        Reply::withToolCall(ProposeRoomAssignmentTool::NAME, ['clues' => 'píše o koupelně v Lipové'], id: 'call_propose'),
        Reply::withText(json_encode(['person' => $matches ? $this->novakova : RoomAssignmentMatch::NOBODY], JSON_THROW_ON_ERROR)),
        Reply::withText('Hotovo.'),
        ReplyTurns::forced('S kým prosím mluvím?'),
        ReplyTurns::checkPasses(),
    ]);

    Turns::run($this->company, $room);

    expect(assignmentCards($this->company))->toHaveCount($matches ? 1 : 0)
        ->and(ReplyTurns::results($model)[0])->toBe([ProposeRoomAssignmentTool::HANDED_OVER."\n\nV tomto tahu ti zbývá volání nástrojů: ".(Turns::customerLimit() - 1).".", false])
        // Karta přiřazení vynucenou odpověď nevypne (review #1116 S2): kam jde odepsat, přijde odpověď, jinak záloha.
        ->and(array_column(Turns::outbound($this->company, $room), 'body'))->toBe($sent)
        ->and(Turns::handoffs($this->company))->toHaveCount($channel === 'email' ? 0 : 1);
})->with([
    // První zpráva místnosti začíná představením Báry.
    'e-mail, shoda' => ['email', true, ['Dobrý den, jsem Bára, AI asistentka řemeslníka. S kým prosím mluvím?']],
    'e-mail, nikdo' => ['email', false, ['Dobrý den, jsem Bára, AI asistentka řemeslníka. S kým prosím mluvím?']],
    'skrytá SMS, shoda' => ['sms', true, ['Dobrý den, jsem Bára, AI asistentka řemeslníka. '.ReplyTurns::HANDOFF_TEXT]],
    'skrytá SMS, nikdo' => ['sms', false, ['Dobrý den, jsem Bára, AI asistentka řemeslníka. '.ReplyTurns::HANDOFF_TEXT]],
]);

it('člověk s otevřenou zakázkou i člověk se jménem jsou v nabídce i za stovkou novějších lidí bez jména (relace výlohy)', function () {
    $svoboda = People::create($this->company, 'Karel Svoboda', '+420602111222');
    foreach (range(1, RoomAssignmentMatch::MAX_CANDIDATES) as $i) {
        People::create($this->company, null, sprintf('+42073100%04d', $i));
    }

    $model = proposeTurn($this->company, $this->room, RoomAssignmentMatch::NOBODY);
    [$match] = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === RoomAssignmentMatch::PURPOSE));

    expect(json_decode(ReplyTurns::firstMessage($match), true, flags: JSON_THROW_ON_ERROR)['people'])
        ->toBe([
            ['id' => $this->novakova, 'name' => 'Jana Nováková', 'open_jobs' => [['title' => 'Rekonstrukce koupelny', 'address' => 'Lipová 12, Brno']]],
            ['id' => $svoboda, 'name' => 'Karel Svoboda', 'open_jobs' => []],
        ]);
});

it('karta po ručním přiřazení místnost nepřeřadí: schválení skončí neprovedeno a místnost zůstane u ručně přiřazeného', function () {
    proposeTurn($this->company, $this->room, $this->novakova);
    $svoboda = People::create($this->company, 'Karel Svoboda', '+420602111222');
    expect(CompanyActions::run($this->company, new AssignRoom($this->room, $svoboda))->ok())->toBeTrue();
    $assigned = (string) Rooms::room($this->company, $this->room)->assigned_room_id;

    Proposals::answer($this->company, Proposals::tradesman($this->company), assignmentCards($this->company)[0]['id'], ['decision' => 'approve']);
    app(EventConsumers::class)->run();
    $card = CompanyContext::run($this->company->id, fn () => DB::table('proposals')->where('id', assignmentCards($this->company)[0]['id'])->sole());

    expect(Rooms::room($this->company, $this->room)->assigned_room_id)->toBe($assigned)
        ->and(Rooms::room($this->company, $assigned)->person_id)->toBe($svoboda)
        ->and($card->outcome)->toBe('failed');
});

it('kontrola stranou je levné volání stranou: v aplikaci off a low, v evalu přepsání tahu', function () {
    $model = new FakeModel([Reply::withText('{"person":"nobody"}'), Reply::withText('{"person":"nobody"}')]);
    $match = app(RoomAssignmentMatch::class, ['model' => $model]);

    $match->candidate($this->company->id, 'píše o koupelně v Lipové');
    app(TurnModes::class)->override(Thinking::Adaptive, Effort::Medium);
    $match->candidate($this->company->id, 'píše o koupelně v Lipové');

    expect(array_map(fn (Prompt $prompt) => [$prompt->thinking, $prompt->effort], $model->prompts()))
        ->toBe([[Thinking::Off, Effort::Low], [Thinking::Adaptive, Effort::Medium]]);
});

it('obnovené volání po pádu vrátí týž výsledek, druhou kartu nezaloží a kontrolu stranou znovu nezaplatí', function () {
    proposeTurn($this->company, $this->room, $this->novakova);
    $turn = Turns::first($this->company);
    $key = CompanyContext::run($this->company->id, fn () => DB::table('proposals')->where('id', assignmentCards($this->company)[0]['id'])->value('idempotency_key'));
    $model = FakeModel::swap([]);

    $outcome = app(ProposeRoomAssignmentTool::class)->run(new ToolCall('call_propose', ProposeRoomAssignmentTool::NAME, json_encode(['clues' => 'píše o koupelně v Lipové'], JSON_THROW_ON_ERROR)), new ToolRun($turn, $key, Actor::assistant($this->company->id)));

    expect([$outcome->text, $outcome->isError])->toBe([ProposeRoomAssignmentTool::HANDED_OVER, false])
        ->and($outcome->proposalId)->toBe(assignmentCards($this->company)[0]['id'])
        ->and(assignmentCards($this->company))->toHaveCount(1)
        ->and($model->prompts())->toBe([]);
});
