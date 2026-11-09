<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolResult;
use App\Domain\Assistant\Gate\ToolInput\ToolInputStep;
use App\Domain\Assistant\Tools\NoteFromCustomer\NoteFromCustomerTool;
use App\Domain\Company\Company;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * `relay_customer_note(text)` (rozhodnutí manažera G3 k #345, návrh §4.1): z volání v tahu
 * zákazníka vznikne otázka řemeslníkovi se slovy zákazníka a původem „od zákazníka“, Zapamatovat /
 * Zahodit, k subjektu tahu. Do paměti se nic nezapíše bez řemeslníka (TODO(#284)).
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
    $model = FakeModel::swap([Reply::withToolCall(NoteFromCustomerTool::NAME, $input, id: 'call_note'), Reply::withText('Vyřídím.')]);
    Turns::run($company, $room);

    return [$room, $model];
}

it('poznámka od zákazníka je otázka řemeslníkovi se slovy zákazníka k subjektu tahu, ne k argumentu modelu', function () {
    $a = Companies::create('Hájek instalatérství');
    $other = (string) Rooms::sms($a, '+420777999888', 'Jiný zákazník.')->roomId;

    [$room, $model] = noteTurn($a, ['text' => 'Zvonit dvakrát.', 'room_id' => $other, 'subject_id' => $other]);
    [$note] = customerNotes($a);
    $step = CompanyContext::run($a->id, fn () => DB::table('assistant_turn_steps')->where('kind', 'tool_result')->where('tool_call_id', 'call_note')->sole());

    expect(customerNotes($a))->toHaveCount(1)
        ->and($step->proposal_id)->not->toBeNull()
        ->and($note['payload'])->toBe(['kind' => 'customer_note', 'text' => 'Zvonit dvakrát.'])
        ->and($note['subject'])->toBe(RoomSubject::NAME.":{$room}")
        ->and($note['turn_id'])->toBe(Turns::all($a)[0]->id)
        ->and($note['tool_call_id'])->toBe('call_note')
        ->and($model->prompts()[1]->messages[2])->toEqual(Turns::toolResults(4, new ToolResult('call_note', NoteFromCustomerTool::NOTED)))
        ->and(NoteFromCustomerTool::NOTED)->toBe('Poznámka čeká na řemeslníka. Zapamatuješ si ji, jen když ji potvrdí; zákazníkovi neslibuj, že si ji pamatuješ.');
});

it('řemeslník poznámku zapamatuje, nebo zahodí; jinou možnost nemá, vlastními slovy odpovědět smí', function (array $answer, bool $ok) {
    $a = Companies::create('Hájek instalatérství');
    noteTurn($a, ['text' => 'Klíče jsou pod rohožkou.']);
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
    'bez textu' => [[], ''],
    'text nad 500 znaků' => [['text' => str_repeat('ř', 501)], '/text'],
]);

it('poznámka na mezi 500 znaků se položí', function () {
    $a = Companies::create('Hájek instalatérství');

    noteTurn($a, ['text' => str_repeat('ř', 500)]);

    expect(customerNotes($a))->toHaveCount(1);
});
