<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\Calendar\WorkerSchedule;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Tools\DaySchedule\DayScheduleTool;
use App\Domain\Calendar\Actions\SetCalendarSettings;
use App\Domain\Calendar\CalendarSettings;
use App\Domain\PriceList\PriceListItem;
use App\Domain\PriceList\PriceListItemState;
use App\Domain\Users\AccessTokens;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Users\SignIns;

uses(CleanDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-09 08:15', 'UTC'));
    $this->phone = SignIns::freshPhone();
    $this->token = SignIns::newUser($this, $this->phone);
    $this->user = app(AccessTokens::class)->userId($this->token);
    $this->company = $this->withToken($this->token)->getJson('/api/me')->assertOk()->json('companies.0.id');
});

function demoCounts(string $company): array
{
    return CompanyContext::run($company, fn () => [
        'people' => DB::table('persons')->count(),
        'jobs' => DB::table('jobs')->count(),
        'appointments' => DB::table('appointments')->count(),
        'prices' => PriceListItem::query()->where('state', PriceListItemState::Confirmed)->count(),
        'calendar' => CalendarSettings::query()->count(),
        'invocations' => DB::table('action_invocations')->count(),
        'events' => DB::table('domain_events')->count(),
    ]);
}

function demoSchedule(string $company, string $user, string $date): array
{
    $start = CarbonImmutable::parse($date, 'Europe/Prague');

    return CompanyContext::run($company, fn () => app(WorkerSchedule::class)->between(
        $user, new TimeRange($start, $start->addDays(8)), Timezone::fromName('Europe/Prague'),
    ));
}

it('na dotaz přes API vrátí blok s dnešním termínem ukázkové firmy', function () {
    app()->instance('env', 'local');
    $this->artisan('demo:seed', ['--phone' => $this->phone])->assertSuccessful();
    app()->instance('env', 'testing');

    FakeModel::swap([
        Reply::withToolCall(DayScheduleTool::NAME, ['date' => '2026-11-09']),
        Reply::withText('Dnes máš zaměření u Novákové.'),
    ]);
    $conversation = "/api/companies/{$this->company}/conversation";
    $this->withToken($this->token)->putJson($conversation.'/messages/'.Str::uuid7(), ['text' => 'Co mám dnes?'])->assertOk();
    expect(app(AssistantTurns::class)->run($this->company, ConversationTurnSubject::NAME, $this->user, AssistantMode::Tradesman))->toBeFalse();

    $day = $this->withToken($this->token)->getJson($conversation.'/day')->assertOk();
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

it('určí dnes, zítra a za sedm dní podle pásma firmy a doplní krátká jména', function (string $utc, string $date, string $tomorrow, string $nextWeek) {
    $this->travelTo(CarbonImmutable::parse($utc, 'UTC'));
    app()->instance('env', 'local');
    $this->artisan('demo:seed', ['--phone' => $this->phone])->assertSuccessful();

    $parts = demoSchedule($this->company, $this->user, $date);
    expect(array_column($parts, 'start'))->toBe([
        $date.'T10:00:00+01:00', $tomorrow.'T13:00:00+01:00', $nextWeek.'T09:00:00+01:00',
    ])->and(array_column($parts, 'customer_short'))->toBe(['Nováková', 'Dvořák', 'Nováková'])
        ->and(array_column($parts, 'state'))->toBe(['agreed', 'agreed', 'agreed']);
})->with([
    'ráno' => ['2026-11-09 05:00', '2026-11-09', '2026-11-10', '2026-11-16'],
    'večer' => ['2026-11-09 22:59:30', '2026-11-09', '2026-11-10', '2026-11-16'],
    'po půlnoci v Praze, před půlnocí v UTC' => ['2026-11-09 23:00:30', '2026-11-10', '2026-11-11', '2026-11-17'],
]);

it('přidá dávku termínů každý nový den i po týdnu bez překryvu a bez zdvojení stálých dat', function () {
    $before = demoCounts($this->company);
    app()->instance('env', 'local');
    $this->artisan('demo:seed', ['--phone' => $this->phone])->assertSuccessful();
    $first = demoCounts($this->company);
    expect($first)->toMatchArray([
        'people' => $before['people'] + 2, 'jobs' => $before['jobs'] + 2, 'prices' => $before['prices'] + 3,
        'calendar' => 1, 'appointments' => 3,
    ]);

    $this->artisan('demo:seed', ['--phone' => $this->phone])->expectsOutputToContain('už ukázkové termíny na dnešek má')->assertSuccessful();
    expect(demoCounts($this->company))->toBe($first);

    foreach (['2026-11-10' => 6, '2026-11-16' => 9] as $date => $total) {
        $this->travelTo(CarbonImmutable::parse($date.' 08:15', 'UTC'));
        $this->artisan('demo:seed', ['--phone' => $this->phone])->assertSuccessful();
        expect(demoCounts($this->company))->toMatchArray([
            'appointments' => $total, 'people' => $first['people'], 'jobs' => $first['jobs'],
            'prices' => $first['prices'], 'calendar' => $first['calendar'],
        ]);
    }

    foreach (['2026-11-10' => ['10:00', '13:00'], '2026-11-16' => ['09:00', '10:00']] as $date => $times) {
        $parts = array_values(array_filter(demoSchedule($this->company, $this->user, $date), fn (array $part) => str_starts_with($part['start'], $date)));
        expect(array_column($parts, 'start'))->toBe(array_map(fn (string $time) => "{$date}T{$time}:00+01:00", $times))
            ->and($parts[0]['end'] <= $parts[1]['start'])->toBeTrue();
    }
});

it('odmítne nepovolený seed bez zápisů', function (string $scenario, string $message) {
    $phone = $this->phone;
    if ($scenario !== 'environment') {
        app()->instance('env', 'local');
    }
    match ($scenario) {
        'sms' => Config::set('sms.driver', 'real'),
        'unknown' => $phone = SignIns::freshPhone(),
        'no company' => DB::connection(Connections::OWNER)->table('memberships')->where('user_id', $this->user)->delete(),
        'not owner' => DB::connection(Connections::OWNER)->table('memberships')->where('user_id', $this->user)->update(['role' => 'member']),
        default => null,
    };
    $before = demoCounts($this->company);

    $this->artisan('demo:seed', ['--phone' => $phone])->expectsOutput($message)->assertFailed();
    expect(demoCounts($this->company))->toBe($before);
})->with([
    ['environment', 'demo:seed je dostupné jen v APP_ENV=local.'],
    ['sms', 'Pro ukázková data nastav SMS_DRIVER=fake.'],
    ['unknown', 'Tento telefon nemá ověřený účet. Nejdřív se přihlas v simulátoru.'],
    ['no company', 'Pro ukázková data potřebuješ právě jednu firmu, kterou vlastníš.'],
    ['not owner', 'Pro ukázková data potřebuješ právě jednu firmu, kterou vlastníš.'],
]);

it('ponechá existující nastavení kalendáře', function () {
    $settings = fn () => CompanyContext::run($this->company, fn () => CalendarSettings::query()->sole()->getAttributes());
    $result = app(Actions::class)->run(Actor::system($this->company), new SetCalendarSettings(array_fill_keys(range(1, 7), [['08:00', '17:00']]), 90, null));
    expect($result->ok())->toBeTrue();
    $before = $settings();
    app()->instance('env', 'local');

    $this->artisan('demo:seed', ['--phone' => $this->phone])->assertSuccessful();
    expect($settings())->toBe($before);
});
