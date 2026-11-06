<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Tools\DaySchedule\DayScheduleTool;
use App\Domain\PriceList\PriceListItem;
use App\Domain\PriceList\PriceListItemState;
use App\Domain\Users\AccessTokens;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Users\SignIns;

uses(CleanDatabase::class);

it('založí místní ukázku jednou a na dotaz přes API vrátí blok s dnešním termínem', function () {
    $this->travelTo('2026-11-09 08:15:00');
    $phone = SignIns::freshPhone();
    $token = SignIns::newUser($this, $phone);
    $user = app(AccessTokens::class)->userId($token);
    $company = $this->withToken($token)->getJson('/api/me')->assertOk()->json('companies.0.id');
    $counts = fn () => CompanyContext::run($company, fn () => [
        'people' => DB::table('persons')->count(),
        'jobs' => DB::table('jobs')->count(),
        'appointments' => DB::table('appointments')->count(),
        'prices' => PriceListItem::query()->where('state', PriceListItemState::Confirmed)->count(),
        'invocations' => DB::table('action_invocations')->count(),
        'events' => DB::table('domain_events')->count(),
    ]);
    $before = $counts();

    $this->artisan('demo:seed', ['--phone' => $phone])->expectsOutput('demo:seed je dostupné jen v APP_ENV=local.')->assertFailed();
    expect($counts())->toBe($before);

    $env = app()->environment();
    app()->instance('env', 'local');
    try {
        $this->artisan('demo:seed', ['--phone' => $phone])->assertSuccessful();
        $after = $counts();
        expect($after)->toMatchArray([
            'people' => $before['people'] + 2,
            'jobs' => $before['jobs'] + 2,
            'appointments' => $before['appointments'] + 3,
            'prices' => $before['prices'] + 3,
        ]);
        $this->artisan('demo:seed', ['--phone' => $phone])->assertSuccessful();
        expect($counts())->toBe($after);
    } finally {
        app()->instance('env', $env);
    }

    FakeModel::swap([
        Reply::withToolCall(DayScheduleTool::NAME, ['date' => '2026-11-09']),
        Reply::withText('Dnes máš zaměření u Novákové.'),
    ]);
    $conversation = "/api/companies/{$company}/conversation";
    $this->withToken($token)->putJson($conversation.'/messages/'.Str::uuid7(), ['text' => 'Co mám dnes?'])->assertOk();
    expect(app(AssistantTurns::class)->run($company, ConversationTurnSubject::NAME, $user, AssistantMode::Tradesman))->toBeFalse();

    $day = $this->withToken($token)->getJson($conversation.'/day')->assertOk();
    $block = collect($day->json('entries'))->firstWhere('kind', 'block')['block'];
    expect($block)->toMatchArray(['type' => 'schedule_day'])
        ->and($block['slots']['date'])->toBe('2026-11-09')
        ->and($block['slots']['appointments'])->toHaveCount(1)
        ->and($block['slots']['appointments'][0])->toMatchArray([
            'start' => '2026-11-09T10:00:00+01:00',
            'state' => 'agreed',
            'customer' => 'Jana Nováková',
            'customer_short' => 'Nováková',
            'job' => 'Pokládka vinylu',
        ]);
});
