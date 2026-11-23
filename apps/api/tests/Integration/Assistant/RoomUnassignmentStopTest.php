<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\EndReason;
use App\Domain\Appointments\Events\AppointmentReleased;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Price\PriceClaim;
use App\Domain\Calendar\Actions\SetCalendarSettings;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Rooms\Outbound\Dispatch\Dispatcher;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Questions\Notes\Cards\CardsClosedNote;
use App\Domain\Rooms\Outbound\Questions\Notes\PossiblySent\PossiblySentNote;
use App\Domain\Rooms\Outbound\Questions\Resend\ResendQuestion;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\Support\Appointments;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\RoomReturnScene;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\PriceList;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;

/*
 * Souběhy kolem vrácení přiřazení (#692): tah, který ve chvíli vrácení běží nebo má Petra jen
 * v historii, a co smí po vrácení zůstat. Scéna je v {@see RoomReturnScene}.
 */
uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    // Povolení a podpisy musí být nainstalované dřív, než scéna vyřeší singletony brány.
    Proposals::registerTestModules();
    PriceList::acceptSignatures();
    GrantedAreas::install(false);
    RoomReturnScene::build($this);
});

/** Odešlo: odpověď tahu v Janině místnosti je u zákazníka, tah je skončený. */
function markLeft(mixed $test, RoomMessage $message): void
{
    RoomReturnScene::markOutbound($test, $message);
}

/** První tah vyřídí Janu i Petrovu zprávu a odpověď odejde; další tah má Petra už jen v historii. */
function janaWritesAgain(mixed $test): void
{
    Turns::run($test->company, $test->jana->roomId);
    markLeft($test, RoomReturnScene::outbound($test)[0]);
    Rooms::sms($test->company, '+420731000111', 'Jana dodává.');
    app(EventConsumers::class)->run();
}

it('S1: poslední vstup je Janin a vrácení přijde během kontroly: odpověď psaná i nad Petrem neodejde, ani než proběhne konzument', function () {
    Rooms::sms($this->company, '+420731000111', 'Jana dodává.');
    $model = FakeModel::swap([
        ReplyTurns::call('Odpověď nad oběma lidmi.'),
        function () {
            RoomReturnScene::undo($this);

            return ReplyTurns::checkPasses();
        },
        ReplyTurns::call('Odpověď jen Janě.'),
        ReplyTurns::checkPasses(),
    ]);

    expect(Turns::run($this->company, $this->jana->roomId))->toBeFalse()
        ->and(Turns::outbound($this->company, $this->jana->roomId))->toBe([])
        ->and(Turns::handoffs($this->company))->toBe([]);

    expect(RoomReturnScene::turnJobs($this))->toContain($this->jana->roomId);
    Turns::run($this->company, $this->jana->roomId);
    $forJana = Turns::outbound($this->company, $this->jana->roomId);
    expect($forJana)->toHaveCount(1)->and($forJana[0]['body'])->toContain('Odpověď jen Janě.')
        ->and(RoomReturnScene::wholePrompt($model->prompts()[2]))->not->toContain('Petr píše dál.')->not->toContain('První dotaz Petra.');
});

it('L2: zastavený tah stáhne i zprávu řemeslníkovi „rovnou odpověděla“', function () {
    $item = PriceList::confirmedItem($this->company);
    GrantedAreas::install(true, onlyType: PriceClaim::class);
    FakeModel::swap([
        ReplyTurns::call('Pokládka vyjde {claim:1}.', [['kind' => 'price', 'price_item_id' => $item, 'quantity' => 12]]),
        function () {
            RoomReturnScene::undo($this);

            return ReplyTurns::checkPasses();
        },
    ]);

    Turns::run($this->company, $this->jana->roomId);

    [$notice] = RoomReturnScene::cards($this, 'notice');
    expect($notice->payload['text'])->toContain('rovnou odpověděla')
        ->and($notice->status)->toBe(ProposalStatus::Withdrawn)
        ->and(Turns::outbound($this->company, $this->jana->roomId))->toBe([]);
});

it('S2: tah jen nad Janinými vstupy, který má Petra v historii, se zastaví a nový ho v promptu nemá', function () {
    $model = FakeModel::swap([
        ReplyTurns::call('První odpověď.'), ReplyTurns::checkPasses(),
        function () {
            RoomReturnScene::undo($this);

            return ReplyTurns::call('Odpověď s Petrem v hlavě.');
        },
        ReplyTurns::call('Odpověď jen Janě.'), ReplyTurns::checkPasses(),
    ]);
    janaWritesAgain($this);

    Turns::run($this->company, $this->jana->roomId);
    expect(RoomReturnScene::wholePrompt($model->prompts()[2]))->toContain('První dotaz Petra.')
        ->and(Turns::outbound($this->company, $this->jana->roomId))->toHaveCount(1);

    expect(RoomReturnScene::turnJobs($this))->toContain($this->jana->roomId);
    Turns::run($this->company, $this->jana->roomId);
    $prompts = $model->prompts();
    expect(RoomReturnScene::wholePrompt($prompts[3]))->toContain('Jana dodává.')->not->toContain('První dotaz Petra.')->not->toContain('Petr píše dál.')
        ->and(array_column(Turns::outbound($this->company, $this->jana->roomId), 'body')[1])->toContain('Odpověď jen Janě.');
});

it('S2: zařazená odpověď tahu založeného po přiřazení se stáhne, i když vzal jen Janiny vstupy', function () {
    FakeModel::swap([
        ReplyTurns::call('První odpověď.'), ReplyTurns::checkPasses(),
        ReplyTurns::call('Odpověď s Petrem v hlavě.'), ReplyTurns::checkPasses(),
        ReplyTurns::call('Odpověď jen Janě.'), ReplyTurns::checkPasses(),
    ]);
    janaWritesAgain($this);
    Turns::run($this->company, $this->jana->roomId);
    $queued = RoomReturnScene::outbound($this)[1];
    expect($queued->status)->toBe(OutboundStatus::Queued);

    RoomReturnScene::undo($this);

    expect(RoomReturnScene::turnJobs($this))->toContain($this->jana->roomId)
        ->and(Rooms::message($this->company, $queued->id)->status)->toBe(OutboundStatus::Withdrawn);
    Turns::run($this->company, $this->jana->roomId);
    expect(collect(RoomReturnScene::outbound($this))->last()?->body)->toContain('Odpověď jen Janě.');
});

it('L7: konzument doběhne dřív než tah: tah skončí bez odpovědi a Jana dostane nový', function () {
    $model = FakeModel::swap([
        function () {
            RoomReturnScene::undo($this);
            app(EventConsumers::class)->run();

            return ReplyTurns::call('Odpověď nad oběma lidmi.');
        },
        ReplyTurns::call('Odpověď jen Janě.'),
        ReplyTurns::checkPasses(),
    ]);

    expect(Turns::run($this->company, $this->jana->roomId))->toBeTrue()
        ->and(Turns::outbound($this->company, $this->jana->roomId))->toBe([])
        ->and(Turns::handoffs($this->company))->toBe([]);

    Turns::run($this->company, $this->jana->roomId);
    expect(array_column(Turns::outbound($this->company, $this->jana->roomId), 'body'))->toHaveCount(1)
        ->and(RoomReturnScene::wholePrompt($model->prompts()[1]))->not->toContain('Petr píše dál.');
});

it('L1: po pádu mezi odesláním a koncem tahu Jana druhou odpověď nedostane', function () {
    FakeModel::swap([ReplyTurns::call('Odpověď nad oběma lidmi.'), ReplyTurns::checkPasses()]);
    Rooms::sms($this->company, '+420731000111', 'Jana dodává.');
    app(EventConsumers::class)->run();
    RoomReturnScene::crashAfterReply($this);
    markLeft($this, RoomReturnScene::outbound($this)[0]);

    RoomReturnScene::undo($this);

    expect(Turns::run($this->company, $this->jana->roomId))->toBeFalse()
        ->and(RoomReturnScene::turnJobs($this))->not->toContain($this->jana->roomId)
        ->and(Turns::outbound($this->company, $this->jana->roomId))->toHaveCount(1);
});

it('S3: oznámení o tom, co se stalo, po vrácení zůstane a věta o zavření nevznikne', function () {
    $item = PriceList::confirmedItem($this->company);
    GrantedAreas::install(true, onlyType: PriceClaim::class);
    Rooms::sms($this->company, '+420731000111', 'Jana dodává.');
    app(EventConsumers::class)->run();
    FakeModel::swap([ReplyTurns::call('Pokládka vyjde {claim:1}.', [['kind' => 'price', 'price_item_id' => $item, 'quantity' => 12]]), ReplyTurns::checkPasses()]);
    Turns::run($this->company, $this->jana->roomId);
    markLeft($this, RoomReturnScene::outbound($this)[0]);

    RoomReturnScene::undo($this);
    app(EventConsumers::class)->run();

    $notices = RoomReturnScene::cards($this, 'notice');
    expect($notices)->toHaveCount(1)
        ->and($notices[0]->payload['text'])->toContain('rovnou odpověděla')
        ->and($notices[0]->status)->toBe(ProposalStatus::Pending);
});

/** Tah založí podržení a otázku k němu. @return array{Appointments, Proposal} */
function holdWithQuestion(mixed $test): array
{
    $test->travelTo(Appointments::at('2026-11-09 10:00'));
    Turns::startAt(Appointments::at('2026-11-09 10:00'));
    $hours = [['08:00', '16:00']];
    CompanyActions::run($test->company, new SetCalendarSettings([1 => $hours, 2 => $hours, 3 => $hours, 4 => $hours, 5 => $hours], Appointments::SURVEY_MINUTES, null));
    // Řemeslník je jediný člen firmy: druhého by podržení odmítlo, nevědělo by, čí kalendář to je.
    $scene = new Appointments($test->company, $test->owner->id, $test->jana->senderPersonId, Jobs::create($test->company, $test->jana->senderPersonId));
    FakeModel::swap([HoldTurns::call(HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $scene->jobId)), Reply::withText('Hotovo.'), ReplyTurns::forcedFails()]);
    Turns::run($test->company, $test->jana->roomId, AssistantMode::Customer);
    app(EventConsumers::class)->run();
    [$appointment] = HoldTurns::appointments($scene);
    expect($appointment->state)->toBe(AppointmentState::AwaitingTradesman);
    [$question] = RoomReturnScene::cards($test, 'question');

    return [$scene, $question];
}

it('S3: otázka k podržení se zavře a podržení se uvolní, nezůstane viset', function () {
    [$scene, $question] = holdWithQuestion($this);

    RoomReturnScene::undo($this);
    app(EventConsumers::class)->run();

    [$released] = HoldTurns::appointments($scene);
    [$notice] = RoomReturnScene::cards($this, 'notice');
    expect(Proposals::load($this->company, $question->id)->status)->toBe(ProposalStatus::Withdrawn)
        ->and($released->state)->toBe(AppointmentState::Released)
        ->and($notice->payload['text'])->toContain('tohle už řešit nemusíme');
});

it('S3: karta s jiným časem k podržení se zavře a podržení se uvolní, nezůstane viset (#1073)', function () {
    [$scene, $question] = holdWithQuestion($this);
    expect(Proposals::answer($this->company, $this->owner->id, $question->id, ['option' => 'propose'])->ok())->toBeTrue();
    app(EventConsumers::class)->run();
    [$held] = HoldTurns::appointments($scene);
    $payload = ['kind' => 'appointment_time', 'appointment_id' => $held->id, 'version' => $held->version, 'parts' => [['starts_at' => '2026-11-12T09:00:00+01:00', 'ends_at' => '2026-11-12T10:00:00+01:00']], 'held_parts' => [['starts_at' => '2026-11-11T09:00:00+01:00', 'ends_at' => '2026-11-11T10:00:00+01:00']]];
    $card = Proposals::id(Proposals::send($this->company, Proposals::make('question', $payload, $this->jana->roomId, key: 'other-time-card', turnId: $question->turn_id)));

    RoomReturnScene::undo($this);
    app(EventConsumers::class)->run();

    expect(Proposals::load($this->company, $card)->status)->toBe(ProposalStatus::Withdrawn)
        ->and(HoldTurns::appointments($scene)[0]->state)->toBe(AppointmentState::Released);
});

it('L1: podržení uvolněné vrácením má vlastní důvod a nikomu se kvůli němu nic nepíše', function () {
    [$scene] = holdWithQuestion($this);

    RoomReturnScene::undo($this);
    app(EventConsumers::class)->run();

    [$released] = HoldTurns::appointments($scene);
    $event = RoomReturnScene::lastEvent($this, 'appointment.released');
    $type = new AppointmentReleased;
    expect($released->end_reason)->toBe(EndReason::AssignmentReturned)
        ->and($event->payload['reason'])->toBe(EndReason::AssignmentReturned->value)
        ->and($type->noticeText($event->payload, null))->toBeNull()
        ->and(CompanyContext::run($this->company->id, fn () => $type->cueSubject($event)))->toBeNull()
        ->and(RoomReturnScene::cards($this, 'notice'))->toHaveCount(1);
});

it('L6: povedené uvolnění po zavřené kartě žádné varování nezapíše', function () {
    [, $question] = holdWithQuestion($this);
    Log::spy();

    RoomReturnScene::undo($this);
    app(EventConsumers::class)->run();

    Log::shouldNotHaveReceived('warning', fn (string $message, array $context = []) => ($context['proposal_id'] ?? null) === $question->id);
});

it('L4: nepovedené uvolnění po zavřené kartě se zapíše s ID návrhu', function () {
    [$scene, $question] = holdWithQuestion($this);
    DB::connection(Connections::OWNER)->table('appointments')->whereIn('id', array_map(fn ($appointment) => $appointment->id, HoldTurns::appointments($scene)))->increment('version');
    Log::spy();

    RoomReturnScene::undo($this);
    app(EventConsumers::class)->run();

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []) => ($context['proposal_id'] ?? null) === $question->id);
});

it('S4: odešlá šablona není odpověď: po zavřené kartě se Janě odpoví znovu', function () {
    Rooms::sms($this->company, '+420731000111', 'Jana dodává.');
    app(EventConsumers::class)->run();
    FakeModel::swap([Reply::withText('Nevím, předám to.'), ReplyTurns::forcedFails(), ReplyTurns::call('Odpověď jen Janě.'), ReplyTurns::checkPasses()]);
    Turns::run($this->company, $this->jana->roomId);
    app(EventConsumers::class)->run();
    $template = RoomReturnScene::outbound($this)[0];
    expect($template->template)->not->toBeNull();
    markLeft($this, $template);

    RoomReturnScene::undo($this);

    expect(RoomReturnScene::turnJobs($this))->toContain($this->jana->roomId);
    Turns::run($this->company, $this->jana->roomId);
    expect(collect(RoomReturnScene::outbound($this))->last()?->body)->toContain('Odpověď jen Janě.');
});

it('L4: věta zní jako od člověka a ví, kolik věcí zavřela', function () {
    $persona = CompanyContext::run($this->company->id, fn () => app(AssistantPersonas::class)->of($this->company->id));

    expect((new CardsClosedNote)->sentence($persona, 1))->toContain('tohle už řešit nemusíme')->toContain('zavřela jsem to')->not->toContain('padla')
        ->and((new CardsClosedNote)->sentence($persona, 2))->toContain('tyhle věci')->toContain('zavřela jsem je')
        ->and((new PossiblySentNote)->sentence($persona, 1))->toContain('tu zprávu')->toContain('Možná odešla')
        ->and((new PossiblySentNote)->sentence($persona, 2))->toContain('ty zprávy')->toContain('Možná odešly');
});

it('S5: zprávu, kterou po vrácení znovu poslat nejde, dispečer dohledá naposledy a dál nechá být', function () {
    Outbound::registerTestModules();
    $message = RoomReturnScene::outboundUnknown($this, $this->later->messageId);
    RoomReturnScene::undo($this);
    DB::connection(Connections::OWNER)->table('room_messages')->where('id', $message->id)->update(['lookups' => Dispatcher::LOOKUPS - 1, 'channel' => 'email']);

    app(Dispatcher::class)->run($this->company->id, $message->id);

    expect(Rooms::message($this->company, $message->id)->lookups)->toBe(Dispatcher::LOOKUPS)
        ->and(array_filter(RoomReturnScene::cards($this, 'approval'), fn ($card) => $card->status === ProposalStatus::Pending))->toBe([])
        ->and(CompanyContext::run($this->company->id, fn () => app(ResendQuestion::class)->ask(Rooms::message($this->company, $message->id), 1, null, null)))->toBeNull();
});
