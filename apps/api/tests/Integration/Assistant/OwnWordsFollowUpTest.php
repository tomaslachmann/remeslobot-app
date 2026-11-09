<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolResult;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\FollowUp\CustomerFollowUp;
use App\Domain\Assistant\FollowUp\RunFollowUpTurn;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Tools\SkipCustomerReply\SkipCustomerReplyTool;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\CardAnswers;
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
 * Odpověď vlastními slovy na kartě předá Bára zákazníkovi (#827; zakladatel 9. 11. 2026: „Bára to předá
 * sama (Recommended)“): stejný navazující tah jako u rychlého tlačítka z #810. Přes šev: tah zákazníka
 * s `ask_tradesman`, odpověď řemeslníka, konzumenti událostí a job navazujícího tahu s fake modelem.
 * Čísla jsou řádky tabulky testů v ticketu; řádek 10 přidal manažer v review #829 (B1).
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

/** Fakt i pokyn Báře v jedné větě; co z toho platí pro zákazníka, pozná Bára. */
const OWN_WORDS = 'Řekni mu, že starou podlahu odvezu.';

const OWN_WORDS_PRICE = 'Odvoz udělám za 500 Kč, napiš mu to.';

const OWN_WORDS_SILENT = 'Nic mu nepiš, zavolám mu sám.';

/** Řemeslník odpoví na kartu `$card` vlastními slovy. */
function ownWordsAnswered(mixed $test, string $card, string $words = OWN_WORDS): void
{
    CardAnswers::answer($test->scene, $card, ['text' => $words]);
}

it('1: odpověď vlastními slovy: jeden navazující tah, vstupem jsou jeho slova jako data a zákazník dostane zprávu', function () {
    $room = FollowUpTurns::room($this->company);
    $card = CardAnswers::ask($this->company, $room);
    $before = FollowUpTurns::outbound($this->company, $room);

    ownWordsAnswered($this, $card);
    $job = FollowUpTurns::job();
    $model = FollowUpTurns::run($job, [ReplyTurns::call(CardAnswers::REPLY), ReplyTurns::checkPasses()]);
    $prompt = FollowUpTurns::turnPrompt($model);

    expect($job->proposalId)->toBe($card)
        ->and(FollowUpTurns::turns($this->company))->toHaveCount(1)
        ->and(json_decode(Turns::inputsOf($prompt), true))->toHaveCount(1)
        ->and(json_decode(Turns::inputsOf($prompt), true)[0])->toMatchArray([
            'body' => OWN_WORDS, 'from' => 'tradesman_answer', 'in_reply_to' => ['question' => CardAnswers::QUESTION, 'asked_at' => null],
        ])
        ->and($prompt->system)->not->toContain(OWN_WORDS)
        ->and(ReplyTurns::checkedClaims(ReplyTurns::checkCalls($model)[0]))->toEqual([['kind' => 'tradesman_words', 'content' => ['said' => OWN_WORDS, 'question' => CardAnswers::QUESTION]]])
        ->and(FollowUpTurns::outbound($this->company, $room))->toBe([...$before, CardAnswers::REPLY])
        ->and(FollowUpTurns::cards($this->company))->toBe([]);
});

it('2: opakované doručení události: jeden tah a jedna zpráva', function () {
    $room = FollowUpTurns::room($this->company);
    $card = CardAnswers::ask($this->company, $room);

    ownWordsAnswered($this, $card);
    CardAnswers::redeliver($this->company->id, $card);
    $jobs = Queue::pushed(RunFollowUpTurn::class);
    expect($jobs)->toHaveCount(2);

    FollowUpTurns::run($jobs[0], [ReplyTurns::call(CardAnswers::REPLY), ReplyTurns::checkPasses()]);
    $model = FollowUpTurns::run($jobs[1], []);

    expect($model->prompts())->toBe([])
        ->and(FollowUpTurns::turns($this->company))->toHaveCount(1)
        ->and(array_count_values(FollowUpTurns::outbound($this->company, $room))[CardAnswers::REPLY])->toBe(1);
});

it('3: slova s cenou: zpráva jde řemeslníkovi ke schválení a sama neodejde', function () {
    $room = FollowUpTurns::room($this->company);
    $card = CardAnswers::ask($this->company, $room);
    $before = FollowUpTurns::outbound($this->company, $room);
    $text = 'Odvoz vás vyjde na 500 Kč.';

    ownWordsAnswered($this, $card, OWN_WORDS_PRICE);
    FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call($text, [['kind' => 'relayed_terms']]), ReplyTurns::checkPasses()]);

    expect(FollowUpTurns::outbound($this->company, $room))->toBe([...$before, ReplyTurns::PENDING_TEXT])
        ->and(FollowUpTurns::outbound($this->company, $room))->not->toContain($text)
        ->and(FollowUpTurns::cards($this->company))->toHaveCount(1)
        ->and(json_decode(FollowUpTurns::cards($this->company)[0]->payload, true)['command']['input']['reply']['text'])->toBe($text);
});

it('4: otázka bez zákazníka: odpověď vlastními slovy žádný tah nespustí', function (Closure $card) {
    ownWordsAnswered($this, $card($this->company, $this->scene));

    FollowUpTurns::assertNoJob();
    expect(CardAnswers::notices($this->company))->toBe([]);
})->with([
    'rozhovor s řemeslníkem' => [fn (Company $company, Appointments $scene) => Proposals::id(Proposals::send($company, Proposals::make('question', ['kind' => 'text', 'text' => CardAnswers::QUESTION, 'options' => [CardAnswers::OPTION]], $scene->workerId, subjectType: 'conversation', turnId: Turns::finished($company, AssistantMode::Customer))))],
    'karta z tahu řemeslníka nad místností' => [function (Company $company) {
        $room = FollowUpTurns::room($company);

        return Proposals::id(Proposals::send($company, Proposals::make('question', ['kind' => 'text', 'text' => CardAnswers::QUESTION, 'options' => [CardAnswers::OPTION]], $room, turnId: Turns::finished($company, AssistantMode::Tradesman, $room))));
    }],
    'karta bez tahu nad místností' => [fn (Company $company) => Proposals::id(Proposals::send($company, Proposals::make('question', ['kind' => 'text', 'text' => CardAnswers::QUESTION, 'options' => [CardAnswers::OPTION]], FollowUpTurns::room($company), turnId: null)))],
]);

it('5: „mluvím jen já“: žádná zpráva a řemeslník se dozví proč, i při opakované události jednou', function () {
    People::create($this->company, 'Jana Nováková', '+420602111222');
    $room = FollowUpTurns::room($this->company);
    $card = CardAnswers::ask($this->company, $room);
    $before = FollowUpTurns::outbound($this->company, $room);
    Outbound::silent($this->company, (string) CompanyContext::run($this->company->id, fn () => RoomCustomer::of($room)));

    ownWordsAnswered($this, $card);
    CardAnswers::redeliver($this->company->id, $card);

    FollowUpTurns::assertNoJob();
    expect(FollowUpTurns::turns($this->company))->toBe([])
        ->and(FollowUpTurns::outbound($this->company, $room))->toBe($before)
        ->and(CardAnswers::notices($this->company))->toBe(['Tvoji odpověď „'.OWN_WORDS.'“ se mi nepodařilo předat. Jana Nováková se to ode mě nedozví: máš nastavené, že tomuhle zákazníkovi píšeš jen ty. Napiš nebo zavolej, ať to ví.']);
});

it('5: místnost bez člověka: žádná zpráva a řemeslník se dozví proč', function () {
    $room = CardAnswers::anonymousRoom($this->company);
    $card = CardAnswers::ask($this->company, $room);
    $before = FollowUpTurns::outbound($this->company, $room);

    ownWordsAnswered($this, $card);

    FollowUpTurns::assertNoJob();
    expect(FollowUpTurns::outbound($this->company, $room))->toBe($before)
        ->and(CardAnswers::notices($this->company))->toBe(['Tvoji odpověď „'.OWN_WORDS.'“ se mi nepodařilo předat. Zákazník se to ode mě nedozví: nevím, kdo v téhle místnosti je, takže mu nemám jak napsat. Jestli na něj máš kontakt, ozvi se mu.']);
});

it('6: v místnosti běží jiný tah: navazující tah se neztratí a proběhne po něm', function () {
    $room = FollowUpTurns::room($this->company);
    $card = CardAnswers::ask($this->company, $room);
    $input = Rooms::sms($this->company, '+420602111222', 'A kdy přijedete?');
    app(TurnJournal::class)->start($this->company->id, AssistantMode::Customer, 'room', $room, null, (string) $input->messageId, 'v');

    ownWordsAnswered($this, $card);
    FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call('Hned to zjistím.'), ReplyTurns::checkPasses()]);

    expect(FollowUpTurns::turns($this->company))->toBe([]);
    $jobs = Queue::pushed(RunFollowUpTurn::class);
    expect($jobs)->toHaveCount(2)
        ->and($jobs[1]->proposalId)->toBe($card);

    FollowUpTurns::run($jobs[1], [ReplyTurns::call(CardAnswers::REPLY), ReplyTurns::checkPasses()]);

    expect(FollowUpTurns::turns($this->company))->toHaveCount(1)
        ->and(FollowUpTurns::outbound($this->company, $room))->toContain(CardAnswers::REPLY);
});

it('7: přesměrovaná místnost: tah i odpověď jdou do cílové místnosti', function () {
    $source = CardAnswers::anonymousRoom($this->company);
    $card = CardAnswers::ask($this->company, $source);
    $target = (string) CompanyActions::run($this->company, new AssignRoom($source, People::create($this->company, 'Jana', '+420731000111')))->data['room_id'];

    ownWordsAnswered($this, $card);
    $job = FollowUpTurns::job();
    FollowUpTurns::run($job, [ReplyTurns::call(CardAnswers::REPLY), ReplyTurns::checkPasses()]);

    expect($job->subjectId)->toBe($target)
        ->and(FollowUpTurns::turns($this->company)[0]->subject_id)->toBe($target)
        ->and(FollowUpTurns::outbound($this->company, $target))->toContain(CardAnswers::REPLY);
});

it('8: žádost o termín a schválení navazující tah nespustí, tlačítko z #810 ano', function () {
    $room = FollowUpTurns::room($this->company);
    $card = CardAnswers::ask($this->company, $room);
    $requested = fn (string $appointment) => Proposals::id(Proposals::send($this->company, Proposals::make('question', ['kind' => 'appointment_request', 'appointment_id' => $appointment, 'version' => 1], $room, turnId: Turns::finished($this->company, AssistantMode::Customer, $room))));

    CardAnswers::answer($this->scene, $requested('0190a0a0-0000-7000-8000-000000000001'), ['option' => 'propose']);
    CardAnswers::answer($this->scene, $requested('0190a0a0-0000-7000-8000-000000000002'), ['text' => OWN_WORDS]);
    FollowUpTurns::assertNoJob();

    CardAnswers::answer($this->scene, $card, ['option' => CardAnswers::PRICE]);
    $job = FollowUpTurns::job();
    $model = FollowUpTurns::run($job, [ReplyTurns::call('Odvoz vás vyjde na 500 Kč.', [['kind' => 'relayed_terms']]), ReplyTurns::checkPasses()]);
    CardAnswers::answer($this->scene, FollowUpTurns::cards($this->company)[0]->id, ['decision' => 'approve']);

    expect(json_decode(Turns::inputsOf(FollowUpTurns::turnPrompt($model)), true)[0]['body'])->toBe(CardAnswers::PRICE)
        ->and(FollowUpTurns::outbound($this->company, $room))->toContain('Odvoz vás vyjde na 500 Kč.')
        ->and(CardAnswers::notices($this->company))->toBe([]);
    Queue::assertPushed(RunFollowUpTurn::class, 1);
});

it('9: jiná firma: odpověď na cizí kartu ani navazující tah se k ní nedostanou', function () {
    $room = FollowUpTurns::room($this->company);
    $card = CardAnswers::ask($this->company, $room);
    $other = Companies::create('Cizí firma');

    expect(fn () => Proposals::answer($other, Proposals::tradesman($other), $card, ['text' => OWN_WORDS]))->toThrow(ModelNotFoundException::class);
    Turns::drainEvents();
    FollowUpTurns::assertNoJob();

    ownWordsAnswered($this, $card);
    $job = FollowUpTurns::job();
    FollowUpTurns::run($job, [ReplyTurns::call(CardAnswers::REPLY), ReplyTurns::checkPasses()]);

    expect($job->companyId)->toBe($this->company->id)
        ->and(FollowUpTurns::turns($other))->toBe([])
        ->and(app(CustomerFollowUp::class)->roomNow($other->id, $card))->toBeNull()
        ->and(FollowUpTurns::turns($this->company))->toHaveCount(1);
});

it('10: řemeslník napíše „nic mu nepiš“: žádná zpráva, žádná karta předání, tah je hotový', function () {
    $room = FollowUpTurns::room($this->company);
    $card = CardAnswers::ask($this->company, $room);
    $before = FollowUpTurns::outbound($this->company, $room);

    ownWordsAnswered($this, $card, OWN_WORDS_SILENT);
    $model = FollowUpTurns::run(FollowUpTurns::job(), [Reply::withToolCall(SkipCustomerReplyTool::NAME, [], id: 'call_skip'), Reply::withText('Tohle se už nezavolá.')]);
    $turn = FollowUpTurns::turns($this->company)[0];

    expect($model->remaining())->toBe(1)
        ->and(FollowUpTurns::outbound($this->company, $room))->toBe($before)
        ->and(Turns::handoffs($this->company))->toBe([])
        ->and(FollowUpTurns::cards($this->company))->toBe([])
        ->and($turn->state)->toBe('done')
        ->and($turn->error)->toBeNull();
});

it('10: mimo navazující tah nástroj neprojde: zákazník bez odpovědi dostane šablonu předání a řemeslník předání', function () {
    $room = FollowUpTurns::room($this->company);
    $model = FakeModel::swap([Reply::withToolCall(SkipCustomerReplyTool::NAME, [], id: 'call_skip'), Reply::withText('Nic mu nepíšu.')]);

    Turns::run($this->company, $room);

    expect($model->prompts()[1]->messages[2])->toEqual(Turns::toolResults(4, new ToolResult('call_skip', SkipCustomerReplyTool::NOT_HERE, true)))
        ->and(Turns::handoffs($this->company))->toHaveCount(1)
        ->and(FollowUpTurns::outbound($this->company, $room))->toHaveCount(1)
        ->and(FollowUpTurns::outbound($this->company, $room)[0])->toEndWith(ReplyTurns::HANDOFF_TEXT);
});
