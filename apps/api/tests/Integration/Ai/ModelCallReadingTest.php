<?php

use App\Domain\Ai\Calls\ModelCalls;
use App\Domain\Ai\Canonical\Codec;
use App\Domain\Ai\Canonical\UnsupportedFormatVersion;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Image;
use App\Domain\Ai\Message;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Role;
use App\Domain\Ai\Text;
use App\Domain\Ai\Usage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;

/*
 * Záznam volání v kanonickém formátu a jeho čtení kodekem: obnova tahu, admin pohled a export
 * do eval sady. Záznam se commituje vlastním spojením, proto Integration.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->company = Companies::create('Hájek podlahy');
});

function turnPrompt(string $text = 'Kape mi baterie.'): Prompt
{
    return new Prompt(system: 'Jsi parťák.', messages: [Message::user($text)], purpose: Prompt::PURPOSE_TURN);
}

/**
 * Přepíše hodnotu v uloženém záznamu (jako záznam ze starší verze aplikace).
 *
 * @param  'request'|'response'  $column
 * @param  string  $path  cesta v JSON (`{format_version}`)
 * @param  string  $json  nová hodnota jako JSON
 */
function rewriteRecord(string $callId, string $column, string $path, string $json): void
{
    DB::connection(Connections::OWNER)->update(
        "update model_calls set {$column} = jsonb_set({$column}, ?::text[], ?::jsonb) where id = ?",
        [$path, $json, $callId],
    );
}

function downgradeFormat(string $callId): void
{
    rewriteRecord($callId, 'request', '{format_version}', '0');
}

it('zapíše request i response v kanonickém formátu s verzí', function () {
    FakeModel::swap([Reply::withToolCall('preda_remeslnikovi', [], text: 'Předám to.', id: 'call_1', usage: new Usage(10, 5))]);

    $reply = callModelFor($this->company, turnPrompt());
    $row = DB::connection(Connections::RETENTION)->table('model_calls')->sole();

    // jsonb mění pořadí klíčů, proto toEqual.
    expect(json_decode($row->request, true)['format_version'])->toBe(Codec::FORMAT_VERSION)
        ->and(json_decode($row->response, true))->toMatchArray(['format_version' => Codec::FORMAT_VERSION, 'stop_reason' => 'tool_call'])
        ->and(json_decode($row->response, true)['content'][1])->toEqual(['kind' => 'tool_call', 'id' => 'call_1', 'name' => 'preda_remeslnikovi', 'input' => []])
        ->and($row->stop_reason)->toBe('tool_call')
        ->and($row->id)->toBe($reply->callId);
});

it('obrázek uloží jen jako odkaz a otisk', function () {
    FakeModel::swap([Reply::withText('Vidím baterii.')]);
    $sha = hash('sha256', 'JPEGDATA');

    callModelFor($this->company, new Prompt('', [new Message(Role::User, [new Text('Co to je?'), new Image('image/jpeg', 'zakazky/foto.jpg', $sha)])], 'test'));
    $request = DB::connection(Connections::RETENTION)->table('model_calls')->sole()->request;

    expect(json_decode($request, true)['messages'][0]['content'][1])->toEqual(['kind' => 'image', 'media_type' => 'image/jpeg', 'ref' => 'zakazky/foto.jpg', 'sha256' => $sha])
        ->and($request)->not->toContain(base64_encode('JPEGDATA'));
});

it('obnova tahu přečte záznam kodekem: tentýž prompt a odpověď s id záznamu', function () {
    FakeModel::swap([Reply::withToolCall('preda_remeslnikovi', ['shrnuti' => 'Baterie'], id: 'call_1')]);
    $prompt = turnPrompt();
    $reply = callModelFor($this->company, $prompt);

    $restored = CompanyContext::run($this->company->id, fn () => ModelCalls::restore($reply->callId));

    expect($restored->prompt)->toEqual($prompt)
        ->and($restored->reply)->toEqual($reply)
        ->and($restored->id)->toBe($reply->callId);
});

it('obnova tahu záznam jiné verze formátu nepřeskočí: selže', function () {
    FakeModel::swap([Reply::withText('Dobrý den.')]);
    $callId = callModelFor($this->company, turnPrompt())->callId;
    downgradeFormat($callId);

    expect(fn () => CompanyContext::run($this->company->id, fn () => ModelCalls::restore($callId)))
        ->toThrow(UnsupportedFormatVersion::class);
});

it('admin pohled a eval export záznam jiné verze formátu přeskočí s varováním', function () {
    Log::spy();
    FakeModel::swap([Reply::withText('Starý.'), Reply::withText('Nový.')]);
    $old = callModelFor($this->company, turnPrompt('starý'))->callId;
    $new = callModelFor($this->company, turnPrompt('nový'))->callId;
    downgradeFormat($old);

    $readable = CompanyContext::run($this->company->id, fn () => ModelCalls::readable($old, $new));

    expect(array_map(fn ($call) => $call->id, $readable))->toBe([$new])
        ->and($readable[0]->reply?->text())->toBe('Nový.');
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context) => $context['model_call_id'] === $old)->once();
});

it('admin pohled a eval export záznam, který kodek nepřečte kvůli tvaru, přeskočí s varováním', function () {
    Log::spy();
    FakeModel::swap([Reply::withText('Starý.'), Reply::withText('Nový.')]);
    $old = callModelFor($this->company, turnPrompt('starý'))->callId;
    $new = callModelFor($this->company, turnPrompt('nový'))->callId;
    // Stejná verze, ale hodnota, kterou dnešní doména nezná (změna invariantu bez nové verze).
    rewriteRecord($old, 'response', '{stop_reason}', '"pause_turn"');

    $readable = CompanyContext::run($this->company->id, fn () => ModelCalls::readable($old, $new));

    expect(array_map(fn ($call) => $call->id, $readable))->toBe([$new])
        ->and(fn () => CompanyContext::run($this->company->id, fn () => ModelCalls::restore($old)))->toThrow(InvalidArgumentException::class);
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context) => $context['model_call_id'] === $old && str_contains($message, 'kanonický tvar'))->once();
});

it('firma čte jen své záznamy', function () {
    [, $other] = Companies::two();
    FakeModel::swap([Reply::withText('Dobrý den.')]);
    $callId = callModelFor($this->company, turnPrompt())->callId;

    expect(CompanyContext::run($other->id, fn () => ModelCalls::readable($callId)))->toBe([]);
});
