<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Message;
use App\Domain\Ai\Model;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;

// Záznam volání je modulu vnitřní; test ho maže stejným příkazem jako plánovač.
const MODEL_CALL_CLASS = 'App\Domain\Ai\Internal\ModelCall';

function callModel(string $text): void
{
    app(Model::class)->reply(new Prompt(system: '', messages: [Message::user($text)], purpose: 'test'));
}

it('maže záznamy volání po retenční lhůtě a mladší nechá', function () {
    config(['ai.calls.retention_days' => 30]);
    FakeModel::swap([Reply::withText('starý'), Reply::withText('nový')]);

    $this->travelTo(now()->subDays(31));
    callModel('starý dotaz');
    $this->travelBack();
    callModel('nový dotaz');

    expect(DB::connection('pgsql_log')->table('model_calls')->count())->toBe(2);

    $this->artisan('model:prune', ['--model' => [MODEL_CALL_CLASS]])->assertSuccessful();

    $left = DB::connection('pgsql_log')->table('model_calls')->pluck('request')->map(fn ($request) => json_decode($request, true)['messages'][0]['content'][0]['text']);
    expect($left->all())->toBe(['nový dotaz']);
});

it('nastaví retenci podle konfigurace', function () {
    config(['ai.calls.retention_days' => 7]);
    FakeModel::swap([Reply::withText('ok')]);
    $this->freezeTime();

    callModel('dotaz');

    expect(DB::connection('pgsql_log')->table('model_calls')->value('retain_until'))->toStartWith(now()->addDays(7)->format('Y-m-d H:i:s'));
});

it('maže záznamy každý den plánovačem', function () {
    $prune = collect(app(Schedule::class)->events())
        ->first(fn ($event) => str_contains((string) $event->command, 'model:prune') && str_contains((string) $event->command, 'ModelCall'));

    expect($prune)->not->toBeNull()
        ->and($prune->expression)->toBe('10 3 * * *');
});
