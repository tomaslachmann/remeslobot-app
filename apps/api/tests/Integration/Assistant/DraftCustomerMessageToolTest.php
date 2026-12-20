<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\ClaimChecks\Kinds\DictatedMessage\DictatedMessageCheck;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\DraftCustomerMessage\DraftCustomerMessageTool;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Company\Persona\AssistantGender;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\Conversation\Kinds\ProposalRef\ProposalEntries;
use App\Domain\Events\EventConsumers;
use App\Domain\Events\EventTypes;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\ProposalWording;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\ToolClasses;
use Tests\Support\Assistant\ToolMemories;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Conversations;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Zpráva zákazníkovi na pokyn řemeslníka přes šev tahu s falešným modelem (#631). Zakladatel:
 * „Jen tvrdé kontroly“; Bára zprávu připraví, řemeslník ji schválí a ona ji odešle. Zákazník
 * bez schválení nedostane nic, příjemce je vždy z databáze.
 */

uses(CleanDatabase::class);

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

beforeEach(function () {
    TradesmanTurns::install();
    Outbound::registerTestModules();
    Outbound::at('2026-11-09 10:00');
    Queue::fake();
    $this->scene = Appointments::scene();
    draftDrain();
});

const DRAFT_TEXT = 'Dnes přijdu asi o hodinu později.';

const DRAFT_INSTRUCTION = 'Napiš Novákové, že přijdu později.';

function draftDrain(): void
{
    do {
        $processed = app(EventConsumers::class)->run();
    } while ($processed > 0);
}

/**
 * Jana Nováková, která firmě napsala; vrátí její ID a místnost.
 *
 * @return array{person: string, room: string}
 */
function novakova(Appointments $scene, string $phone = '+420777555444'): array
{
    $person = People::create($scene->company, 'Jana Nováková', $phone);
    $room = (string) Rooms::sms($scene->company, $phone, 'Kdy dorazíte?')->roomId;
    draftDrain();

    return ['person' => $person, 'room' => $room];
}

/**
 * Řemeslník nadiktuje pokyn a Bára připraví kartu. Bez `claims` ve vstupu se zpráva opře o jeho pokyn
 * (`tradesman_said`); `$checked` = kontrola proti diktátu proběhne a projde (kandidáti a chyby ji nevolají).
 *
 * @param  array<string, mixed>|Closure(Prompt): array<string, mixed>  $input  vstup volání, nebo odvozený z promptu (paměť nástrojů)
 */
function draftCall(Appointments $scene, array|Closure $input = ['name' => 'Jana Nováková', 'text' => DRAFT_TEXT], bool $checked = true): FakeModel
{
    $call = fn (Prompt $prompt) => Reply::withToolCall(DraftCustomerMessageTool::NAME, ['claims' => TradesmanTurns::saidClaims($scene), ...($input instanceof Closure ? $input($prompt) : $input)], id: 'call_draft');
    $model = TradesmanTurns::ask($scene, DRAFT_INSTRUCTION, [$call, ...($checked ? [ReplyTurns::checkPasses()] : []), Reply::withText('Máš to na kartě ke schválení.')]);
    draftDrain();

    return $model;
}

/** `person_id` kandidáta z výsledku `draft_customer_message` v bloku paměti, jehož identifikátor obsahuje `$identifier`. */
function draftRememberedCandidate(Prompt $prompt, string $identifier): string
{
    $candidates = json_decode(explode("\n\n", ToolMemories::remembered($prompt, DraftCustomerMessageTool::NAME)['result'])[0], true, flags: JSON_THROW_ON_ERROR)['body']['candidates'];
    $chosen = array_values(array_filter($candidates, fn (array $candidate) => str_contains((string) $candidate['identifier'], $identifier)));
    expect($chosen)->toHaveCount(1);

    return $chosen[0]['person_id'];
}

/** Výsledek volání nástroje, jak ho dostal model, bez poznámky tahu o zbývajících voláních a bez věty o čekajícím kroku (kontrola proti diktátu se přeskočí). */
function draftResult(FakeModel $model): string
{
    $turn = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose !== DictatedMessageCheck::NAME));

    return ReplyTurns::withoutCardId(explode("\n\nV tomto tahu", array_last($turn[1]->messages)->content[0]->content)[0]);
}

/** @return list<array<string, mixed>> karty schválení firmy */
function draftCards(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => DB::table('proposals')->where('type', 'approval')->orderBy('created_at')->orderBy('id')->get()->map(fn (object $card) => (array) $card)->all());
}

/** @return list<RoomMessage> odchozí zprávy firmy */
function draftOutbound(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => RoomMessage::query()->where('direction', MessageDirection::Outbound)->get()->all());
}

function draftAnswer(Appointments $scene, string $decision, ?string $userId = null): string
{
    $card = (string) draftCards($scene)[0]['id'];
    Proposals::answer($scene->company, $userId ?? $scene->workerId, $card, ['decision' => $decision]);
    draftDrain();

    return $card;
}

it('„Napiš Novákové“: karta s tím, co odejde, bez souhlasu nic neodešlo; po schválení je zařazená zpráva s tím textem ve správné místnosti', function () {
    $target = novakova($this->scene);
    People::create($this->scene->company, 'Petr Malý', '+420602000111');
    Rooms::sms($this->scene->company, '+420602000111', 'Dobrý den.');

    $model = draftCall($this->scene);
    $card = draftCards($this->scene)[0];
    $payload = json_decode($card['payload'], true);

    expect(draftOutbound($this->scene))->toBe([])
        ->and($card['subject_type'])->toBe('room')
        ->and($card['subject_id'])->toBe($target['room'])
        ->and($payload['text'])->toBe('Komu: Jana Nováková, +420 777 555 444. Napsala bych takhle. Můžu to poslat?')
        ->and($payload['command'])->toEqual(['type' => 'customer_reply', 'input' => ['initiated_by' => 'tradesman', 'reply' => ['text' => DRAFT_TEXT], 'reply_to_input_id' => null]])
        ->and(draftResult($model))->toBe(DraftCustomerMessageTool::READY);

    draftAnswer($this->scene, 'approve');
    $sent = draftOutbound($this->scene);

    expect($sent)->toHaveCount(1)
        ->and($sent[0]->room_id)->toBe($target['room'])
        ->and($sent[0]->body)->toBe(DRAFT_TEXT)
        ->and($sent[0]->initiated_by)->toBe(InitiatedBy::Tradesman)
        ->and($sent[0]->approved_by)->toBe($this->scene->workerId)
        ->and($sent[0]->author_kind)->toBe(AuthorKind::Tradesman)
        ->and($sent[0]->author_user_id)->toBe($this->scene->workerId);

    // Zpráva řemeslníka, jím schválená: odejde beze změny, bez představení AI (#1211).
    Outbound::dispatch('2026-11-09 10:05');

    expect(draftOutbound($this->scene)[0]->body)->toBe(DRAFT_TEXT);
});

it('karta o představení nemluví a text odejde beze změny', function () {
    novakova($this->scene);
    draftCall($this->scene);
    draftAnswer($this->scene, 'approve');
    Outbound::dispatch('2026-11-09 10:05');

    draftCall($this->scene, ['name' => 'Jana Nováková', 'text' => 'Už je na cestě.']);
    $card = (string) draftCards($this->scene)[1]['id'];
    Proposals::answer($this->scene->company, $this->scene->workerId, $card, ['decision' => 'approve']);
    draftDrain();
    Outbound::dispatch('2026-11-09 10:10');

    expect(json_decode(draftCards($this->scene)[1]['payload'], true)['text'])->toBe('Komu: Jana Nováková, +420 777 555 444. Napsala bych takhle. Můžu to poslat?')
        ->and(draftOutbound($this->scene)[1]->body)->toBe('Už je na cestě.');
});

it('zamítnutá karta nic nepošle a Bára to ví z výsledku od systému', function () {
    novakova($this->scene);
    draftCall($this->scene);

    $card = draftAnswer($this->scene, 'decline');

    expect(draftOutbound($this->scene))->toBe([])
        ->and(Proposals::load($this->scene->company, $card)->outcome)->toBe(SettlementOutcome::Declined)
        ->and(array_last(TradesmanTurns::entries($this->scene)))->toEqual(['proposal_outcome', ['starts_turn' => true]]);
});

it('obnovený tah po pádu před zápisem výsledku druhou kartu nezaloží', function () {
    $target = novakova($this->scene);
    Turns::breakInserts('assistant_turn_steps', 'tool_result');

    $call = fn () => Reply::withToolCall(DraftCustomerMessageTool::NAME, ['name' => 'Jana Nováková', 'text' => DRAFT_TEXT, 'claims' => TradesmanTurns::saidClaims($this->scene)], id: 'call_draft');
    expect(fn () => TradesmanTurns::ask($this->scene, DRAFT_INSTRUCTION, [$call, ReplyTurns::checkPasses()]))->toThrow(TurnFailed::class);
    expect(draftCards($this->scene))->toHaveCount(1);

    Turns::repairInserts();
    // Člověk se mezitím přejmenoval: obnova ho znovu nehledá, jinak by řekla „nikoho takového“.
    DB::connection(Connections::OWNER)->table('persons')->where('id', $target['person'])->update(['display_name' => 'Jana Dvořáková']);
    $model = FakeModel::swap([Reply::withText('Máš to na kartě.')]);
    TradesmanTurns::run($this->scene);

    expect(draftCards($this->scene))->toHaveCount(1)
        ->and(ReplyTurns::withoutCardId(explode("\n\nV tomto tahu", array_last($model->prompts()[0]->messages)->content[0]->content)[0]))->toBe(DraftCustomerMessageTool::READY)
        ->and($model->remaining())->toBe(0)
        ->and(draftOutbound($this->scene))->toBe([]);
});

it('karta se v rozhovoru ukáže na místě, kde vznikla, jako proposal_ref tahu', function () {
    novakova($this->scene);

    draftCall($this->scene);
    $entries = TradesmanTurns::api($this->scene);
    $turn = Turns::all($this->scene->company)[0];

    expect(array_column($entries, 'kind'))->toBe(['text_user', 'text_assistant', 'proposal_ref'])
        ->and($entries[2]['proposal_id'])->toBe(draftCards($this->scene)[0]['id'])
        ->and($entries[2]['turn_id'])->toBe($turn->id)
        ->and($entries[2]['author'])->toBe('assistant');
});

it('izolace firem: člověk z jiné firmy dopadne jako neexistující, jménem i ID, a karta nevznikne', function () {
    $other = Appointments::scene(Companies::create('Novák instalace'), '602333444');
    $foreign = novakova($other);
    BlindFake::knows($foreign['person'], 'schválně poslaný člověk jiné firmy: test hlídá, že ho firma tahu nenajde');

    $byId = draftCall($this->scene, ['name' => 'Jana Nováková', 'person_id' => $foreign['person'], 'text' => DRAFT_TEXT], checked: false);

    expect(draftResult($byId))->toBe(DraftCustomerMessageTool::NOBODY)
        ->and(draftCards($this->scene))->toBe([])
        ->and(draftCards($other))->toBe([]);

    $byName = draftCall($this->scene, checked: false);

    expect(draftResult($byName))->toBe(DraftCustomerMessageTool::NOBODY)
        ->and(draftCards($this->scene))->toBe([]);
});

it('parťák za jiného člena firmy: karta je v jeho rozhovoru, ne u kolegy, a schvaluje ji on', function () {
    novakova($this->scene);
    $colleague = Companies::user();
    Companies::addMember($this->scene->company, $colleague);
    $scene = new Appointments($this->scene->company, $colleague->id, $this->scene->customerId, $this->scene->jobId);

    draftCall($scene);
    draftAnswer($scene, 'approve');

    expect(array_column(TradesmanTurns::entries($scene), 0))->toBe(['text_user', 'text_assistant', 'proposal_ref', 'proposal_outcome'])
        ->and(TradesmanTurns::entries($this->scene))->toBe([])
        ->and(draftOutbound($scene)[0]->approved_by)->toBe($colleague->id);
});

it('víc lidí stejného jména: karta nevznikne, model dostane kandidáty a s person_id ji založí správnému', function () {
    novakova($this->scene);
    $second = novakova($this->scene, '+420602555666');
    TimeTravel::to($this, '2026-11-09 10:00');

    $model = draftCall($this->scene, checked: false);

    expect(draftCards($this->scene))->toBe([])
        ->and(draftResult($model))->toContain($second['person'])->toContain(DraftCustomerMessageTool::AFTER_CANDIDATES);
    // Druhá zpráva o čtyři minuty později: kandidáta s číslem 602 vezme fake z bloku paměti nástrojů.
    TimeTravel::to($this, '2026-11-09 10:04');

    draftCall($this->scene, fn (Prompt $prompt) => ['name' => 'Jana Nováková', 'person_id' => draftRememberedCandidate($prompt, '602'), 'text' => DRAFT_TEXT]);

    expect(draftCards($this->scene))->toHaveCount(1)
        ->and(draftCards($this->scene)[0]['subject_id'])->toBe($second['room']);
});

it('člověk, který nikdy nepsal, se zapsaným číslem: karta mu založí místnost a po schválení zpráva odejde SMS (#1926)', function () {
    $person = People::create($this->scene->company, 'Jana Nováková', '+420777555444');

    draftCall($this->scene);
    $room = CompanyContext::run($this->scene->company->id, fn () => RoomCustomer::roomIdOfPerson($person));
    Proposals::answer($this->scene->company, $this->scene->workerId, (string) draftCards($this->scene)[0]['id'], ['decision' => 'approve']);
    draftDrain();

    expect($room)->not->toBeNull()
        ->and(draftCards($this->scene)[0]['subject_id'])->toBe($room)
        ->and(draftOutbound($this->scene))->toHaveCount(1)
        ->and(draftOutbound($this->scene)[0])->room_id->toBe($room)->channel->toBe('sms')->reply_to_id->toBeNull()
        // První zpráva nese podpis už na kartě (#1591, `DraftSignOffTest`) a odejde přesně text karty.
        ->body->toStartWith(DRAFT_TEXT."\n\n")->toBe(json_decode(draftCards($this->scene)[0]['payload'], true)['command']['input']['reply']['text']);
});

it('jedna shoda podle části jména jistotou není: karta nevznikne a s person_id ji model založí', function () {
    $target = novakova($this->scene);
    TimeTravel::to($this, '2026-11-09 10:00');

    $model = draftCall($this->scene, ['name' => 'Nováková', 'text' => DRAFT_TEXT], checked: false);

    expect(draftCards($this->scene))->toBe([])
        ->and(draftResult($model))->toContain($target['person'])->toContain(DraftCustomerMessageTool::AFTER_CANDIDATES);
    // Druhá zpráva o čtyři minuty později: kandidáta vezme fake z bloku paměti nástrojů.
    TimeTravel::to($this, '2026-11-09 10:04');

    draftCall($this->scene, fn (Prompt $prompt) => ['name' => 'Nováková', 'person_id' => draftRememberedCandidate($prompt, '777'), 'text' => DRAFT_TEXT]);

    expect(draftCards($this->scene)[0]['subject_id'])->toBe($target['room']);
});

it('telefon ve jméně určí člověka jistě a karta vznikne rovnou', function () {
    $target = novakova($this->scene);

    draftCall($this->scene, ['name' => '+420777555444', 'text' => DRAFT_TEXT]);

    expect(draftCards($this->scene))->toHaveCount(1)
        ->and(draftCards($this->scene)[0]['subject_id'])->toBe($target['room']);
});

it('Janu a Petru Novákovou řemeslník na kartě rozezná', function () {
    novakova($this->scene);
    $petra = People::create($this->scene->company, 'Petra Nováková', '+420602555666');
    Rooms::sms($this->scene->company, '+420602555666', 'Dobrý den.');
    BlindFake::knows($petra, 'člověk z přípravy testu; Bára ho má z hledání nebo z kandidátů, test hlídá jen hlavičku karty');

    draftCall($this->scene, ['name' => 'Petra Nováková', 'person_id' => $petra, 'text' => DRAFT_TEXT]);

    expect(json_decode(draftCards($this->scene)[0]['payload'], true)['text'])->toStartWith('Komu: Petra Nováková, +420 602 555 666.');
});

it('do místnosti, kde není jak doručit, karta nevznikne', function () {
    $target = novakova($this->scene);
    People::unreachable($target['person']);
    BlindFake::knows($target['person'], 'člověk z přípravy testu; Bára ho má z hledání, test hlídá místnost bez doručení');

    $model = draftCall($this->scene, ['name' => 'Jana Nováková', 'person_id' => $target['person'], 'text' => DRAFT_TEXT], checked: false);

    expect(draftResult($model))->toBe(DraftCustomerMessageTool::UNREACHABLE)
        ->and(draftCards($this->scene))->toBe([]);
});

it('tichá noc na pokyn řemeslníka neplatí: schválená karta ve 23:00 nečeká do rána', function () {
    novakova($this->scene);
    Outbound::at('2026-11-09 23:00');
    draftCall($this->scene);
    draftAnswer($this->scene, 'approve');

    expect(draftOutbound($this->scene)[0])->initiated_by->toBe(InitiatedBy::Tradesman)->held_until->toBeNull();
});

it('čtvrtá zpráva za den na pokyn řemeslníka odejde, strop hlídá jen to, co Bára zahájí sama', function () {
    $target = novakova($this->scene);
    foreach (range(1, 3) as $ignored) {
        Outbound::send($this->scene->company, $target['room'], new ReminderTemplate, InitiatedBy::Assistant);
    }
    Outbound::dispatch('2026-11-09 10:05');
    draftCall($this->scene);
    draftAnswer($this->scene, 'approve');

    Outbound::dispatch('2026-11-09 10:10');

    expect(array_map(fn (RoomMessage $message) => $message->status?->value, draftOutbound($this->scene)))->toBe(['sent', 'sent', 'sent', 'sent']);
});

it('karta z tahu Hlídače zůstává `assistant`, i když v obsahu tvrdí původ řemeslníka', function () {
    $target = novakova($this->scene);
    $company = $this->scene->company;
    $card = Proposals::id(Proposals::send($company, Proposals::make('approval', ['text' => 'Poslat?', 'command' => ['type' => 'customer_reply', 'input' => ['initiated_by' => 'tradesman', 'reply' => ['text' => DRAFT_TEXT], 'reply_to_input_id' => null]]], $target['room'], turnId: Turns::finished($company, AssistantMode::Watcher, $target['room']))));

    Proposals::answer($company, $this->scene->workerId, $card, ['decision' => 'approve']);
    draftDrain();

    expect(draftOutbound($this->scene)[0]->initiated_by)->toBe(InitiatedBy::Assistant);
});

it('prázdné znění kartu nezaloží', function () {
    novakova($this->scene);

    $model = draftCall($this->scene, ['name' => 'Jana Nováková', 'text' => "  \n "], checked: false);

    expect(draftResult($model))->toBe(DraftCustomerMessageTool::NO_TEXT)
        ->and(draftCards($this->scene))->toBe([]);
});

it('věta karty je v rodě persony', function () {
    app()->instance(AssistantPersonas::class, new class implements AssistantPersonas
    {
        public function of(string $companyId): AssistantPersona
        {
            return new AssistantPersona('Karel', AssistantGender::Male, TradesmanAddress::Informal);
        }
    });
    novakova($this->scene);

    draftCall($this->scene);

    expect(json_decode(draftCards($this->scene)[0]['payload'], true)['text'])->toBe('Komu: Jana Nováková, +420 777 555 444. Napsal bych takhle. Můžu to poslat?');
});

it('když po schválení není kam psát, výsledek od systému Báře řekne lidsky proč a nic neodejde', function () {
    $target = novakova($this->scene);
    draftCall($this->scene);
    $before = TradesmanTurns::entries($this->scene);
    $card = (string) draftCards($this->scene)[0]['id'];
    DB::connection(Connections::OWNER)->table('room_messages')->where('room_id', $target['room'])->delete();
    People::unreachable($target['person']);

    Proposals::answer($this->scene->company, $this->scene->workerId, $card, ['decision' => 'approve']);
    draftDrain();

    expect(Proposals::load($this->scene->company, $card)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(draftOutbound($this->scene))->toBe([])
        ->and(TradesmanTurns::entries($this->scene))->toEqual([...$before, ['proposal_outcome', ['starts_turn' => true]]])
        ->and(CompanyContext::run($this->scene->company->id, fn () => app(ProposalWording::class)->answer(Proposals::load($this->scene->company, $card))))->toBe('Schváleno, ale nešlo to: Zákazníkovi není kam napsat, žádná jeho zpráva tu není.');
    Queue::assertPushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->subjectType === 'conversation');
});

it('#777 Bára řekne výsledek jménem kolegy a zákazníka, jednou a jen vlastníkovi', function (string $decision, bool $removeMessages, SettlementOutcome $outcome, string $text) {
    $scene = $this->scene;
    $company = $scene->company;
    $colleague = Proposals::namedTradesman($company, 'Petr');
    $other = Companies::create('Jiná firma');
    $stranger = Proposals::tradesman($other);
    $target = novakova($scene);
    draftCall($scene);
    DB::connection(Connections::OWNER)->table('persons')->where('id', $target['person'])->update(['short_name' => 'Nováková', 'initial' => 'N', 'name_forms' => json_encode(['genitive' => 'Novákové', 'dative' => 'Novákové', 'accusative' => 'Novákovou', 'instrumental' => 'Novákovou'])]);
    $card = (string) draftCards($scene)[0]['id'];
    $before = TradesmanTurns::entries($scene);

    expect(fn () => Proposals::answer($other, $stranger, $card, ['decision' => $decision]))
        ->toThrow(ModelNotFoundException::class);

    if ($removeMessages) {
        DB::connection(Connections::OWNER)->table('room_messages')->where('room_id', $target['room'])->delete();
        People::unreachable($target['person']);
    }

    expect(Proposals::answer($company, $colleague, $card, ['decision' => $decision])->ok())->toBeTrue();
    draftDrain();

    CompanyContext::run($company->id, function () use ($card) {
        $row = DB::table('domain_events')->where('type', 'proposal.settled')->where('aggregate_id', $card)->first();
        app(ProposalEntries::class)->handle(StoredEvent::fromRow($row, app(EventTypes::class)));
    });
    draftDrain();

    expect(Proposals::load($company, $card)->outcome)->toBe($outcome)
        ->and(TradesmanTurns::entries($scene))->toEqual([...$before, ['text_assistant', ['text' => $text]]])
        ->and(Conversations::visible($company, $colleague))->toBe(0)
        ->and(Conversations::visible($other, $stranger))->toBe(0);
    expect(array_map(fn (RoomMessage $message) => $message->body, draftOutbound($scene)))
        ->toBe($outcome === SettlementOutcome::Approved ? [DRAFT_TEXT] : []);
})->with([
    'schváleno' => ['approve', false, SettlementOutcome::Approved, 'Odpověď pro Novákovou má Petr schválenou.'],
    'odeslání selhalo' => ['approve', true, SettlementOutcome::Failed, 'Odpověď pro Novákovou má Petr schválenou, ale odeslat se ji nepovedlo.'],
    'zamítnuto' => ['decline', false, SettlementOutcome::Declined, 'Odpověď pro Novákovou má Petr zamítnutou.'],
]);

it('#777 bez 4. pádu jména a bez jména člena věta nic neskloňuje ani neurčuje rod', function () {
    $colleague = Proposals::namedTradesman($this->scene->company, null);
    $target = novakova($this->scene);
    draftCall($this->scene);
    $card = (string) draftCards($this->scene)[0]['id'];
    DB::connection(Connections::OWNER)->table('room_messages')->where('room_id', $target['room'])->delete();
    People::unreachable($target['person']);

    expect(Proposals::answer($this->scene->company, $colleague, $card, ['decision' => 'approve'])->ok())->toBeTrue();
    draftDrain();

    expect(array_last(TradesmanTurns::entries($this->scene)))->toEqual(['text_assistant', ['text' => 'Odpověď pro zákazníka (Jana Nováková) má někdo z firmy schválenou, ale odeslat se ji nepovedlo.']]);
});

it('nástroj je jen v režimu řemeslníka, není odchozí a vejde se do rozpočtu schémat', function () {
    $tools = app(TurnTools::class);
    $names = fn (AssistantMode $mode) => array_map(fn (TurnTool $tool) => $tool->name(), $tools->forMode($mode));

    expect($names(AssistantMode::Tradesman))->toContain(DraftCustomerMessageTool::NAME)
        ->and($names(AssistantMode::Customer))->not->toContain(DraftCustomerMessageTool::NAME)
        ->and($names(AssistantMode::Phone))->not->toContain(DraftCustomerMessageTool::NAME)
        ->and($names(AssistantMode::Watcher))->not->toContain(DraftCustomerMessageTool::NAME)
        ->and($names(AssistantMode::Dictation))->not->toContain(DraftCustomerMessageTool::NAME)
        ->and(ToolClasses::of($tools->get(DraftCustomerMessageTool::NAME)))->toBe('write_internal')
        ->and($tools->budget(AssistantMode::Tradesman)->violations())->toBe([]);
});
