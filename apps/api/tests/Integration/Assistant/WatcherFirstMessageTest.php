<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\Reminders\ReminderTemplate;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Starts\Cue\CueStart;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Guards\TemplateGuards;
use App\Domain\Assistant\Tools\SendCustomerTemplate\SendCustomerTemplateTool;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\People\Actions\CreatePerson;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\People\Actions\SetReplyMode;
use App\Domain\People\ReplyMode;
use App\Domain\People\Roles\PersonRole;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Rooms\Actions\OpenPersonRoom;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WatcherThoughts;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\Outbound\TestTransport;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rules;

/*
 * Zpráva, kterou Bára zahajuje sama z myšlení, odejde i člověku, který ještě nenapsal, na jeho zapsaný kontakt (#1936,
 * zakladatel 11. 12. 2026: „Ano, stejná pravidla jako vždy (Doporučeno)“). Stejná definice dosažitelnosti a stejná pravidla jako u člověka, který už psal. Šev 3 s fake modelem nad
 * podnětem zakázky, skutečná fronta odchozích zpráv. „Teď“ je pondělí 9. 11. 2026 10:00; Jan Novák má jen zapsané číslo.
 *
 * | situace | chování |
 * |---|---|
 * | vlastní text (`write_customer`) zákazníkovi bez místnosti | místnost vznikne, zpráva s původem `assistant` jde SMS na číslo (`reply_to_id = null`) |
 * | připomínka termínu ze šablony, oblast povolená | odejde sama SMS na číslo |
 * | připomínka termínu ze šablony, oblast nepovolená | karta, místnost je její předmět; po schválení SMS na číslo |
 * | vlastní text v tichých hodinách | podržený do rána, ráno odejde SMS na číslo s oznámením AI, které nese i firmu (#1591) |
 * | zákazník řekl „nepište mi“ | odmítnuto (`REFUSED`), místnost zůstane prázdná, nic neodejde |
 * | dohoda „nikdy nezahajuj“ pro zprávy u člověka | odmítnuto (`agreement_forbids`), nic neodejde |
 * | „mluvím jen já“ | odmítnuto (`SILENT`), nic neodejde |
 * | člověk bez kontaktu, kterým jde doručit | `NO_CUSTOMER`, místnost nevznikne |
 * | karta s původem `assistant` z tahu zákazníka nebo bez tahu (nikdo ho nedoložil) | první zprávu nepošle (`no_reply_channel`) |
 *
 * Potvrzení termínu po kartě (`CustomerConfirmations`) tutéž díru nemá: posílá se jen k termínu, který Bára podržela
 * v rozhovoru se zákazníkem, takže zákazník už psal (`CustomerConfirmationTest`).
 */

uses(CleanDatabase::class);

const WATCHER_FIRST_TEXT = 'Poslal jste už ty fotky koupelny? Bez nich to pan Hájek nenacení.';

beforeEach(function () {
    Outbound::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake([RunAssistantTurn::class, FillAccountGender::class, FillAccountNameForms::class]);
    Outbound::at('2026-11-09 10:00');
    GrantedAreas::install();
    $scene = Appointments::scene();
    $novak = People::create($scene->company, 'Jan Novák', '+420602333444');
    $this->novak = new Appointments($scene->company, $scene->workerId, $novak, Jobs::create($scene->company, $novak));
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** Myslící tah nad zakázkou Nováka s odpověďmi `$replies`; vrátí model. @param list<Reply> $replies */
function watcherFirstThought(mixed $test, array $replies): FakeModel
{
    return WatcherThoughts::job($test->novak, $replies);
}

function watcherFirstText(): Reply
{
    return Reply::withToolCall(WriteCustomerTool::NAME, ['text' => WATCHER_FIRST_TEXT, 'topic' => 'messages'], id: 'call_write');
}

/** Bára zavolá připomínku termínu `$appointment`. */
function watcherFirstReminder(string $appointment): Reply
{
    return Reply::withToolCall(SendCustomerTemplateTool::NAME, ['template_id' => ReminderTemplate::NAME, 'claims' => [['kind' => 'appointment', 'id' => $appointment]]], id: 'call_reminder');
}

/** @return list<RoomMessage> odchozí zprávy Nováka; bez místnosti žádné */
function watcherFirstOutbound(mixed $test): array
{
    $room = WatcherThoughts::room($test->novak);

    return $room === '' ? [] : Outbound::outgoing($test->novak->company, $room);
}

/** Řemeslník schválí jedinou kartu a exekutor ji provede. */
function watcherFirstApprove(mixed $test): Proposal
{
    $company = $test->novak->company;
    $card = CompanyContext::run($company->id, fn () => Proposal::query()->where('type', 'approval')->sole());
    Proposals::answer($company, Proposals::tradesman($company), $card->id, ['decision' => 'approve']);
    Turns::drainEvents();

    return Proposals::load($company, $card->id);
}

it('vlastní text z myšlení zákazníkovi jen se zapsaným číslem: místnost vznikne a zpráva jde SMS na číslo', function () {
    Rules::messagesDefault($this->novak->company);
    expect(WatcherThoughts::room($this->novak))->toBe('');

    watcherFirstThought($this, [watcherFirstText(), ReplyTurns::checkPasses()]);
    $sent = watcherFirstOutbound($this);

    expect(WatcherThoughts::room($this->novak))->not->toBe('')
        ->and($sent)->toHaveCount(1)
        ->and($sent[0])->channel->toBe('sms')->reply_to_id->toBeNull()->initiated_by->toBe(InitiatedBy::Assistant)->body->toBe(WATCHER_FIRST_TEXT);
});

it('připomínka termínu z myšlení s povolenou oblastí odejde zákazníkovi jen se zapsaným číslem sama SMS na číslo', function () {
    GrantedAreas::install(granted: true);
    $appointment = $this->novak->held($this->novak->tradesman(), Appointments::slot('2026-11-11 09:00'));

    watcherFirstThought($this, [watcherFirstReminder($appointment), ReplyTurns::silent()]);
    $sent = watcherFirstOutbound($this);

    expect($sent)->toHaveCount(1)
        ->and($sent[0])->template->toBe(ReminderTemplate::NAME)->channel->toBe('sms')->reply_to_id->toBeNull()->initiated_by->toBe(InitiatedBy::Assistant);
});

it('připomínka termínu bez povolené oblasti: karta s místností zákazníka, po schválení odejde SMS na číslo', function () {
    $appointment = $this->novak->held($this->novak->tradesman(), Appointments::slot('2026-11-11 09:00'));

    watcherFirstThought($this, [watcherFirstReminder($appointment), ReplyTurns::silent()]);
    $room = WatcherThoughts::room($this->novak);
    $before = watcherFirstOutbound($this);
    $card = watcherFirstApprove($this);
    $sent = watcherFirstOutbound($this);

    expect($before)->toBe([])
        ->and($card->subject_id)->toBe($room)
        ->and($card->outcome)->toBe(SettlementOutcome::Approved)
        ->and($sent)->toHaveCount(1)
        ->and($sent[0])->template->toBe(ReminderTemplate::NAME)->channel->toBe('sms')->reply_to_id->toBeNull()->initiated_by->toBe(InitiatedBy::Tradesman);
});

it('zákazník jen se zapsaným číslem, který řekl „nepište mi“, z myšlení nic nedostane', function () {
    expect(CompanyActions::run($this->novak->company, new SetContactRefusal($this->novak->customerId, true))->ok())->toBeTrue();

    $model = watcherFirstThought($this, [watcherFirstText(), ReplyTurns::silent()]);

    expect(ReplyTurns::results($model)[0])->toBe([TemplateGuards::REFUSED, true])
        ->and(WatcherThoughts::room($this->novak))->not->toBe('')
        ->and(watcherFirstOutbound($this))->toBe([]);
});

it('vlastní text z myšlení v tichých hodinách se zákazníkovi jen se zapsaným číslem podrží a ráno odejde SMS na číslo', function () {
    Rules::messagesDefault($this->novak->company);
    Outbound::at('2026-11-09 21:30');

    watcherFirstThought($this, [watcherFirstText(), ReplyTurns::checkPasses()]);
    [$queued] = watcherFirstOutbound($this);
    Outbound::dispatch('2026-11-10 09:00');

    expect($queued->held_until)->not->toBeNull()
        ->and(Outbound::message($this->novak->company, $queued->id))->status->toBe(OutboundStatus::Sent)->channel->toBe('sms')
        // Člověk, který nikdy nepsal, se z oznámení AI dozví i firmu (#1591).
        ->body->toBe('Dobrý den, jsem Bára, AI asistentka řemeslníka z firmy Hájek podlahy. '.WATCHER_FIRST_TEXT);
});

// Místnost vzniká až ve volání nástroje (#1936), při skládání kontextu ještě není; představení je dlužné i tak (#2033, review B1).
it('první vlastní text člověku bez místnosti: Bára ví o představení s firmou a zákazník dostane jediný pozdrav', function () {
    Rules::messagesDefault($this->novak->company);
    $opening = 'Dobrý den, jsem Bára, AI asistentka řemeslníka z firmy Hájek podlahy.';
    expect(WatcherThoughts::room($this->novak))->toBe('');

    $model = watcherFirstThought($this, [watcherFirstText(), ReplyTurns::checkPasses()]);
    [$queued] = watcherFirstOutbound($this);
    Outbound::dispatch('2026-11-09 10:05');

    expect($model->prompts()[0]->system)->toContain("Před tvoji odpověď se v této zprávě sama přidá věta „{$opening}“")
        ->and(Outbound::message($this->novak->company, $queued->id))->status->toBe(OutboundStatus::Sent)->body->toBe("{$opening} ".WATCHER_FIRST_TEXT);
});

it('dohoda „nikdy nezahajuj“ u zákazníka jen se zapsaným číslem: z myšlení nic nedostane', function () {
    Rules::agree($this->novak->company, 'never_initiate', 'person', $this->novak->customerId, Rules::COMPOSED, ['forbids' => true, 'topic' => 'messages']);

    $model = watcherFirstThought($this, [watcherFirstText(), ReplyTurns::silent()]);

    expect(ReplyTurns::results($model)[0][0])->toStartWith('S řemeslníkem máš dohodu')->toContain('agreement_forbids')
        ->and(watcherFirstOutbound($this))->toBe([]);
});

it('zákazník jen se zapsaným číslem v režimu „mluvím jen já“ z myšlení nic nedostane', function () {
    Appointments::ok(CompanyActions::run($this->novak->company, new SetReplyMode($this->novak->customerId, ReplyMode::Silent)));

    $model = watcherFirstThought($this, [watcherFirstText(), ReplyTurns::silent()]);

    expect(ReplyTurns::results($model)[0])->toBe([TemplateGuards::SILENT, true])
        ->and(watcherFirstOutbound($this))->toBe([]);
});

it('člověk bez kontaktu, kterým jde doručit: z myšlení mu nic nejde a místnost nevznikne', function () {
    TestTransport::$reaches = false;
    $company = $this->novak->company;
    $person = CompanyActions::string(CompanyActions::run($company, new CreatePerson('Petr Svoboda', roles: [PersonRole::Customer], identifiers: [['type' => 'email', 'value' => 'petr.svoboda@example.cz']]))->data['person_id'] ?? null, 'Akce nevrátila ID člověka.');
    $svoboda = new Appointments($company, $this->novak->workerId, $person, Jobs::create($company, $person));

    $model = WatcherThoughts::job($svoboda, [watcherFirstText(), ReplyTurns::silent()]);

    expect(ReplyTurns::results($model)[0])->toBe([WriteCustomerTool::NO_CUSTOMER, true])
        ->and(WatcherThoughts::room($svoboda))->toBe('');
});

it('karta s původem Báry, který tah nedoložil, první zprávu nepošle', function (Closure $turn) {
    $company = $this->novak->company;
    $room = CompanyActions::run($company, new OpenPersonRoom($this->novak->customerId), 'test:room', $this->novak->tradesman())->data['room_id'];
    $command = ['type' => 'customer_reply', 'input' => ['initiated_by' => 'assistant', 'reply' => ['text' => 'Dobrý den.'], 'reply_to_input_id' => null]];
    $card = Proposals::id(Proposals::send($company, Proposals::make('approval', ['text' => 'Poslat Novákovi zprávu?', 'command' => $command], $room, turnId: $turn($company, $room))));

    Proposals::answer($company, Proposals::tradesman($company), $card, ['decision' => 'approve']);
    app(EventConsumers::class)->run();

    expect(Proposals::load($company, $card)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(watcherFirstOutbound($this))->toBe([]);
})->with([
    'bez tahu' => [fn (Company $company, string $room): ?string => null],
    'z tahu zákazníka' => [fn (Company $company, string $room): string => Turns::finished($company, AssistantMode::Customer, $room)],
]);

it('karta z myšlení pošle první zprávu na zapsané číslo', function () {
    $company = $this->novak->company;
    $room = CompanyActions::run($company, new OpenPersonRoom($this->novak->customerId), 'test:room', $this->novak->tradesman())->data['room_id'];
    $command = ['type' => 'customer_reply', 'input' => ['initiated_by' => 'tradesman', 'reply' => ['text' => 'Dobrý den, jak to vypadá s fotkami?'], 'reply_to_input_id' => null]];
    $turn = Turns::finished($company, AssistantMode::Watcher, $room, trigger: CueStart::TRIGGER);
    $card = Proposals::id(Proposals::send($company, Proposals::make('approval', ['text' => 'Poslat Novákovi zprávu?', 'command' => $command], $room, turnId: $turn)));

    Proposals::answer($company, Proposals::tradesman($company), $card, ['decision' => 'approve']);
    app(EventConsumers::class)->run();
    $sent = watcherFirstOutbound($this);

    expect(Proposals::load($company, $card)->outcome)->toBe(SettlementOutcome::Approved)
        ->and($sent)->toHaveCount(1)
        ->and($sent[0])->channel->toBe('sms')->reply_to_id->toBeNull()->initiated_by->toBe(InitiatedBy::Tradesman);
});
