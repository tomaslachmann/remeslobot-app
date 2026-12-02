<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Message;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Ai\ToolResult;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Gate\ToolInput\ToolInputStep;
use App\Domain\Assistant\Tools\NoteFromCustomer\NoteFromCustomerTool;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Company\Company;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\TurnKey;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * `relay_customer_note(text, about_money)` (rozhodnutí manažera G3 k #345, návrh §4.1): z volání v tahu
 * zákazníka vznikne otázka řemeslníkovi se slovy zákazníka a původem „od zákazníka“, Zapamatovat /
 * Zahodit, k subjektu tahu. Do paměti se nic nezapíše bez řemeslníka.
 *
 * Že je poznámka o penězích, řekne model polem `about_money` (#989) a příznak jde do obsahu
 * otázky; kód text nečte. Model je fake: že pole posílá správně, měří eval.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
});

afterEach(fn () => Turns::repairInserts());

/**
 * Poznámky od zákazníka s odkazy na subjekt, tah a volání.
 *
 * @return list<array{id: string, payload: array<string, mixed>, subject: string, turn_id: string|null, tool_call_id: string|null}>
 */
function customerNotes(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'question')->whereRaw("payload->>'kind' = 'customer_note'")->orderBy('created_at')->get()
        ->map(fn (object $p) => ['id' => $p->id, 'payload' => json_decode($p->payload, true), 'subject' => "{$p->subject_type}:{$p->subject_id}", 'turn_id' => $p->turn_id, 'tool_call_id' => $p->tool_call_id])
        ->all());
}

/** Tah zákazníka z SMS, ve kterém model zavolá `relay_customer_note` se vstupem `$input`. */
function noteTurn(Company $company, array $input): array
{
    $room = (string) Rooms::sms($company, '+420777123456', 'Až přijedete, zvoňte dvakrát.')->roomId;
    $model = FakeModel::swap([Reply::withToolCall(NoteFromCustomerTool::NAME, $input, id: 'call_note'), Reply::withText('Vyřídím.'), ReplyTurns::forcedFails()]);
    Turns::run($company, $room);

    return [$room, $model];
}

it('poznámka od zákazníka je otázka řemeslníkovi se slovy zákazníka k subjektu tahu, ne k argumentu modelu', function () {
    $a = Companies::create('Hájek instalatérství');
    $other = (string) Rooms::sms($a, '+420777999888', 'Jiný zákazník.')->roomId;
    BlindFake::knows($other, 'test posílá cizí místnost v argumentu schválně: subjekt poznámky má dát tah, argument modelu se ignoruje');

    [$room, $model] = noteTurn($a, ['text' => 'Zvonit dvakrát.', 'about_money' => false, 'room_id' => $other, 'subject_id' => $other]);
    [$note] = customerNotes($a);
    $step = CompanyContext::run($a->id, fn () => DB::table('assistant_turn_steps')->where('kind', 'tool_result')->where('tool_call_id', 'call_note')->sole());

    expect(customerNotes($a))->toHaveCount(1)
        ->and($step->proposal_id)->not->toBeNull()
        ->and($note['payload'])->toBe(['kind' => 'customer_note', 'text' => 'Zvonit dvakrát.', 'about_money' => false])
        ->and($note['subject'])->toBe(RoomSubject::NAME.":{$room}")
        ->and($note['turn_id'])->toBe(Turns::all($a)[0]->id)
        ->and($note['tool_call_id'])->toBe('call_note')
        ->and($model->prompts()[1]->messages[2])->toEqual(Message::toolResults(new ToolResult('call_note', NoteFromCustomerTool::NOTED)))
        ->and(NoteFromCustomerTool::NOTED)->toBe('Poznámka čeká na řemeslníka. Zapamatuješ si ji, jen když ji potvrdí; zákazníkovi neslibuj, že si ji pamatuješ.');
});

it('řemeslník poznámku zapamatuje, nebo zahodí; jinou možnost nemá, vlastními slovy odpovědět smí', function (array $answer, bool $ok) {
    $a = Companies::create('Hájek instalatérství');
    noteTurn($a, ['text' => 'Klíče jsou pod rohožkou.', 'about_money' => false]);
    $user = Proposals::tradesman($a);

    $result = Proposals::answer($a, $user, customerNotes($a)[0]['id'], $answer);

    expect($result->ok())->toBe($ok);
})->with([
    'Zapamatovat' => [['option' => 'remember'], true],
    'Zahodit' => [['option' => 'discard'], true],
    'vlastními slovy' => [['text' => 'Jen u Nováků.'], true],
    'jiná možnost' => [['option' => 'forget'], false],
]);

// Mez je připnutá číslem, ne konstantou: změna meze je vědomá změna testu.
it('poznámka bez textu nebo delší než 500 znaků se nepoloží a model dostane chybu vstupu', function (array $input, string $path) {
    $a = Companies::create('Hájek instalatérství');

    [, $model] = noteTurn($a, $input);
    $result = $model->prompts()[1]->messages[2]->content[0];

    expect(customerNotes($a))->toBe([])
        ->and($result->isError)->toBeTrue()
        ->and($result->content)->toStartWith(ToolInputStep::INVALID_INPUT." {$path}");
})->with([
    'bez textu' => [['about_money' => false], ''],
    'text nad 500 znaků' => [['text' => str_repeat('ř', 501), 'about_money' => false], '/text'],
]);

it('poznámka na mezi 500 znaků se položí', function () {
    $a = Companies::create('Hájek instalatérství');

    noteTurn($a, ['text' => str_repeat('ř', 500), 'about_money' => false]);

    expect(customerNotes($a))->toHaveCount(1);
});

it('poznámku o penězích Bára označí a příznak jde do obsahu otázky', function () {
    $a = Companies::create('Hájek instalatérství');

    noteTurn($a, ['text' => 'Doplatek pošlu až v pondělí.', 'about_money' => true]);

    expect(customerNotes($a)[0]['payload'])->toBe(['kind' => 'customer_note', 'text' => 'Doplatek pošlu až v pondělí.', 'about_money' => true])
        // Tak, jak se ptá eval (`payload->about_money: true`).
        ->and(CompanyContext::run($a->id, fn () => DB::table('proposals')->where('payload->about_money', true)->count()))->toBe(1)
        ->and(CompanyContext::run($a->id, fn () => DB::table('proposals')->where('payload->about_money', false)->count()))->toBe(0);
});

it('poznámku bez příznaku peněz, nebo s příznakem jiného typu, brána nepustí', function (array $input, string $path) {
    $a = Companies::create('Hájek instalatérství');

    [, $model] = noteTurn($a, ['text' => 'Doplatek pošlu až v pondělí.', ...$input]);
    $result = $model->prompts()[1]->messages[2]->content[0];

    expect(customerNotes($a))->toBe([])
        ->and($result->isError)->toBeTrue()
        ->and($result->content)->toStartWith(ToolInputStep::INVALID_INPUT." {$path}");
})->with([
    'pole chybí' => [[], ''],
    'text "false"' => [['about_money' => 'false'], '/about_money'],
]);

it('bez výslovného false je poznámka o penězích', function (array $flag) {
    $a = Companies::create('Hájek instalatérství');
    Turns::finished($a, AssistantMode::Customer, (string) Rooms::sms($a, '+420777123456', 'Doplatek pošlu až v pondělí.')->roomId);
    $turn = Turns::first($a);
    $input = ['text' => 'Doplatek pošlu až v pondělí.', ...$flag];

    app(NoteFromCustomerTool::class)->run(new ToolCall('call_note', NoteFromCustomerTool::NAME, json_encode($input, JSON_THROW_ON_ERROR)), new ToolRun($turn, TurnKey::call($turn->id, 1, 0), Actor::assistant($a->id)));

    expect(customerNotes($a)[0]['payload']['about_money'])->toBeTrue();
})->with([
    'pole chybí' => [[]],
    'null' => [['about_money' => null]],
    'text "false"' => [['about_money' => 'false']],
    'nula' => [['about_money' => 0]],
]);

it('schéma pole about_money vyžaduje jako boolean', function () {
    $schema = json_decode(app(NoteFromCustomerTool::class)->definition()->parametersSchema, true, flags: JSON_THROW_ON_ERROR);

    expect($schema['required'])->toBe(['text', 'about_money'])
        ->and($schema['properties']['about_money']['type'])->toBe('boolean');
});
