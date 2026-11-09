<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\FollowUp\RunFollowUpTurn;
use App\Domain\Assistant\Internal\TurnCursor;
use App\Domain\Assistant\Internal\TurnFollowUps;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Subjects\Room\FollowUp\FollowUpTrigger;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Events\EventTypes;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\FollowUpTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Rychlé tlačítko na kartě předá odpověď zákazníkovi (#810; zakladatel 9. 11. 2026: „Bára to předá sama
 * (Recommended)“). Přes šev: tah zákazníka s `ask_tradesman`, odpověď řemeslníka, konzumenti událostí a
 * job navazujícího tahu s fake modelem. Čísla jsou řádky tabulky testů v ticketu.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    TradesmanTurns::install();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->scene = Appointments::scene();
    app(EventConsumers::class)->run();
    $this->company = $this->scene->company;
});

const CARD_QUESTION = 'Odvezeš starou podlahu?';
const CARD_OPTION = 'Ano, odvoz můžu zajistit';
const CARD_PRICE = 'Ano, odvoz za 500 Kč';
const CARD_REPLY = 'Odvoz staré podlahy vám řemeslník zajistí.';

/** Zákazník napsal a Bára se kvůli němu zeptala řemeslníka; vrátí ID karty. */
function cardAsked(Company $company, string $room, array $options = [CARD_OPTION, 'Ne', CARD_PRICE]): string
{
    FakeModel::swap([Reply::withToolCall(AskTradesmanTool::NAME, ['question' => CARD_QUESTION, 'options' => $options], id: 'call_ask'), Reply::withText('Zeptám se.')]);
    Turns::run($company, $room);

    return CompanyContext::run($company->id, fn () => Proposal::query()->where('subject_id', $room)->where('type', 'question')->orderByDesc('created_at')->firstOrFail()->id);
}

function cardTapped(mixed $test, string $card, string $option = CARD_OPTION): void
{
    Proposals::answer($test->company, $test->scene->workerId, $card, ['option' => $option]);
    Turns::drainEvents();
}

function cardNotices(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'notice')->orderBy('created_at')->get()->map(fn (object $row) => json_decode($row->payload, true)['text'])->all());
}

function cardReceived(Company $company): string
{
    return (string) Rooms::receive($company, new IncomingMessage('sms', 'test', 'ongoing', FollowUpTurns::ASKED, conversationKey: 'test'))->roomId;
}

function cardRedeliver(string $companyId, string $card): void
{
    CompanyContext::run($companyId, function () use ($card) {
        $row = DB::table('domain_events')->where('type', 'proposal.answered')->where('aggregate_id', $card)->sole();
        app(FollowUpTrigger::class)->handle(StoredEvent::fromRow($row, app(EventTypes::class)));
    });
}

it('1: ťuknutí na možnost pošle zákazníkovi odpověď, vstupem je text možnosti', function () {
    $room = FollowUpTurns::room($this->company);
    $card = cardAsked($this->company, $room);
    $before = FollowUpTurns::outbound($this->company, $room);

    cardTapped($this, $card);
    $job = FollowUpTurns::job();
    $model = FollowUpTurns::run($job, [ReplyTurns::call(CARD_REPLY), ReplyTurns::checkPasses()]);

    expect($job->proposalId)->toBe($card)
        ->and(FollowUpTurns::turns($this->company))->toHaveCount(1)
        ->and(json_decode(Turns::inputsOf(FollowUpTurns::turnPrompt($model)), true)[0])->toMatchArray([
            'body' => CARD_OPTION, 'from' => 'tradesman_answer', 'in_reply_to' => ['question' => CARD_QUESTION, 'asked_at' => null],
        ])
        ->and(ReplyTurns::checkedClaims(ReplyTurns::checkCalls($model)[0]))->toEqual([['kind' => 'tradesman_words', 'content' => ['said' => CARD_OPTION, 'question' => CARD_QUESTION]]])
        ->and(FollowUpTurns::outbound($this->company, $room))->toBe([...$before, CARD_REPLY])
        ->and(FollowUpTurns::cards($this->company))->toBe([]);
});

it('1: starší karta bez rozsahu vstupů v obsahu najde zprávu přes tah, který ji položil', function () {
    $room = FollowUpTurns::room($this->company);
    $card = cardAsked($this->company, $room);
    $payload = CompanyContext::run($this->company->id, fn () => Proposals::load($this->company, $card)->payload);

    cardTapped($this, $card);
    FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call(CARD_REPLY), ReplyTurns::checkPasses()]);

    expect($payload)->not->toHaveKey('last_input_id')
        ->and(FollowUpTurns::turns($this->company)[0]->last_input_id)->toBe(Turns::all($this->company)[0]->last_input_id);
});

it('1: rozsah vstupů tahu čte jen firma, které tah patří', function () {
    $room = FollowUpTurns::room($this->company);
    cardAsked($this->company, $room);
    $turn = Turns::all($this->company)[0]->id;
    $other = Companies::create('Cizí firma');
    $inputsOf = fn (string $companyId) => CompanyContext::run($companyId, fn () => app(TurnFollowUps::class)->inputsOf($turn));

    expect($inputsOf($other->id))->toBeNull()
        ->and($inputsOf($this->company->id))->not->toBeNull();
});

it('2: dvojité ťuknutí je jedno rozhodnutí a opakovaná událost nepřidá tah ani zprávu', function () {
    $room = FollowUpTurns::room($this->company);
    $card = cardAsked($this->company, $room);

    cardTapped($this, $card);
    $second = Proposals::answer($this->company, $this->scene->workerId, $card, ['option' => CARD_OPTION]);
    Turns::drainEvents();
    cardRedeliver($this->company->id, $card);

    expect($second->rejectionCode(''))->toBe('already_decided');
    $jobs = Queue::pushed(RunFollowUpTurn::class);
    expect($jobs)->toHaveCount(2);

    FollowUpTurns::run($jobs[0], [ReplyTurns::call(CARD_REPLY), ReplyTurns::checkPasses()]);
    $model = FollowUpTurns::run($jobs[1], []);

    expect($model->prompts())->toBe([])
        ->and(FollowUpTurns::turns($this->company))->toHaveCount(1)
        ->and(array_count_values(FollowUpTurns::outbound($this->company, $room))[CARD_REPLY])->toBe(1);
});

it('3: možnost s cenou odejde rovnou a druhá karta nevznikne (#830)', function () {
    $room = FollowUpTurns::room($this->company);
    $card = cardAsked($this->company, $room);
    $before = FollowUpTurns::outbound($this->company, $room);
    $text = 'Odvoz vás vyjde na 500 Kč.';

    cardTapped($this, $card, CARD_PRICE);
    FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call($text, [['kind' => 'relayed_terms']]), ReplyTurns::checkPasses()]);

    expect(FollowUpTurns::outbound($this->company, $room))->toBe([...$before, $text])
        ->and(FollowUpTurns::cards($this->company))->toBe([]);
});

it('3: možnost se slevou jde řemeslníkovi ke schválení a sama neodejde; schválení další tah nespustí', function () {
    $room = FollowUpTurns::room($this->company);
    $card = cardAsked($this->company, $room);
    $before = FollowUpTurns::outbound($this->company, $room);
    $text = 'Řemeslník vám dá slevu 10 %.';

    cardTapped($this, $card, CARD_PRICE);
    FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call($text, [['kind' => 'relayed_discount']]), ReplyTurns::checkPasses()]);

    expect(FollowUpTurns::outbound($this->company, $room))->toBe([...$before, ReplyTurns::PENDING_TEXT])
        ->and(FollowUpTurns::cards($this->company))->toHaveCount(1)
        ->and(json_decode(FollowUpTurns::cards($this->company)[0]->payload, true)['command']['input']['reply']['text'])->toBe($text);

    Proposals::answer($this->company, $this->scene->workerId, FollowUpTurns::cards($this->company)[0]->id, ['decision' => 'approve']);
    Turns::drainEvents();

    expect(FollowUpTurns::outbound($this->company, $room))->toBe([...$before, ReplyTurns::PENDING_TEXT, $text]);
    Queue::assertPushed(RunFollowUpTurn::class, 1);
});

it('4: otázka z rozhovoru s řemeslníkem žádný tah pro zákazníka nespustí', function () {
    $card = Proposals::id(Proposals::send($this->company, Proposals::make('question', ['kind' => 'text', 'text' => CARD_QUESTION, 'options' => [CARD_OPTION]], $this->scene->workerId, subjectType: 'conversation', turnId: Turns::finished($this->company, AssistantMode::Customer))));

    cardTapped($this, $card);

    FollowUpTurns::assertNoJob();
    expect(cardNotices($this->company))->toBe([]);
});

it('4: karta z tahu řemeslníka nad místností a karta bez tahu zůstanou u řemeslníka', function (Closure $turn) {
    $room = FollowUpTurns::room($this->company);
    $card = Proposals::id(Proposals::send($this->company, Proposals::make('question', ['kind' => 'text', 'text' => CARD_QUESTION, 'options' => [CARD_OPTION]], $room, turnId: $turn($this->company, $room))));

    cardTapped($this, $card);

    FollowUpTurns::assertNoJob();
    expect(cardNotices($this->company))->toBe([]);
})->with([
    'tah řemeslníka' => [fn (Company $company, string $room) => Turns::finished($company, AssistantMode::Tradesman, $room)],
    'neznámý tah' => [fn () => null],
]);

it('5: „mluvím jen já“: žádná zpráva, řemeslník se dozví proč, i při opakované události jednou', function () {
    People::create($this->company, 'Jana Nováková', '+420602111222');
    $room = FollowUpTurns::room($this->company);
    $card = cardAsked($this->company, $room);
    $before = FollowUpTurns::outbound($this->company, $room);
    Outbound::silent($this->company, (string) CompanyContext::run($this->company->id, fn () => RoomCustomer::of($room)));

    cardTapped($this, $card);
    cardRedeliver($this->company->id, $card);

    FollowUpTurns::assertNoJob();
    expect(FollowUpTurns::turns($this->company))->toBe([])
        ->and(FollowUpTurns::outbound($this->company, $room))->toBe($before)
        ->and(cardNotices($this->company))->toBe(['Tvoji odpověď „'.CARD_OPTION.'“ se mi nepodařilo předat. Jana Nováková se to ode mě nedozví: máš nastavené, že tomuhle zákazníkovi píšeš jen ty. Napiš nebo zavolej, ať to ví.']);
});

it('5: změna jména mezi doručeními události: zpráva řemeslníkovi zůstane jedna a konzument nespadne', function () {
    $person = People::create($this->company, 'Jana Nováková', '+420602111222');
    $room = FollowUpTurns::room($this->company);
    $card = cardAsked($this->company, $room);
    Outbound::silent($this->company, (string) $person);
    cardTapped($this, $card);
    DB::connection('pgsql_owner')->table('persons')->where('id', $person)->update(['display_name' => 'Jana Svobodová']);

    cardRedeliver($this->company->id, $card);

    expect(cardNotices($this->company))->toHaveCount(1)
        ->and(cardNotices($this->company)[0])->toContain('Jana Nováková');
});

it('5: místnost bez člověka: žádná zpráva, řemeslník se dozví proč', function () {
    $room = cardReceived($this->company);
    $card = cardAsked($this->company, $room);
    $before = FollowUpTurns::outbound($this->company, $room);

    cardTapped($this, $card);

    FollowUpTurns::assertNoJob();
    expect(FollowUpTurns::outbound($this->company, $room))->toBe($before)
        ->and(cardNotices($this->company))->toBe(['Tvoji odpověď „'.CARD_OPTION.'“ se mi nepodařilo předat. Zákazník se to ode mě nedozví: nevím, kdo v téhle místnosti je, takže mu nemám jak napsat. Jestli na něj máš kontakt, ozvi se mu.']);
});

it('5: překážka až po ťuknutí: bez modelu a bez zprávy, řemeslník dostane předání', function () {
    $room = FollowUpTurns::room($this->company);
    $card = cardAsked($this->company, $room);
    $before = FollowUpTurns::outbound($this->company, $room);
    cardTapped($this, $card);
    $job = FollowUpTurns::job();
    Outbound::silent($this->company, (string) CompanyContext::run($this->company->id, fn () => RoomCustomer::of($room)));

    $model = FollowUpTurns::run($job, []);

    expect($model->prompts())->toBe([])
        ->and(FollowUpTurns::turns($this->company)[0]->error)->toBe('not_started')
        ->and(FollowUpTurns::outbound($this->company, $room))->toBe($before)
        ->and(Turns::handoffs($this->company)[0]['payload']['customer_notified'])->toBeFalse();
});

it('6: zákazník mezitím napsal: tah odpoví jen na to, co řekl řemeslník, a kurzor zůstane', function () {
    $room = FollowUpTurns::room($this->company);
    $card = cardAsked($this->company, $room);
    $cursor = fn () => app(TurnCursor::class)->answeredUntil($this->company->id, AssistantMode::Customer, 'room', $room);
    Rooms::sms($this->company, '+420602111222', 'A kdy přijedete?');
    $before = $cursor();

    cardTapped($this, $card);
    $model = FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call(CARD_REPLY), ReplyTurns::checkPasses()]);

    expect(array_column(json_decode(Turns::inputsOf(FollowUpTurns::turnPrompt($model)), true), 'body'))->toBe([CARD_OPTION])
        ->and($cursor())->toBe($before);

    FakeModel::swap([ReplyTurns::call('Přijede ve čtvrtek.', [['kind' => 'relayed_terms']]), ReplyTurns::checkPasses()]);
    Turns::run($this->company, $room);

    expect(Turns::all($this->company))->toHaveCount(3);
});

it('7: v místnosti běží jiný tah: dokončí se a navazující tah proběhne po něm', function () {
    $room = FollowUpTurns::room($this->company);
    $card = cardAsked($this->company, $room);
    $input = Rooms::sms($this->company, '+420602111222', 'A kdy přijedete?');
    app(TurnJournal::class)->start($this->company->id, AssistantMode::Customer, 'room', $room, null, (string) $input->messageId, 'v');

    cardTapped($this, $card);
    $job = FollowUpTurns::job();
    FollowUpTurns::run($job, [ReplyTurns::call('Hned to zjistím.'), ReplyTurns::checkPasses()]);

    expect(FollowUpTurns::turns($this->company))->toBe([]);
    $jobs = Queue::pushed(RunFollowUpTurn::class);
    expect($jobs)->toHaveCount(2)
        ->and($jobs[1]->proposalId)->toBe($card);

    FollowUpTurns::run($jobs[1], [ReplyTurns::call(CARD_REPLY), ReplyTurns::checkPasses()]);

    expect(FollowUpTurns::turns($this->company))->toHaveCount(1)
        ->and(FollowUpTurns::outbound($this->company, $room))->toContain(CARD_REPLY);
});

it('8: karty, které se samy nepředávají, žádný navíc tah nespustí', function (array $payload, array $answer) {
    $room = FollowUpTurns::room($this->company);
    $card = Proposals::id(Proposals::send($this->company, Proposals::make('question', $payload, $room, turnId: Turns::finished($this->company, AssistantMode::Customer, $room))));

    Proposals::answer($this->company, $this->scene->workerId, $card, $answer);
    Turns::drainEvents();

    FollowUpTurns::assertNoJob();
    expect(cardNotices($this->company))->toBe([]);
})->with([
    'žádost o termín, jiný čas' => [['kind' => 'appointment_request', 'appointment_id' => '0190a0a0-0000-7000-8000-000000000001', 'version' => 1], ['option' => 'propose']],
    'poznámka od zákazníka' => [['kind' => 'customer_note', 'text' => 'Má rád ráno.'], ['option' => 'remember']],
    'vlastní slova na kartě otázky' => [['kind' => 'text', 'text' => CARD_QUESTION, 'options' => [CARD_OPTION]], ['text' => 'Ano, ale až příští týden.']],
]);

it('9: přesměrovaná místnost: tah i odpověď jdou do cílové místnosti', function () {
    $source = cardReceived($this->company);
    $card = cardAsked($this->company, $source);
    $target = (string) CompanyActions::run($this->company, new AssignRoom($source, People::create($this->company, 'Jana', '+420731000111')))->data['room_id'];

    cardTapped($this, $card);
    $job = FollowUpTurns::job();
    FollowUpTurns::run($job, [ReplyTurns::call(CARD_REPLY), ReplyTurns::checkPasses()]);

    expect($job->subjectId)->toBe($target)
        ->and(FollowUpTurns::turns($this->company)[0]->subject_id)->toBe($target)
        ->and(FollowUpTurns::outbound($this->company, $target))->toContain(CARD_REPLY);
});
