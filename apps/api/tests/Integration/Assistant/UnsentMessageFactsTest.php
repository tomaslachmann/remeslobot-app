<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Outgoing\TradesmanAnswer\TradesmanWords;
use App\Domain\Assistant\Subjects\Conversation\CardOutcomes;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Events\CueSubject;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CheckedReply;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Tradesman\TradesmanMessages;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Conversation\CustomerReplyCards;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Proposals;

/*
 * Po „ne“ na kartě zprávy zákazníkovi ví Bára dvě věci (#1819, zakladatel 25. 12. 2026): zpráva neodešla a zákazník na
 * odpověď čeká, i odkdy, nebo už ji má. Tah řemeslníka i Hlídač je mají z téže definice (`UnsentMessages`).
 *
 * | Karta | `message.status` | `customer_waiting` |
 * |---|---|---|
 * | odpověď zákazníkovi, řemeslník ji nechce a nic jiného neodešlo | not_sent | true, od zprávy zákazníka |
 * | totéž, Bára mu pak odpověděla | not_sent | false |
 * | totéž, řemeslník mu odepsal sám ještě před „ne“ | not_sent | false |
 * | totéž, Bára mu před „ne“ řekla, že odpověď připravuje | not_sent | true, od zprávy zákazníka |
 * | totéž, po „ne“ odešla jen připomínka, kterou zahájila Bára | not_sent | true, od zprávy zákazníka |
 * | schválená odpověď, která se vrátila, stáhla nebo nedošla | undone, withdrawn, failed | true, od zprávy zákazníka |
 * | odpověď, která odešla nebo odchází | queued | chybí |
 * | zpráva, kterou začal řemeslník | not_sent | chybí: jestli zákazník čeká, z karty se neví |
 *
 * Znění odmítnuté zprávy napsala Bára: kontrola odpovědi ho mezi slovy řemeslníka nemá, model tahu ano.
 *
 * Kartu „Poslat nabídku?“ po ťuknuté slevě má `TradesmanRelayStateTest`.
 */

uses(CleanDatabase::class);

const UNSENT_ASKED = 'Dobrý den, kolik by stála podlaha v obýváku?';
const UNSENT_SINCE = '2026-11-09T10:00:00+01:00';
const UNSENT_REPLY = 'Podlaha vyjde zhruba na 30 tisíc, přesně to řekne řemeslník po zaměření.';

beforeEach(function () {
    Proposals::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    TradesmanTurns::install();
    Outbound::registerTestModules();
    Outbound::at('2026-11-09 10:00');
    Queue::fake();
    $this->scene = Appointments::scene();
    CustomerReplyCards::drain();
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** @return array<string, mixed> výtah karty `$card` pro tah řemeslníka */
function unsentOutcome(Appointments $scene, string $card): array
{
    $proposal = Proposals::load($scene->company, $card);

    return UserContext::run($scene->workerId, fn () => CompanyContext::run($scene->company->id, fn () => app(CardOutcomes::class)->of([$proposal->id => $proposal])[$proposal->id]));
}

/** @return array<string, mixed> táž karta ve složce Hlídače nad místností */
function unsentInDossier(Appointments $scene, string $room, string $card): array
{
    return array_column(Dossiers::of($scene->company, CueSubject::ROOM, $room)['settled_cards'], null, 'id')[$card] ?? [];
}

/** Řemeslník odpověď v 10:20 odmítne. Bára teď zahajovat nesmí, takže neodejde ani šablona „ozve se vám sám“. */
function unsentDeclined(Appointments $scene, string $card): void
{
    Outbound::window($scene->company, []);
    Outbound::at('2026-11-09 10:20');
    expect(Proposals::answer($scene->company, $scene->workerId, $card, ['decision' => 'decline'])->ok())->toBeTrue();
    CustomerReplyCards::drain();
}

/**
 * Bára zákazníkovi odpoví v rozhovoru textem `$text`.
 *
 * @param  array{card: string, room: string, input: string}  $reply
 */
function unsentReplied(Appointments $scene, array $reply, string $text): bool
{
    return app(CustomerOutbox::class)->send($scene->assistant(), $reply['room'], new CheckedReply($text), InitiatedBy::Reply, null, "test:{$text}", $reply['input'])->ok();
}

it('zamítnutá odpověď, po které zákazníkovi nic neodešlo: tah i Hlídač vidí, že čeká a odkdy, dokud mu Bára neodpoví', function () {
    $reply = CustomerReplyCards::raised($this->scene->company, UNSENT_ASKED, UNSENT_REPLY);
    unsentDeclined($this->scene, $reply['card']);
    $facts = ['message' => ['text' => UNSENT_REPLY, 'status' => 'not_sent'], 'customer_waiting' => true, 'customer_waiting_since' => UNSENT_SINCE];

    expect(unsentOutcome($this->scene, $reply['card']))->toMatchArray($facts)
        ->and(unsentInDossier($this->scene, $reply['room'], $reply['card']))->toMatchArray($facts);

    Outbound::at('2026-11-09 10:30');
    expect(unsentReplied($this->scene, $reply, 'Cenu vám řekneme po zaměření.'))->toBeTrue();
    foreach ([unsentOutcome($this->scene, $reply['card']), unsentInDossier($this->scene, $reply['room'], $reply['card'])] as $answered) {
        expect($answered['customer_waiting'])->toBeFalse()
            ->and($answered)->not->toHaveKey('customer_waiting_since');
    }
});

it('řemeslník zákazníkovi odepsal sám a kartu odmítl až potom: zákazník odpověď má, nečeká', function () {
    $reply = CustomerReplyCards::raised($this->scene->company, UNSENT_ASKED, UNSENT_REPLY);
    Outbound::at('2026-11-09 10:10');
    expect(app(TradesmanMessages::class)->write($this->scene->tradesman(), $reply['room'], 'Vyjde to na 28 tisíc.', null, 'test:own')->ok())->toBeTrue();
    unsentDeclined($this->scene, $reply['card']);

    expect(unsentOutcome($this->scene, $reply['card']))->toMatchArray(['message' => ['text' => UNSENT_REPLY, 'status' => 'not_sent'], 'customer_waiting' => false]);
});

it('Bára před „ne“ zákazníkovi řekla, že odpověď připravuje: to odpověď není, čeká dál od svého dotazu', function () {
    $reply = CustomerReplyCards::raised($this->scene->company, UNSENT_ASKED, UNSENT_REPLY);
    Outbound::at('2026-11-09 10:10');
    expect(unsentReplied($this->scene, $reply, 'Odpověď pro vás připravuju.'))->toBeTrue();
    unsentDeclined($this->scene, $reply['card']);

    expect(unsentOutcome($this->scene, $reply['card']))->toMatchArray(['customer_waiting' => true, 'customer_waiting_since' => UNSENT_SINCE]);
});

it('po „ne“ odešla jen připomínka, kterou zahájila Bára: na dotaz neodpovídá, zákazník čeká dál', function () {
    $reply = CustomerReplyCards::raised($this->scene->company, UNSENT_ASKED, UNSENT_REPLY);
    unsentDeclined($this->scene, $reply['card']);
    Outbound::window($this->scene->company, [1 => [['08:00', '18:00']], 2 => [], 3 => [], 4 => [], 5 => [], 6 => [], 7 => []]);
    Outbound::at('2026-11-09 10:30');
    expect(Outbound::send($this->scene->company, $reply['room'], new ReminderTemplate, InitiatedBy::Assistant)->ok())->toBeTrue();

    expect(unsentOutcome($this->scene, $reply['card']))->toMatchArray(['customer_waiting' => true, 'customer_waiting_since' => UNSENT_SINCE]);
});

it('schválená odpověď odchází: o čekání nic; když nakonec neodejde, zákazník čeká jako po „ne“', function (OutboundStatus $status) {
    $reply = CustomerReplyCards::decided($this->scene->company, $this->scene->workerId, UNSENT_ASKED, UNSENT_REPLY);
    $sent = unsentOutcome($this->scene, $reply['card']);
    $message = collect(Outbound::outgoing($this->scene->company, $reply['room']))->sole(fn (RoomMessage $message) => $message->proposal_id === $reply['card']);
    Dossiers::patchMessage($message->id, ['status' => $status->value]);
    $dropped = unsentOutcome($this->scene, $reply['card']);

    expect($sent['message']['status'])->toBe('queued')
        ->and($sent)->not->toHaveKey('customer_waiting')
        ->and($dropped['message']['status'])->toBe($status->value)
        ->and($dropped)->toMatchArray(['customer_waiting' => true, 'customer_waiting_since' => UNSENT_SINCE]);
})->with(OutboundStatus::dropped());

it('zamítnutá zpráva, kterou začal řemeslník: neodešla; jestli zákazník čeká, z karty se neví a fakt chybí', function () {
    $reply = CustomerReplyCards::decided($this->scene->company, $this->scene->workerId, UNSENT_ASKED, UNSENT_REPLY, 'decline', dictatedBy: $this->scene->workerId);

    expect(unsentOutcome($this->scene, $reply['card']))->toMatchArray(['message' => ['text' => UNSENT_REPLY, 'status' => 'not_sent']])
        ->not->toHaveKeys(['customer_waiting'])
        ->and(unsentOutcome($this->scene, $reply['card']))->not->toHaveKey('customer_waiting_since');
});

it('znění odmítnuté zprávy má v tahu po „ne“ model, ale kontrola ho mezi slovy řemeslníka nemá', function () {
    ['room' => $room] = Outbound::customer($this->scene->company);
    // Karta ze skutečného tahu: kurzor vstupů rozhovoru musí ukazovat na jeho zprávu.
    TradesmanTurns::ask($this->scene, 'Napiš Novákovi, na kolik to vyjde.', [Reply::withText('Připravila jsem mu zprávu.')]);
    $asking = collect(Turns::all($this->scene->company))->last()->id;
    Outbound::at('2026-11-09 10:10');
    $command = CustomerReplyCommand::call(InitiatedBy::Tradesman, ['text' => UNSENT_REPLY], null);
    // Karta s nálezem kontroly cituje místo zprávy i ve své větě.
    $card = Proposals::id(Proposals::send($this->scene->company, Proposals::make('approval', ['text' => 'Poslat Novákovi? Nejsem si jistá: „30 tisíc“', 'command' => ['type' => $command->name, 'input' => $command->input]], $room, turnId: $asking)));
    CustomerReplyCards::drain();
    Proposals::answer($this->scene->company, $this->scene->workerId, $card, ['decision' => 'decline']);
    CustomerReplyCards::drain();
    $model = FakeModel::swap([Reply::withText('Dobře, nic mu neposílám.')]);
    TradesmanTurns::run($this->scene);
    $shown = json_decode(Turns::inputsOf($model->prompts()[0]), true, flags: JSON_THROW_ON_ERROR);

    $turn = CompanyContext::run($this->scene->company->id, fn () => TurnRecord::query()->where('subject_type', 'conversation')->orderByDesc('created_at')->orderByDesc('id')->firstOrFail()->turn());
    $inputs = CompanyContext::run($turn->companyId, fn () => app(ConversationTurnSubject::class)->inputs($turn->subjectId, [], $turn->afterInputId, $turn->lastInputId, resume: true));
    $evidence = app(TradesmanWords::class)->of($turn, $inputs);

    expect($shown[0]['outcome']['message'])->toBe(['text' => UNSENT_REPLY, 'status' => 'not_sent'])
        ->and($evidence['tradesman_said'])->toHaveCount(1)
        ->and($evidence['tradesman_said'][0]['outcome'])->toMatchArray(['result' => 'declined', 'message' => ['status' => 'not_sent']])
        ->and($shown[0]['in_reply_to']['question'])->toContain('30 tisíc')
        ->and($evidence['tradesman_said'][0]['in_reply_to'])->not->toHaveKey('question')
        ->and(json_encode($evidence, JSON_UNESCAPED_UNICODE))->not->toContain('30 tisíc');
});
