<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Message;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolResult;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Company\Company;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Assistant\Turns;
use Tests\Support\CistaDatabaze;
use Tests\Support\Firmy;
use Tests\Support\Rooms;

/*
 * `ask_tradesman(question, options)` (#345, návrh §2.3): z volání v tahu vznikne otázka větou
 * parťáka k subjektu tahu. Subjekt dává tah, ne argument modelu; neplatný vstup se nepoloží.
 */

uses(CistaDatabaze::class);

beforeEach(fn () => Turns::registerTestModules());

/**
 * Otázky větou parťáka (ne předání) s odkazy na tah a volání.
 *
 * @return list<array{payload: array<string, mixed>, subject: string, turn_id: string|null, tool_call_id: string|null, agent_version: string|null}>
 */
function askedQuestions(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'question')->orderBy('created_at')->get()
        ->map(fn (object $p) => ['payload' => json_decode($p->payload, true), 'subject' => "{$p->subject_type}:{$p->subject_id}", 'turn_id' => $p->turn_id, 'tool_call_id' => $p->tool_call_id, 'agent_version' => $p->agent_version])
        ->filter(fn (array $row) => $row['payload']['kind'] === 'text')
        ->values()->all());
}

/** Tah zákazníka z SMS, ve kterém model zavolá `ask_tradesman` se vstupem `$input`. */
function askTurn(Company $company, array $input): array
{
    $room = (string) Rooms::sms($company, '+420777123456', 'Můžete ve čtvrtek?')->roomId;
    $model = FakeModel::swap([Reply::withToolCall(AskTradesmanTool::NAME, $input, id: 'call_ask'), Reply::withText('Zeptám se řemeslníka a ozvu se.')]);
    Turns::run($company, $room);

    return [$room, $model];
}

it('otázka z tahu zákazníka čeká na řemeslníka s možnostmi, tahem, voláním a verzí agenta', function () {
    $a = Firmy::vytvor('Hájek instalatérství');

    [$room, $model] = askTurn($a, ['question' => 'Můžu zákazníkovi nabídnout čtvrtek odpoledne?', 'options' => ['Ano', 'Ne, až pátek']]);
    $turn = Turns::all($a)[0];

    expect(askedQuestions($a))->toBe([[
        'payload' => ['kind' => 'text', 'text' => 'Můžu zákazníkovi nabídnout čtvrtek odpoledne?', 'options' => ['Ano', 'Ne, až pátek']],
        'subject' => RoomSubject::NAME.":{$room}",
        'turn_id' => $turn->id,
        'tool_call_id' => 'call_ask',
        'agent_version' => $turn->agent_version,
    ]])
        ->and($model->prompts()[1]->messages[2])->toEqual(Message::toolResults(new ToolResult('call_ask', AskTradesmanTool::ASKED)))
        ->and(Turns::steps($a))->toContain('gate_decision:execute');
});

it('otázka bez možností i s prázdným seznamem možností je otázka bez možností', function (array $input) {
    $a = Firmy::vytvor('Hájek instalatérství');

    askTurn($a, $input);

    expect(array_column(askedQuestions($a), 'payload'))->toBe([['kind' => 'text', 'text' => 'Kdy máte volno?']]);
})->with([
    'bez možností' => [['question' => 'Kdy máte volno?']],
    'prázdné možnosti' => [['question' => 'Kdy máte volno?', 'options' => []]],
]);

it('subjekt otázky dává tah, ne argument modelu', function () {
    $a = Firmy::vytvor('Hájek instalatérství');
    $other = (string) Rooms::sms($a, '+420777999888', 'Jiný zákazník.')->roomId;

    [$room] = askTurn($a, ['question' => 'Kdy máte volno?', 'room_id' => $other, 'subject_id' => $other]);

    expect(array_column(askedQuestions($a), 'subject'))->toBe([RoomSubject::NAME.":{$room}"]);
});

it('otázka bez textu otázky se nepoloží a model dostane chybu vstupu', function () {
    $a = Firmy::vytvor('Hájek instalatérství');

    [, $model] = askTurn($a, ['options' => ['Ano', 'Ne']]);

    expect(askedQuestions($a))->toBe([])
        ->and($model->prompts()[1]->messages[2]->content[0]->isError)->toBeTrue();
});

it('otázka, kterou návrh odmítne, se nepoloží a model dostane důvod', function () {
    $a = Firmy::vytvor('Hájek instalatérství');

    [, $model] = askTurn($a, ['question' => 'Kdy?', 'options' => ['Ano', 'Ano']]);

    expect(askedQuestions($a))->toBe([])
        ->and(json_encode($model->prompts()[1]->messages[2], JSON_UNESCAPED_UNICODE))->toContain('Otázku nešlo položit: Pole options se opakuje.');
});
