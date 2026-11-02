<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Internal\ModelCallNotRecorded;
use App\Domain\Ai\Message;
use App\Domain\Ai\Model;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolResult;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Tests\Support\CistaDatabaze;
use Tests\Support\Firmy;

/*
 * Port modelu, jak ho volá tah parťáka: za firmu ve scope, bez transakce. Záznam volání
 * se commituje vlastním spojením, proto Integration.
 */

uses(CistaDatabaze::class);

beforeEach(function () {
    $this->firma = Firmy::vytvor('Hájek podlahy');
});

function prompt(string $text = 'Kolik stojí výměna baterie?', array $tools = []): Prompt
{
    return new Prompt(system: 'Jsi parťák řemeslníka.', messages: [Message::user($text)], purpose: 'test', tools: $tools);
}

function handOverTool(): Tool
{
    return new Tool('preda_remeslnikovi', 'Předá dotaz řemeslníkovi.', [
        'type' => 'object',
        'properties' => ['shrnuti' => ['type' => 'string']],
        'required' => ['shrnuti'],
    ]);
}

it('vrací připravenou odpověď, streamuje ji a nevolá síť', function () {
    FakeModel::swap([Reply::withText('Dobrý den, jsem AI asistentka.')]);
    $chunks = [];

    $reply = zavolejModelZa($this->firma, prompt(), function (string $chunk) use (&$chunks) {
        $chunks[] = $chunk;
    });

    expect($reply->text())->toBe('Dobrý den, jsem AI asistentka.')
        ->and($reply->stopReason)->toBe(StopReason::EndTurn)
        ->and(count($chunks))->toBeGreaterThan(1)
        ->and(implode('', $chunks))->toBe('Dobrý den, jsem AI asistentka.');

    Http::assertNothingSent();
});

it('vrací volání nástrojů volajícímu a ten pošle výsledek zpátky', function () {
    $fake = FakeModel::swap([
        Reply::withToolCall('preda_remeslnikovi', ['shrnuti' => 'Výměna baterie'], text: 'Předám to panu Hájkovi.', id: 'toolu_1'),
        function (Prompt $prompt): Reply {
            $result = $prompt->messages[2]->content[0];

            return Reply::withText($result instanceof ToolResult && $result->content === 'předáno' ? 'Hotovo, ozve se vám.' : 'Něco se pokazilo.');
        },
    ]);
    $first = prompt(tools: [handOverTool()]);

    $reply = zavolejModelZa($this->firma, $first);

    expect($reply->stopReason)->toBe(StopReason::ToolUse)
        ->and($reply->toolCalls())->toHaveCount(1)
        ->and($reply->toolCalls()[0]->name)->toBe('preda_remeslnikovi')
        ->and($reply->toolCalls()[0]->input)->toBe(['shrnuti' => 'Výměna baterie']);

    $second = new Prompt(
        system: $first->system,
        messages: [...$first->messages, Message::assistant($reply), Message::toolResults(new ToolResult('toolu_1', 'předáno'))],
        purpose: 'test',
        tools: $first->tools,
    );

    expect(zavolejModelZa($this->firma, $second)->text())->toBe('Hotovo, ozve se vám.')
        ->and($fake->prompts())->toHaveCount(2)
        ->and($fake->remaining())->toBe(0);
});

it('chybu, která není selháním modelu, zaznamená jako selhání a vyhodí beze změny', function () {
    FakeModel::swap([fn () => throw new TypeError('chyba v kódu')]);

    expect(fn () => zavolejModelZa($this->firma, prompt()))->toThrow(TypeError::class, 'chyba v kódu')
        ->and(fn () => zavolejModelZa($this->firma, prompt()))->toThrow(LogicException::class, 'nemá připravenou')
        ->and(DB::connection(Connections::RETENTION)->table('model_calls')->orderBy('id')->pluck('error')->all())
        ->toBe(['chyba v kódu', 'FakeModel nemá připravenou další odpověď (volání č. 2).']);
});

it('výjimku z $onText zaznamená jako přerušení volajícím', function () {
    FakeModel::swap([Reply::withText('Dobrý den, jsem AI.')]);

    expect(fn () => zavolejModelZa($this->firma, prompt(), fn () => throw new RuntimeException('klient zavřel spojení')))
        ->toThrow(RuntimeException::class, 'klient zavřel spojení')
        ->and(DB::connection(Connections::RETENTION)->table('model_calls')->sole(['status', 'error']))
        ->toEqual((object) ['status' => 'failed', 'error' => 'Odpověď přerušil volající.']);
});

it('když se záznam nepovede uložit, odpověď se vrátí a obsah promptu neuteče do hlášení', function () {
    Exceptions::fake();
    FakeModel::swap([Reply::withText('Dobrý den.')]);
    $tajne = 'Volám z +420 603 118 427, Na Ořechovce 14';

    $reply = zavolejModelZa($this->firma, new Prompt(
        system: 'Jsi parťák.',
        messages: [Message::user($tajne)],
        purpose: str_repeat('příliš dlouhý účel ', 10),
    ));

    expect($reply->text())->toBe('Dobrý den.');
    Exceptions::assertReported(function (ModelCallNotRecorded $e) {
        return ! str_contains($e->getMessage(), '603 118 427')
            && ! str_contains($e->getMessage(), 'Ořechovce')
            && $e->getPrevious() === null;
    });
});

it('výjimku z $onText volajícího pošle dál beze změny, ne jako selhání modelu', function () {
    FakeModel::swap([Reply::withText('Dobrý den, jsem AI.')]);
    $prerusil = new RuntimeException('klient zavřel spojení');

    expect(fn () => zavolejModelZa($this->firma, prompt(), fn () => throw $prerusil))
        ->toThrow(fn (RuntimeException $e) => expect($e)->toBe($prerusil));
});

it('volání bez firmy odmítne ještě před modelem a řekne proč; bez firmy smí jen eval', function () {
    $fake = FakeModel::swap([Reply::withText('Dobrý den.')]);

    expect(fn () => app(Model::class)->reply(prompt()))
        ->toThrow(LogicException::class, 'CompanyContext::scope()')
        ->and($fake->prompts())->toBe([]);
});
