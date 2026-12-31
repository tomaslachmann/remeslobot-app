<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Tools\ConfirmOfferedTime\ConfirmOfferedTimeTool;
use App\Domain\Assistant\Tools\JobsUnderReview;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;

/*
 * Tah zákazníka ví, který nabídnutý čas čeká na jeho ano (#1083): popis místnosti nese `offered_times` s fakty termínu.
 * Bez toho měl model jen větu v historii a zákazníkovo „ano, platí“ nezapsal (živá zkouška 23. 12. 2026). Fakt mají jen
 * termíny, které najde `confirm_offered_time`: zákazníka téhle místnosti, na otevřené zakázce, čekající na zákazníka.
 * „Teď“ je pondělí 9. 11. 2026 10:00.
 */
uses(CleanDatabase::class);

beforeEach(function () {
    Turns::registerTestModules();
    Proposals::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene();
    $this->room = HoldTurns::room($this->scene);
    GrantedAreas::install(false);
});

afterEach(fn () => Turns::repairInserts());

/** Podržení zákazníka scény, které řemeslník přesunul na `$local`: čeká na zákazníka. */
function timeAwaitingCustomer(Appointments $scene, string $local = '2026-11-12 09:00'): string
{
    $id = $scene->held($scene->customer(), Appointments::slot('2026-11-11 09:00'));
    Appointments::ok($scene->propose($scene->tradesman(), $id, Appointments::slot($local)));
    HoldTurns::consumers();

    return $id;
}

/** Zákazník scény napíše „Ano, platí.“ a proběhne tah; vrátí místnost, jak ji dostalo první volání modelu. */
function roomOnYes(Appointments $scene): array
{
    Rooms::sms($scene->company, '777123456', 'Ano, platí.');
    $model = FakeModel::swap([Reply::withText('Hotovo.'), ReplyTurns::forcedFails()]);
    Turns::run($scene->company, HoldTurns::room($scene));

    return Turns::roomOf($model->prompts()[0]);
}

it('nabídnutý čas je v místnosti s fakty termínu a jeho začátek nástroj přijme', function () {
    $id = timeAwaitingCustomer($this->scene);

    $offered = roomOnYes($this->scene)['offered_times'];

    expect($offered)->toBe([[
        'id' => $id,
        'state' => 'awaiting_customer',
        'parts' => [['starts_at' => '2026-11-12T09:00:00+01:00', 'ends_at' => '2026-11-12T10:00:00+01:00']],
    ]]);

    Rooms::sms($this->scene->company, '777123456', 'Potvrzuji ten čas.');
    FakeModel::swap([Reply::withToolCall(ConfirmOfferedTimeTool::NAME, ['starts_at' => $offered[0]['parts'][0]['starts_at']], id: 'call_accept'), Reply::withText('Hotovo.'), ReplyTurns::forcedFails()]);
    Turns::run($this->scene->company, $this->room);

    expect($this->scene->load($id)->state)->toBe(AppointmentState::Agreed);
});

it('víc nabídnutých časů je v místnosti od nejdřívějšího', function () {
    $later = timeAwaitingCustomer($this->scene, '2026-11-13 09:00');
    $sooner = timeAwaitingCustomer($this->scene, '2026-11-12 09:00');

    expect(array_column(roomOnYes($this->scene)['offered_times'], 'id'))->toBe([$sooner, $later]);
});

it('čas, který na zákazníka místnosti nečeká, v místnosti není a klíč chybí', function (Closure $setup) {
    $setup($this->scene, $this->room);

    expect(roomOnYes($this->scene))->not->toHaveKey('offered_times');
})->with([
    'žádný termín' => [fn () => null],
    'nabídka jiného zákazníka' => [fn (Appointments $scene) => timeAwaitingCustomer($scene->otherCustomer())],
    'zákazník ho už potvrdil' => [fn (Appointments $scene) => Appointments::ok($scene->confirm($scene->customer(), timeAwaitingCustomer($scene)))],
    'zákazník ho odmítl' => [fn (Appointments $scene) => Appointments::ok($scene->decline($scene->customer(), timeAwaitingCustomer($scene)))],
    'řemeslník nabídku stáhl' => [fn (Appointments $scene) => Appointments::ok($scene->release($scene->tradesman(), timeAwaitingCustomer($scene)))],
    'zákazník domluvený termín zrušil' => [function (Appointments $scene) {
        $id = timeAwaitingCustomer($scene);
        Appointments::ok($scene->confirm($scene->customer(), $id));
        Appointments::ok($scene->cancel($scene->customer(), $id));
    }],
    'podržení čeká na řemeslníka' => [fn (Appointments $scene) => $scene->held($scene->customer(), Appointments::slot('2026-11-12 09:00'))],
    'zakázka čeká na kontrolu řemeslníka (#738)' => [function (Appointments $scene, string $room) {
        timeAwaitingCustomer($scene);
        Proposals::send($scene->company, new RaiseProposal('notice', 'room', $room, ['text' => 'Zakázka ke kontrole.'], JobsUnderReview::key($scene->jobId), about: About::noArea()->waiting()));
    }],
]);

it('tah bez zprávy zákazníka fakt nedostane: není na co říct ano', function () {
    timeAwaitingCustomer($this->scene);
    $company = $this->scene->company->id;
    $turn = new AssistantTurn((string) Str::uuid7(), $company, AssistantMode::Customer, RoomSubject::NAME, $this->room, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());

    $described = CompanyContext::run($company, fn (): string => app(RoomTurnSubject::class)->describe($turn, new TurnInputs([], $this->scene->customerId, historyToEnd: true)));

    expect($described)->not->toContain('offered_times');
});
