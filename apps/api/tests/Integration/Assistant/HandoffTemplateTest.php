<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Tools\TurnQuestion;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Company\Company;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Rooms;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * Samotné tvrzení `handoff` pošle šablonu předání samo (#1069), přes šev tahu s fake modelem: šablonu
 * z registru šablon pošle režim pod klíčem volání a tah je vyřízený bez zálohy `no_customer_reply`
 * (ta by šablonu poslala pod klíčem zálohy `turn:{id}:final`). Navenek beze změny: zákazník jednu
 * šablonu předání, řemeslník jednu otázku (ADR 0041, #629).
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    PriceList::acceptSignatures();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
});

afterEach(fn () => Turns::repairInserts());

function templateHandoff(): array
{
    return ['kind' => 'handoff', 'topic_kind' => 'discount', 'requested_discount_bp' => 2000];
}

/** @return list<array{template: string|null, key: string}> odchozí zprávy firmy: šablona a klíč */
function templateSent(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('room_messages')->where('direction', MessageDirection::Outbound->value)->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (object $message) => ['template' => $message->template, 'key' => $message->idempotency_key])->all());
}

/** @return list<array{template: string|null, key: string}> co dostaly odchozí zprávy v testu, i odmítnuté */
function templateAttempts(): array
{
    return array_map(fn (array $sent) => ['template' => RecordingOutbound::template($sent['message']), 'key' => $sent['key']], RecordingOutbound::$sent);
}

/** Klíč šablony z prvního volání nástroje v tahu. */
function templateKey(object $turn): string
{
    return TurnKey::template(TurnKey::call($turn->id, 1, 0));
}

it('samotné předání: šablonu pošle režim pod klíčem volání, záloha nevznikne a řemeslník má jednu otázku', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    $model = FakeModel::swap([ReplyTurns::call('Slevu vám dá.', [templateHandoff()]), Reply::withText('Tohle se už nezavolá.')]);

    Turns::run($company, $room);
    $turn = Turns::all($company)[0];

    expect(templateSent($company))->toBe([['template' => HandoffTemplate::NAME, 'key' => templateKey($turn)]])
        ->and(array_column(Turns::outbound($company, $room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::handoffs($company))->toHaveCount(1)
        ->and(Turns::handoffs($company)[0]['payload'])->toMatchArray(['customer_notified' => true, 'topic_kind' => 'discount', 'requested_discount_bp' => 2000])
        ->and($model->remaining())->toBe(1)
        ->and($turn->state)->toBe('done');
});

it('v režimu „mluvím jen já“ šablonu předání pošle režim taky, jen jednu', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    Outbound::silent($company, CompanyContext::run($company->id, fn () => RoomCustomer::of($room)));
    FakeModel::swap([ReplyTurns::call('Slevu vám dá.', [templateHandoff()])]);

    Turns::run($company, $room);

    expect(templateSent($company))->toBe([['template' => HandoffTemplate::NAME, 'key' => templateKey(Turns::all($company)[0])]])
        ->and(Turns::handoffs($company))->toHaveCount(1);
});

it('zákazník se ptá znovu na totéž: řemeslník zprávu, zákazník šablonu pod klíčem volání, bez zálohy', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    FakeModel::swap([ReplyTurns::call('Zeptám se.', [templateHandoff()])]);
    Turns::run($company, $room);
    Rooms::sms($company, '+420777123456', 'Tak jak to vypadá s tou slevou?');
    FakeModel::swap([ReplyTurns::call('Zeptám se.', [templateHandoff()])]);

    Turns::run($company, $room);
    [$first, $second] = Turns::all($company);

    expect(templateSent($company))->toBe([['template' => HandoffTemplate::NAME, 'key' => templateKey($first)], ['template' => HandoffTemplate::NAME, 'key' => templateKey($second)]])
        ->and(Turns::handoffs($company))->toHaveCount(1)
        ->and(CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'notice')->pluck('payload')
            ->map(fn (string $payload) => json_decode($payload, true)['text'] ?? null)->all()))->toBe([TurnQuestion::CUSTOMER_BACK])
        ->and($second->state)->toBe('done');
});

it('obnova tahu po odeslané šabloně: druhá šablona ani druhá otázka nevznikne, klíč je pořád klíč volání', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    FakeModel::swap([ReplyTurns::call('Zeptám se.', [templateHandoff()])]);
    Turns::breakInserts('assistant_turn_steps', 'tool_result');

    expect(fn () => Turns::run($company, $room))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    Turns::run($company, $room);
    $turn = Turns::all($company)[0];

    expect(templateSent($company))->toBe([['template' => HandoffTemplate::NAME, 'key' => templateKey($turn)]])
        ->and(Turns::handoffs($company))->toHaveCount(1)
        ->and($turn->state)->toBe('done');
});

it('šablonu z volání odchozí zprávy odmítnou: tah skončí zálohou předání jako dřív a otázka je jedna', function () {
    $company = Companies::create('Hájek podlahy');
    $room = ReplyTurns::room($company);
    RecordingOutbound::reset();
    RecordingOutbound::$rejectWith = 'limit';
    RecordingOutbound::$rejectOnly = HandoffTemplate::NAME;
    FakeModel::swap([ReplyTurns::call('Zeptám se.', [templateHandoff()])]);

    Turns::run($company, $room);
    $turn = Turns::all($company)[0];

    expect(templateAttempts())->toBe([
        ['template' => HandoffTemplate::NAME, 'key' => templateKey($turn)],
        ['template' => HandoffTemplate::NAME, 'key' => TurnKey::final($turn->id)],
    ])
        ->and(Turns::outbound($company, $room))->toBe([])
        ->and(Turns::handoffs($company))->toHaveCount(1)
        ->and(Turns::handoffs($company)[0]['payload'])->toMatchArray(['topic_kind' => 'discount', 'requested_discount_bp' => 2000])
        ->and($turn->state)->toBe('done');
});
