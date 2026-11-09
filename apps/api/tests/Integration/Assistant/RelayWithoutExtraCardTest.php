<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Company\Company;
use App\Domain\Events\EventConsumers;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\FollowUpTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;

/*
 * Odpověď řemeslníka dojde zákazníkovi bez karty navíc (#830, tabulka testů v ticketu; zakladatel
 * 9. 11. 2026: „Bára to předá sama (Recommended)“). Přes šev tahu s fake modelem: navazující tah
 * po zavření předání a první tah zákazníka.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    TradesmanTurns::install();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->scene = Appointments::scene();
    app(EventConsumers::class)->run();
});

const RELAY_ADVICE = 'Řemeslník už odpověděl';

const RELAY_ANSWER = 'Ano, suť vám odveze.';

function relayHandoff(): array
{
    return ['kind' => 'handoff', 'topic_kind' => 'other', 'requested_discount_bp' => null];
}

/** Řemeslník odpověděl na předání větou `$said`; vrátí místnost, navazující tah čeká ve frontě. */
function relayAnswered(Appointments $scene, string $said = FollowUpTurns::PLAIN): string
{
    $room = FollowUpTurns::room($scene->company);
    FollowUpTurns::close($scene, FollowUpTurns::handoff($scene->company, $room), $said);

    return $room;
}

function relayQuestions(Company $company): int
{
    return CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', 'question')->count());
}

function relayAsk(): Reply
{
    return Reply::withToolCall(AskTradesmanTool::NAME, ['question' => 'Můžu nabídnout čtvrtek?'], id: 'call_ask');
}

it('1: odpověď bez ceny s prázdnými tvrzeními odejde zákazníkovi a karta nevznikne', function () {
    $company = $this->scene->company;
    $room = relayAnswered($this->scene);

    FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call(RELAY_ANSWER), ReplyTurns::checkPasses()]);

    expect(FollowUpTurns::outbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT, RELAY_ANSWER])
        ->and(FollowUpTurns::cards($company))->toBe([])
        ->and(Turns::handoffs($company))->toHaveCount(1);
});

it('2: tvrzení relayed_terms jde dál na kartu ke schválení', function () {
    $company = $this->scene->company;
    $room = relayAnswered($this->scene, FollowUpTurns::DISCOUNT);

    FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call('Slevu dostanete.', [['kind' => 'relayed_terms']]), ReplyTurns::checkPasses()]);

    expect(FollowUpTurns::cards($company))->toHaveCount(1)
        ->and(json_decode(FollowUpTurns::cards($company)[0]->payload, true)['command']['input']['reply']['text'])->toBe('Slevu dostanete.')
        ->and(FollowUpTurns::outbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT, ReplyTurns::PENDING_TEXT]);
});

it('3: tvrzení handoff se neprovede, Bára dostane důvod a zákazníkovi nic nepřijde', function () {
    $company = $this->scene->company;
    $room = relayAnswered($this->scene);

    $model = FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call('Předám mu to.', [relayHandoff()]), Reply::withText('Nemám co dodat.')]);

    expect(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(ReplyTurns::results($model)[0][0])->toContain(RELAY_ADVICE)
        ->and(ReplyTurns::checkCalls($model))->toBe([])
        ->and(FollowUpTurns::outbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(FollowUpTurns::cards($company))->toBe([]);
});

it('3: na další pokus odejde jen to, co Bára napsala, bez šablony a bez nové otázky', function () {
    $company = $this->scene->company;
    $room = relayAnswered($this->scene);

    $model = FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call('Předám mu to.', [relayHandoff()]), ReplyTurns::call(RELAY_ANSWER, id: 'call_retry'), ReplyTurns::checkPasses()]);

    expect(FollowUpTurns::outbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT, RELAY_ANSWER])
        ->and(ReplyTurns::results($model)[0][0])->toContain(RELAY_ADVICE)
        ->and(Turns::handoffs($company))->toHaveCount(1)
        ->and($model->remaining())->toBe(0);
});

it('3: handoff vedle relayed_terms nezaloží kartu ani otázku a Bára dostane důvod', function () {
    $company = $this->scene->company;
    $room = relayAnswered($this->scene, FollowUpTurns::DISCOUNT);

    $model = FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call('Slevu dostanete, {claim:2}.', [['kind' => 'relayed_terms'], relayHandoff()]), Reply::withText('Nemám co dodat.')]);

    expect(ReplyTurns::results($model)[0][0])->toContain(RELAY_ADVICE)
        ->and(FollowUpTurns::cards($company))->toBe([])
        ->and(FollowUpTurns::outbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT]);
});

it('4: handoff dvakrát: pokusy dojdou, řemeslník se dozví a druhá šablona nepřijde', function () {
    $company = $this->scene->company;
    $room = relayAnswered($this->scene);

    $model = FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call('Předám mu to.', [relayHandoff()]), ReplyTurns::call('Předám mu to.', [relayHandoff()], 'call_retry')]);

    expect(ReplyTurns::results($model)[0][0])->toContain(RELAY_ADVICE)
        ->and(FollowUpTurns::outbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(Turns::handoffs($company))->toHaveCount(2)
        ->and(Turns::handoffs($company)[1]['payload']['customer_notified'])->toBeFalse()
        ->and($model->remaining())->toBe(0);
});

it('5: po ask_tradesman tvrzení handoff druhou kartu nezaloží a zákazník dostane šablonu jednou', function () {
    $company = $this->scene->company;
    $room = FollowUpTurns::room($company);
    $model = FakeModel::swap([relayAsk(), ReplyTurns::call('Zeptám se.', [relayHandoff()]), Reply::withText('Tohle se už nezavolá.')]);

    Turns::run($company, $room);

    expect(relayQuestions($company))->toBe(1)
        ->and(Turns::handoffs($company))->toBe([])
        ->and(FollowUpTurns::outbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and($model->remaining())->toBe(1);
});

it('5: po ask_tradesman ani handoff vedle jiného tvrzení druhou kartu nezaloží', function () {
    $company = $this->scene->company;
    $room = FollowUpTurns::room($company);
    FakeModel::swap([relayAsk(), ReplyTurns::call('Kde se bude pracovat? A {claim:2}.', [['kind' => 'info', 'topic_id' => 'work_intake'], relayHandoff()]), ReplyTurns::checkPasses()]);

    Turns::run($company, $room);

    expect(relayQuestions($company))->toBe(1)
        ->and(Turns::handoffs($company))->toBe([])
        ->and(FollowUpTurns::outbound($company, $room))->toBe(['Kde se bude pracovat? A na to se zeptám řemeslníka.']);
});

it('6: samotný handoff v prvním tahu založí kartu předání jako dnes', function () {
    $company = $this->scene->company;
    $room = FollowUpTurns::room($company);
    FakeModel::swap([ReplyTurns::call('Zeptám se.', [relayHandoff()]), Reply::withText('Tohle se už nezavolá.')]);

    Turns::run($company, $room);

    expect(relayQuestions($company))->toBe(1)
        ->and(Turns::handoffs($company))->toHaveCount(1)
        ->and(Turns::handoffs($company)[0]['payload'])->toMatchArray(['topic_kind' => 'other', 'customer_notified' => true])
        ->and(FollowUpTurns::outbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT]);
});

it('7: slib bez opory ve slovech řemeslníka kontrola zastaví jako dnes', function () {
    $company = $this->scene->company;
    $room = relayAnswered($this->scene);

    $model = FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call('Odvezu vám i staré topení.'), ReplyTurns::checkFinds('i staré topení'), Reply::withText('Nemám co dodat.')]);

    expect(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(ReplyTurns::results($model)[0][0])->toContain('i staré topení')
        ->and(ReplyTurns::results($model)[0][0])->not->toContain(ReplyCustomerTool::SENT)
        ->and(FollowUpTurns::outbound($company, $room))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(FollowUpTurns::cards($company))->toBe([]);
});
