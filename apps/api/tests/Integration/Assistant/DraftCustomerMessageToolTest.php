<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\DraftCustomerMessage\DraftCustomerMessageTool;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Company\Persona\AssistantGender;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\Events\EventConsumers;
use App\Domain\People\Actions\NamePerson;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ToolClasses;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Zpráva zákazníkovi na pokyn řemeslníka přes šev tahu s falešným modelem (#631). Zakladatel:
 * „Jen tvrdé kontroly“; Bára zprávu připraví, řemeslník ji schválí a ona ji odešle. Zákazník
 * bez schválení nedostane nic, příjemce je vždy z databáze.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    TradesmanTurns::install();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    Queue::fake();
    $this->scene = Appointments::scene();
    draftDrain();
});

const DRAFT_TEXT = 'Dobrý den, dnes přijdu asi o hodinu později. Omlouvám se.';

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

function declined(Appointments $scene, string $person): void
{
    People::run($scene->company, new NamePerson($person, null, ['short_name' => 'Nováková', 'initial' => 'N', 'genitive' => 'Novákové', 'dative' => 'Novákové', 'accusative' => 'Novákovou', 'instrumental' => 'Novákovou']));
}

/** @param array<string, string> $input */
function draftCall(Appointments $scene, array $input = ['name' => 'Nováková', 'text' => DRAFT_TEXT]): FakeModel
{
    $model = TradesmanTurns::ask($scene, DRAFT_INSTRUCTION, [Reply::withToolCall(DraftCustomerMessageTool::NAME, $input, id: 'call_draft'), Reply::withText('Máš to na kartě ke schválení.')]);
    draftDrain();

    return $model;
}

/** Výsledek volání nástroje, jak ho dostal model, bez poznámky tahu o zbývajících voláních. */
function draftResult(FakeModel $model): string
{
    return explode("\n\nV tomto tahu", array_last($model->prompts()[1]->messages)->content[0]->content)[0];
}

/** @return list<array<string, mixed>> karty schválení firmy */
function draftCards(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => DB::table('proposals')->where('type', 'approval')->orderBy('created_at')->get()->map(fn (object $card) => (array) $card)->all());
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
    declined($this->scene, $target['person']);
    People::create($this->scene->company, 'Petr Malý', '+420602000111');
    Rooms::sms($this->scene->company, '+420602000111', 'Dobrý den.');

    $model = draftCall($this->scene);
    $card = draftCards($this->scene)[0];
    $payload = json_decode($card['payload'], true);

    expect(draftOutbound($this->scene))->toBe([])
        ->and($card['subject_type'])->toBe('room')
        ->and($card['subject_id'])->toBe($target['room'])
        ->and($payload['text'])->toBe('Novákové bych napsala takhle. Můžu to poslat?')
        ->and($payload['command'])->toEqual(['type' => 'customer_reply', 'input' => ['initiated_by' => 'tradesman', 'reply' => ['text' => DRAFT_TEXT], 'reply_to_input_id' => null]])
        ->and(draftResult($model))->toBe(DraftCustomerMessageTool::READY);

    draftAnswer($this->scene, 'approve');
    $sent = draftOutbound($this->scene);

    expect($sent)->toHaveCount(1)
        ->and($sent[0]->room_id)->toBe($target['room'])
        ->and($sent[0]->body)->toContain(DRAFT_TEXT)
        ->and($sent[0]->initiated_by)->toBe(InitiatedBy::Tradesman)
        ->and($sent[0]->approved_by)->toBe($this->scene->workerId);
});

it('zamítnutá karta nic nepošle a Bára to ví jako jeho slova', function () {
    novakova($this->scene);
    draftCall($this->scene);

    $card = draftAnswer($this->scene, 'decline');

    expect(draftOutbound($this->scene))->toBe([])
        ->and(Proposals::load($this->scene->company, $card)->outcome)->toBe(SettlementOutcome::Declined)
        ->and(array_last(TradesmanTurns::entries($this->scene)))->toEqual(['text_user', ['text' => 'Nechci to.']]);
});

it('obnovený tah po pádu před zápisem výsledku druhou kartu nezaloží', function () {
    novakova($this->scene);
    Turns::breakInserts('assistant_turn_steps', 'tool_result');

    expect(fn () => TradesmanTurns::ask($this->scene, DRAFT_INSTRUCTION, [Reply::withToolCall(DraftCustomerMessageTool::NAME, ['name' => 'Nováková', 'text' => DRAFT_TEXT], id: 'call_draft')]))->toThrow(TurnFailed::class);
    expect(draftCards($this->scene))->toHaveCount(1);

    Turns::repairInserts();
    $model = FakeModel::swap([Reply::withText('Máš to na kartě.')]);
    TradesmanTurns::run($this->scene);

    expect(draftCards($this->scene))->toHaveCount(1)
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

    $byId = draftCall($this->scene, ['name' => 'Nováková', 'person_id' => $foreign['person'], 'text' => DRAFT_TEXT]);

    expect(draftResult($byId))->toBe(DraftCustomerMessageTool::NOBODY)
        ->and(draftCards($this->scene))->toBe([])
        ->and(draftCards($other))->toBe([]);

    $byName = draftCall($this->scene);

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

    expect(array_column(TradesmanTurns::entries($scene), 0))->toBe(['text_user', 'text_assistant', 'proposal_ref', 'text_user'])
        ->and(TradesmanTurns::entries($this->scene))->toBe([])
        ->and(draftOutbound($scene)[0]->approved_by)->toBe($colleague->id);
});

it('víc lidí stejného jména: karta nevznikne, model dostane kandidáty a s person_id ji založí správnému', function () {
    novakova($this->scene);
    $second = novakova($this->scene, '+420602555666');

    $model = draftCall($this->scene);

    expect(draftCards($this->scene))->toBe([])
        ->and(draftResult($model))->toContain($second['person'])->toContain(DraftCustomerMessageTool::AFTER_CANDIDATES);

    draftCall($this->scene, ['name' => 'Nováková', 'person_id' => $second['person'], 'text' => DRAFT_TEXT]);

    expect(draftCards($this->scene))->toHaveCount(1)
        ->and(draftCards($this->scene)[0]['subject_id'])->toBe($second['room']);
});

it('člověku, který nikdy nepsal, není kam napsat: karta nevznikne, ať po schválení nepřijde „nešlo to“', function () {
    People::create($this->scene->company, 'Jana Nováková', '+420777555444');

    $model = draftCall($this->scene);

    expect(draftResult($model))->toBe(DraftCustomerMessageTool::UNREACHABLE)
        ->and(draftCards($this->scene))->toBe([]);
});

it('prázdné znění kartu nezaloží', function () {
    novakova($this->scene);

    $model = draftCall($this->scene, ['name' => 'Nováková', 'text' => "  \n "]);

    expect(draftResult($model))->toBe(DraftCustomerMessageTool::NO_TEXT)
        ->and(draftCards($this->scene))->toBe([]);
});

it('věta karty je v rodě persony a člověka bez tvarů jména Bára neskloňuje', function () {
    app()->instance(AssistantPersonas::class, new class implements AssistantPersonas
    {
        public function of(string $companyId): AssistantPersona
        {
            return new AssistantPersona('Karel', AssistantGender::Male, TradesmanAddress::Informal);
        }
    });
    novakova($this->scene);

    draftCall($this->scene);

    expect(json_decode(draftCards($this->scene)[0]['payload'], true)['text'])->toBe('Komu: Jana Nováková. Napsal bych takhle. Můžu to poslat?');
});

it('když po schválení není kam psát, jeho zpráva Báře to řekne lidsky a nic neodejde', function () {
    $target = novakova($this->scene);
    draftCall($this->scene);
    $card = (string) draftCards($this->scene)[0]['id'];
    DB::connection(Connections::OWNER)->table('room_messages')->where('room_id', $target['room'])->delete();

    Proposals::answer($this->scene->company, $this->scene->workerId, $card, ['decision' => 'approve']);
    draftDrain();

    expect(Proposals::load($this->scene->company, $card)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(draftOutbound($this->scene))->toBe([])
        ->and(array_last(TradesmanTurns::entries($this->scene)))->toEqual(['text_user', ['text' => 'Schváleno, ale nešlo to: Zákazníkovi není kam napsat, žádná jeho zpráva tu není.']]);
    Queue::assertPushed(RunAssistantTurn::class, fn (RunAssistantTurn $job) => $job->subjectType === 'conversation');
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
