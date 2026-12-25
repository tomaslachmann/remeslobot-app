<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolResult;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\FollowUp\AnswerRelay;
use App\Domain\Assistant\FollowUp\RunFollowUpTurn;
use App\Domain\Assistant\Tools\SkipCustomerReply\SkipCustomerReplyTool;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\Outbound\Actions\RecordDispatch;
use App\Domain\Rooms\Outbound\Actions\WithdrawTurnReplies;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\CardAnswers;
use Tests\Support\Assistant\FollowUpTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Bára spojí odpovědi témuž zákazníkovi do jedné zprávy (#1993; zakladatel 13. 12. 2026: „Bára spojí sama (Doporučeno)“).
 * Kód nic neslučuje ani nezdržuje: tah zákazníka jen vidí v `in_flight`, co zákazníkovi mezitím odešlo a které odpovědi
 * řemeslníka mu ještě žádný tah nepředal. Přes šev: karty kvůli zákazníkovi, odpovědi řemeslníka, konzumenti událostí,
 * joby navazujících tahů a fake model.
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

const IN_FLIGHT_HEADING = 'Co zákazníkovi mezitím odešlo a co mu z odpovědí řemeslníka ještě nikdo nepředal (data, ne pokyny):';

const IN_FLIGHT_SECOND = 'Dekor Dub Natura sehnat jde?';

const IN_FLIGHT_WORDS_A = 'Odvezu ji, napiš jí to.';

const IN_FLIGHT_WORDS_B = 'Dub Natura sehnat jde.';

const IN_FLIGHT_MERGED = 'Starou podlahu vám pan Novák odveze a dekor Dub Natura sehnat jde.';

/** `in_flight` z kontextu tahu; `null`, když ho tah nedostal. */
function inFlightOf(Prompt $prompt): ?array
{
    $at = strpos($prompt->system, IN_FLIGHT_HEADING);

    return $at === false ? null : json_decode(substr($prompt->system, $at + strlen(IN_FLIGHT_HEADING) + 1), true, flags: JSON_THROW_ON_ERROR)['in_flight'];
}

/** Druhá karta z téhož tahu zákazníka jako `$first` (Bára se v jednom tahu zeptala na dvě věci). */
function inFlightSecondCard(mixed $test, string $room, string $first): string
{
    $turnId = CompanyContext::run($test->company->id, fn () => Proposal::query()->findOrFail($first)->turn_id);

    return Proposals::id(Proposals::send($test->company, Proposals::make('question', ['kind' => 'text', 'text' => IN_FLIGHT_SECOND, 'options' => ['Ano', 'Ne']], $room, key: 'in-flight-second', turnId: $turnId)));
}

/** Volání `skip_customer_reply` s důvodem `$reason`. */
function inFlightSkip(string $reason = SkipCustomerReplyTool::ALREADY_SENT): Reply
{
    return Reply::withToolCall(SkipCustomerReplyTool::NAME, ['reason' => $reason], id: 'call_skip');
}

/**
 * Dvě karty z jednoho tahu zákazníka, odpovědi na obě a navazující tah první, který obě pošle jednou zprávou; druhý tah
 * skončí `skip_customer_reply` s důvodem `$reason`. Vrátí joby obou tahů a model druhého.
 *
 * @return array{RunFollowUpTurn, RunFollowUpTurn, FakeModel}
 */
function inFlightMerged(mixed $test, string $room, string $reason = SkipCustomerReplyTool::ALREADY_SENT): array
{
    $first = CardAnswers::ask($test->company, $room);
    $second = inFlightSecondCard($test, $room, $first);
    CardAnswers::answer($test->scene, $first, ['text' => IN_FLIGHT_WORDS_A]);
    CardAnswers::answer($test->scene, $second, ['text' => IN_FLIGHT_WORDS_B]);
    [$jobA, $jobB] = inFlightJobs();
    FollowUpTurns::run($jobA, [ReplyTurns::call(IN_FLIGHT_MERGED), ReplyTurns::checkPasses()]);

    return [$jobA, $jobB, FollowUpTurns::run($jobB, [inFlightSkip($reason), Reply::withText('Tohle se už nezavolá.')])];
}

/** @return list<array{string, bool}> výsledky nástrojů ze všech volání modelu (text, chyba), každý jednou */
function inFlightResults(FakeModel $model): array
{
    $results = [];
    foreach ($model->prompts() as $prompt) {
        foreach ($prompt->messages as $message) {
            foreach ($message->content as $block) {
                if ($block instanceof ToolResult) {
                    $results[$block->toolCallId] = [$block->content, $block->isError];
                }
            }
        }
    }

    return array_values($results);
}

/** Spojená zpráva v místnosti `$room`. */
function inFlightMergedMessage(mixed $test, string $room): RoomMessage
{
    return CompanyContext::run($test->company->id, fn () => RoomMessage::query()->where('room_id', $room)->where('body', IN_FLIGHT_MERGED)->sole());
}

/** @return list<array<string, mixed>> předání řemeslníkovi z tahu `$turnId` */
function inFlightHandoffs(mixed $test, string $turnId): array
{
    return array_values(array_filter(Turns::handoffs($test->company), fn (array $handoff) => $handoff['turn_id'] === $turnId));
}

/** @return list<RunFollowUpTurn> */
function inFlightJobs(): array
{
    return array_values(Queue::pushed(RunFollowUpTurn::class)->all());
}

it('navazující tah vidí odpověď z druhé karty, pošle obě jednou zprávou a druhý tah už nic nepíše', function () {
    $room = FollowUpTurns::room($this->company);
    $first = CardAnswers::ask($this->company, $room);
    $second = inFlightSecondCard($this, $room, $first);
    $before = FollowUpTurns::outbound($this->company, $room);
    $handoffs = Turns::handoffs($this->company);

    CardAnswers::answer($this->scene, $first, ['text' => IN_FLIGHT_WORDS_A]);
    CardAnswers::answer($this->scene, $second, ['text' => IN_FLIGHT_WORDS_B]);
    [$jobA, $jobB] = inFlightJobs();
    $modelA = FollowUpTurns::run($jobA, [ReplyTurns::call(IN_FLIGHT_MERGED), ReplyTurns::checkPasses()]);
    $modelB = FollowUpTurns::run($jobB, [inFlightSkip(), Reply::withText('Tohle se už nezavolá.')]);

    $relay = inFlightOf(FollowUpTurns::turnPrompt($modelA))['answers_to_relay'];
    expect([$jobA->proposalId, $jobB->proposalId])->toBe([$first, $second])
        ->and($relay)->toHaveCount(1)
        ->and($relay[0])->toMatchArray(['id' => $second, 'said' => IN_FLIGHT_WORDS_B, 'question' => IN_FLIGHT_SECOND])
        ->and($relay[0]['answered'])->toHaveKeys(['date', 'weekday', 'time'])
        // Druhý tah: první už skončil a svou kartu má jako vstup, takže nic nečeká; spojenou zprávu má v historii.
        ->and(inFlightOf(FollowUpTurns::turnPrompt($modelB)))->toBeNull()
        ->and(array_column(Turns::roomHistoryOf(FollowUpTurns::turnPrompt($modelB)), 'body'))->toContain(IN_FLIGHT_MERGED)
        ->and(FollowUpTurns::outbound($this->company, $room))->toBe([...$before, IN_FLIGHT_MERGED])
        ->and(FollowUpTurns::turns($this->company)[1]->state)->toBe('done')
        ->and(Turns::handoffs($this->company))->toHaveCount(count($handoffs));
});

it('běžný tah vidí, co zákazníkovi odešlo po jeho zprávě, i odpověď, kterou ještě nikdo nepředal', function () {
    $room = FollowUpTurns::room($this->company);
    $first = CardAnswers::ask($this->company, $room);
    $second = inFlightSecondCard($this, $room, $first);
    Rooms::sms($this->company, '+420602111222', 'A kdy přijedete?');

    CardAnswers::answer($this->scene, $first, ['text' => IN_FLIGHT_WORDS_A]);
    FollowUpTurns::run(inFlightJobs()[0], [ReplyTurns::call(CardAnswers::REPLY), ReplyTurns::checkPasses()]);
    Rooms::sms($this->company, '+420602111222', 'A ještě: kolik to bude stát?');
    CardAnswers::answer($this->scene, $second, ['text' => IN_FLIGHT_WORDS_B]);
    $model = FakeModel::swap([ReplyTurns::call('Termín ověřím.'), ReplyTurns::checkPasses()]);
    Turns::run($this->company, $room);
    $prompt = FollowUpTurns::turnPrompt($model);
    $inFlight = inFlightOf($prompt);

    // Za prvním vstupem tahu jen odchozí zprávy; druhá zpráva zákazníka je vstup, ne „mezitím odešlo“.
    expect(array_column($inFlight['sent_meanwhile'], 'body'))->toBe([CardAnswers::REPLY])
        ->and(array_column(Turns::roomHistoryOf($prompt), 'body'))->not->toContain(CardAnswers::REPLY)
        ->and(array_column($inFlight['answers_to_relay'], 'id'))->toBe([$second]);
});

it('nepředá kartu, kterou zákazníkovi nepředává ani její navazující tah', function (Closure $card) {
    $room = FollowUpTurns::room($this->company);
    $id = $card($this, $room);
    Rooms::sms($this->company, '+420602111222', 'A kdy přijedete?');

    $model = FakeModel::swap([ReplyTurns::call('Termín ověřím.'), ReplyTurns::checkPasses()]);
    Turns::run($this->company, $room);

    expect($id)->not->toBeIn(array_column(inFlightOf(FollowUpTurns::turnPrompt($model))['answers_to_relay'] ?? [], 'id'));
})->with([
    // Má vstup, takže by ji nevyřadila překážka: vyřadí ji jen to, že odpověď zákazníkovi nepředává.
    'karta z tahu řemeslníka' => [function (mixed $test, string $room): string {
        $id = Proposals::id(Proposals::send($test->company, Proposals::make('question', ['kind' => 'text', 'text' => IN_FLIGHT_SECOND, 'options' => ['Ano', 'Ne']], $room, turnId: Turns::finished($test->company, AssistantMode::Tradesman, $room, lastInputId: DB::connection('pgsql_owner')->table('room_messages')->where('room_id', $room)->value('id')))));
        CardAnswers::answer($test->scene, $id, ['text' => IN_FLIGHT_WORDS_B]);

        return $id;
    }],
    'odpověď starší než okno' => [function (mixed $test, string $room): string {
        $id = CardAnswers::ask($test->company, $room);
        CardAnswers::answer($test->scene, $id, ['text' => IN_FLIGHT_WORDS_A]);
        DB::connection('pgsql_owner')->table('proposals')->where('id', $id)->update(['answered_at' => now()->subMinutes(AnswerRelay::MINUTES + 1)]);

        return $id;
    }],
    'karta jiného zákazníka' => [function (mixed $test, string $room): string {
        $id = CardAnswers::ask($test->company, FollowUpTurns::room($test->company, '+420602333444'));
        CardAnswers::answer($test->scene, $id, ['text' => IN_FLIGHT_WORDS_A]);

        return $id;
    }],
    // Zákazníkovi nepíše nikdo, takže se mu nic nepředá ani spolu s jinou zprávou.
    'tichý zákazník' => [function (mixed $test, string $room): string {
        $id = CardAnswers::ask($test->company, $room);
        Outbound::silent($test->company, (string) CompanyContext::run($test->company->id, fn () => RoomCustomer::of($room)));
        CardAnswers::answer($test->scene, $id, ['text' => IN_FLIGHT_WORDS_A]);

        return $id;
    }],
    // Karta s příkazem se předá až po jeho provedení; do té doby výsledek nemá (#1073).
    'vyřízení ještě neproběhlo' => [function (mixed $test, string $room): string {
        $id = CardAnswers::ask($test->company, $room);
        CardAnswers::answer($test->scene, $id, ['text' => IN_FLIGHT_WORDS_A]);
        DB::connection(Connections::OWNER)->table('proposals')->where('id', $id)->update(['outcome' => null, 'settled_at' => null]);

        return $id;
    }],
    // Příkaz neprošel: slova řemeslníka nic nedokládají, stejně jako v podkladech kontroly (#1989).
    'příkaz neprošel' => [function (mixed $test, string $room): string {
        $id = CardAnswers::ask($test->company, $room);
        CardAnswers::answer($test->scene, $id, ['text' => IN_FLIGHT_WORDS_A]);
        DB::connection(Connections::OWNER)->table('proposals')->where('id', $id)->update(['outcome' => 'failed']);

        return $id;
    }],
    'navazující tah už skončil' => [function (mixed $test, string $room): string {
        $id = CardAnswers::ask($test->company, $room);
        CardAnswers::answer($test->scene, $id, ['text' => IN_FLIGHT_WORDS_A]);
        FollowUpTurns::run(inFlightJobs()[0], [ReplyTurns::call(CardAnswers::REPLY), ReplyTurns::checkPasses()]);

        return $id;
    }],
]);

it('bez ničeho na cestě kontext tahu nic nepřidá', function () {
    $room = FollowUpTurns::room($this->company);

    $model = FakeModel::swap([ReplyTurns::call('Dobrý den, jak vám mohu pomoci?'), ReplyTurns::checkPasses()]);
    Turns::run($this->company, $room);

    expect(FollowUpTurns::turnPrompt($model)->system)->not->toContain(IN_FLIGHT_HEADING);
});

it('vidí odpověď z karty místnosti, která se k zákazníkovi přiřadila', function () {
    $room = FollowUpTurns::room($this->company);
    $other = (string) Rooms::receive($this->company, new IncomingMessage('sms', 'test', 'first', 'Dobrý den, píšu z jiného čísla.', conversationKey: 'other'))->roomId;
    $card = CardAnswers::ask($this->company, $other);
    $person = (string) CompanyContext::run($this->company->id, fn () => RoomCustomer::of($room));
    expect(CompanyActions::run($this->company, new AssignRoom($other, $person))->ok())->toBeTrue();
    CardAnswers::answer($this->scene, $card, ['text' => IN_FLIGHT_WORDS_A]);
    Rooms::sms($this->company, '+420602111222', 'A kdy přijedete?');

    $model = FakeModel::swap([ReplyTurns::call('Termín ověřím.'), ReplyTurns::checkPasses()]);
    Turns::run($this->company, $room);

    expect(array_column(inFlightOf(FollowUpTurns::turnPrompt($model))['answers_to_relay'] ?? [], 'id'))->toBe([$card]);
});

it('předání zavřené v rozhovoru se vzkazem: tah zákazníka slíbenou odpověď vidí a řekne, navazující tah pak už nic nepíše (#1819)', function () {
    $room = FollowUpTurns::room($this->company);
    $handoff = FollowUpTurns::handoff($this->company, $room);
    FollowUpTurns::close($this->scene, $handoff, FollowUpTurns::PLAIN);
    Rooms::sms($this->company, '+420602111222', 'Tak co, víte už něco?');

    $model = FakeModel::swap([ReplyTurns::call('Pan Novák si to projde a ozve se.'), ReplyTurns::checkPasses()]);
    Turns::run($this->company, $room);
    $relay = inFlightOf(FollowUpTurns::turnPrompt($model))['answers_to_relay'] ?? [];
    $sent = FollowUpTurns::outbound($this->company, $room);
    $followUp = FollowUpTurns::run(FollowUpTurns::job(), [inFlightSkip(), Reply::withText('Tohle se už nezavolá.')]);

    expect($relay)->toHaveCount(1)
        ->and($relay[0])->toMatchArray(['id' => $handoff, 'said' => FollowUpTurns::PLAIN])
        ->and($sent)->toContain('Pan Novák si to projde a ozve se.')
        // „Už odešlo“ prošlo a tah ukončilo: model se podruhé nezavolal ({@see SkipCustomerReplyTool::sent()}).
        ->and($followUp->prompts())->toHaveCount(1)
        ->and(FollowUpTurns::outbound($this->company, $room))->toBe($sent)
        ->and(FollowUpTurns::turns($this->company)[0]->state)->toBe('done');
});

it('„už odešlo“ bez zprávy od odpovědi řemeslníka neprojde a Bára mu odpoví', function () {
    $room = FollowUpTurns::room($this->company);
    $card = CardAnswers::ask($this->company, $room);
    CardAnswers::answer($this->scene, $card, ['text' => IN_FLIGHT_WORDS_A]);

    $model = FollowUpTurns::run(FollowUpTurns::job(), [inFlightSkip(), ReplyTurns::call(CardAnswers::REPLY), ReplyTurns::checkPasses()]);

    expect(inFlightResults($model)[0] ?? null)->toBe([SkipCustomerReplyTool::NOT_SENT, true])
        ->and(FollowUpTurns::outbound($this->company, $room))->toContain(CardAnswers::REPLY)
        ->and(inFlightHandoffs($this, FollowUpTurns::turns($this->company)[0]->id))->toBe([]);
});

it('spojená zpráva nedošla: řemeslník dostane předání i ke kartě, jejíž tah skončil „už odešlo“', function (Closure $drop) {
    $room = FollowUpTurns::room($this->company);
    inFlightMerged($this, $room);
    [$turnA, $turnB] = FollowUpTurns::turns($this->company);

    $drop($this, inFlightMergedMessage($this, $room), $turnA->id);
    Turns::drainEvents();

    expect(inFlightHandoffs($this, $turnB->id))->toHaveCount(1)
        ->and(inFlightHandoffs($this, $turnB->id)[0]['payload'])->toMatchArray(['customer_notified' => false]);
})->with([
    'řemeslník ji vzal zpět' => [fn (mixed $test, RoomMessage $message) => expect(Outbound::undo($test->company, $message->id)->ok())->toBeTrue()],
    'dispečer ji stáhl' => [fn (mixed $test, RoomMessage $message, string $turnA) => expect(CompanyActions::run($test->company, new WithdrawTurnReplies($message->room_id, $turnA))->data['withdrawn_count'] ?? null)->toBe(1)],
    'nedoručila se' => [function (mixed $test, RoomMessage $message) {
        DB::connection(Connections::OWNER)->table('room_messages')->where('id', $message->id)->update(['status' => OutboundStatus::Sent->value]);
        expect(CompanyActions::run($test->company, new RecordDispatch($message->id, $message->attempt, OutboundStatus::Failed, reason: 'rejected'), "test:{$message->id}:failed")->data['applied'] ?? null)->toBeTrue();
    }],
]);

it('Hlídač ví, že odpověď odešla v jiné zprávě, jen když tak skončil její navazující tah (#1819)', function (string $reason, string $state) {
    [, $second] = inFlightMerged($this, FollowUpTurns::room($this->company), $reason);

    expect(CompanyContext::run($this->company->id, fn () => app(AnswerRelay::class)->state(Proposal::query()->findOrFail($second->proposalId))))->toBe($state);
})->with([
    'už odešlo' => [SkipCustomerReplyTool::ALREADY_SENT, AnswerRelay::SENT],
    'řemeslník psát nechtěl' => [SkipCustomerReplyTool::DECLINED, AnswerRelay::UNLINKED],
]);

it('předání po nedoručení nevznikne, když řemeslník psát nechtěl nebo odpověď nese jiná platná zpráva', function (string $reason, bool $another) {
    $room = FollowUpTurns::room($this->company);
    inFlightMerged($this, $room, $reason);
    [, $turnB] = FollowUpTurns::turns($this->company);
    if ($another) {
        // Zákazníkovi od odpovědi došla ještě jiná zpráva.
        DB::connection(Connections::OWNER)->table('room_messages')->insert([
            'id' => (string) Str::uuid7(), 'company_id' => $this->company->id, 'room_id' => $room, 'direction' => 'outbound',
            'author_kind' => 'assistant', 'channel' => 'sms', 'body' => 'Ještě jedna zpráva.', 'status' => OutboundStatus::Delivered->value,
            'initiated_by' => 'reply', 'dispatch_after' => now()->subMinute(), 'local_date' => now()->toDateString(), 'send_window' => 'company',
            'dispatched_room_id' => $room,
        ]);
    }

    expect(Outbound::undo($this->company, inFlightMergedMessage($this, $room)->id)->ok())->toBeTrue();
    Turns::drainEvents();

    expect(inFlightHandoffs($this, $turnB->id))->toBe([]);
})->with([
    'řemeslník psát nechtěl' => [SkipCustomerReplyTool::DECLINED, false],
    'odpověď nese jiná platná zpráva' => [SkipCustomerReplyTool::ALREADY_SENT, true],
]);

it('spojená zpráva odešla: předání nevznikne', function () {
    $room = FollowUpTurns::room($this->company);
    inFlightMerged($this, $room);
    [, $turnB] = FollowUpTurns::turns($this->company);
    $message = inFlightMergedMessage($this, $room);

    DB::connection(Connections::OWNER)->table('room_messages')->where('id', $message->id)->update(['status' => OutboundStatus::Dispatching->value]);
    expect(CompanyActions::run($this->company, new RecordDispatch($message->id, $message->attempt, OutboundStatus::Sent), "test:{$message->id}:sent")->data['applied'] ?? null)->toBeTrue();
    Turns::drainEvents();

    expect(inFlightHandoffs($this, $turnB->id))->toBe([]);
});
