<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\Modes\Tradesman\Writing\TradesmanSaid;
use App\Domain\Assistant\Modes\Tradesman\Writing\TradesmanWriting;
use App\Domain\Assistant\Outgoing\InstructedMessage\InstructedMessageChannel;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\DraftCustomerMessage\DraftCustomerMessageTool;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Events\EventConsumers;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Conversations;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;
use Tests\Support\Rules;

/*
 * Slova řemeslníka jako opora zprávy zákazníkovi z rozhovoru s ním (#1997 díl 2c): `write_customer` odkáže polem
 * `tradesman_said` na jeho zprávy z tohoto tahu a kontrola zahajované zprávy je dostane jako podklad `tradesman_said`
 * ({@see TradesmanSaid}). Kód text nečte (ADR 0041), ověří jen, že ID je jeho zpráva z tohoto tahu. Slepý falešný model:
 * ID smí poslat jen to, které viděl v promptu, jinak to test říká výslovně.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „napiš jí, že přijdu zítra v osm“, zpráva odkáže na jeho zprávu tohoto tahu | kontrola dostane jeho slova i čas, zpráva odejde |
 * | kontrola najde údaj, který v jeho slovech není | nic neodejde, výsledek vede na kartu se zněním |
 * | odkaz na jeho zprávu z dřívějšího tahu | nic neodejde, kontrola neběží, výsledek vede na kartu |
 * | odkaz na zprávu cizího rozhovoru, kolegy, Báry nebo podvržené ID | dopadne stejně jako starý vstup |
 * | ťukl „Ano“ na otázku Báry, zpráva odkáže na výsledek karty | kontrola dostane jeho odpověď i otázku |
 * | doptání bez odkazu | kontrola podklad `tradesman_said` nedostane |
 */

uses(CleanDatabase::class);

const WCS_SAID = 'Napiš Novákové, že přijdu zítra v osm.';

const WCS_TEXT = 'Dobrý den, paní Nováková, pan Hájek k vám přijde zítra, v úterý 10. 11. v 8:00.';

beforeEach(function () {
    TradesmanTurns::install();
    Outbound::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake([RunAssistantTurn::class, FillAccountGender::class, FillAccountNameForms::class]);
    Outbound::at('2026-11-09 10:00');
    $this->scene = Appointments::scene();
    Rules::messagesDefault($this->scene->company);
    // Nováková napsala SMS a jednu zahájenou zprávu už dostala: představení má za sebou.
    People::create($this->scene->company, 'Jana Nováková', '+420777555444');
    $this->room = (string) Rooms::sms($this->scene->company, '+420777555444', 'Dobrý den, kdy se můžete podívat?')->roomId;
    Outbound::send($this->scene->company, $this->room, new ReminderTemplate, InitiatedBy::Assistant);
    Outbound::dispatch('2026-11-09 10:05');
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/**
 * Volání `write_customer` Novákové na pokyn řemeslníka; `$said` dává ID až v čase volání, kdy jeho zpráva je.
 *
 * @param  Closure(): list<string>|null  $said
 * @return Closure(Prompt): Reply
 */
function wcsWrite(?Closure $said, string $text = WCS_TEXT, string $id = 'call_write'): Closure
{
    return fn (Prompt $prompt): Reply => Reply::withToolCall(WriteCustomerTool::NAME, [
        'name' => 'Jana Nováková', 'text' => $text, 'topic' => 'appointments', 'on_instruction' => true,
        ...($said === null ? [] : [TradesmanWriting::SAID => $said()]),
    ], id: $id);
}

/** Podklady kontrolních volání zahajované zprávy, každé volání zvlášť. @return list<list<array<string, mixed>>> */
function wcsFacts(FakeModel $model): array
{
    $checks = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === InitiatedMessageCheck::NAME));

    return array_map(fn (Prompt $check): array => ReplyTurns::checkInput($check)['facts'], $checks);
}

/** Podklady `tradesman_said` jednoho kontrolního volání. @param list<array<string, mixed>> $facts @return list<array<string, mixed>> */
function wcsSaid(array $facts): array
{
    return array_values(array_filter($facts, fn (array $fact) => $fact['kind'] === ClaimCheck::TRADESMAN_SAID));
}

/** Zprávy Báry Novákové na pokyn řemeslníka. @return list<RoomMessage> */
function wcsSent(Appointments $scene, string $room): array
{
    return array_values(array_filter(Outbound::outgoing($scene->company, $room), fn (RoomMessage $message) => $message->initiated_by === InitiatedBy::Tradesman));
}

it('„napiš jí, že přijdu zítra v osm“: kontrola dostane jeho slova i čas a zpráva odejde', function () {
    $model = TradesmanTurns::ask($this->scene, WCS_SAID, [
        wcsWrite(fn () => [TradesmanTurns::lastSaid($this->scene)]), ReplyTurns::checkPasses(), Reply::withText('Napsala jsem jí, že přijdeš zítra v osm.'),
    ]);
    $said = wcsSaid(wcsFacts($model)[0]);

    expect(ReplyTurns::results($model))->toBe([[TradesmanWriting::SENT, false]])
        ->and($said)->toHaveCount(1)
        ->and($said[0]['content']['said'])->toBe(WCS_SAID)
        ->and($said[0]['content']['at'])->toMatchArray(['date' => '2026-11-09', 'time' => '10:05'])->toHaveKey('weekday')
        ->and(wcsSent($this->scene, $this->room))->toHaveCount(1)
        ->and(wcsSent($this->scene, $this->room)[0]->body)->toBe(WCS_TEXT);
});

it('údaj, který v jeho slovech není: kontrola ho najde, nic neodejde a výsledek vede na kartu se zněním', function () {
    $model = TradesmanTurns::ask($this->scene, WCS_SAID, [
        wcsWrite(fn () => [TradesmanTurns::lastSaid($this->scene)], 'Dobrý den, pan Hájek přijde zítra, v úterý 10. 11. v 8:00, práce bude stát 5 000 Kč.'),
        ReplyTurns::checkFinds('5 000 Kč'), Reply::withText('Cenu jsi neřekl, dám ti to na kartu.'),
    ]);
    [[$result, $error]] = ReplyTurns::results($model);

    expect($error)->toBeTrue()
        ->and($result)->toStartWith(WriteCustomerTool::UNSENT)->toContain(InstructedMessageChannel::INSTEAD)->toContain(DraftCustomerMessageTool::NAME)
        ->and(wcsSaid(wcsFacts($model)[0]))->toHaveCount(1)
        ->and(wcsSent($this->scene, $this->room))->toBe([]);
});

it('jeho zpráva z dřívějšího tahu oporou není: nic neodejde, kontrola neběží a výsledek vede na kartu', function () {
    TradesmanTurns::ask($this->scene, 'Novákové přijdu zítra v osm.', [Reply::withText('Dobře.')]);
    $older = TradesmanTurns::lastSaid($this->scene);
    BlindFake::knows($older, 'jeho zpráva z dřívějšího tahu: test hlídá, že oporou zprávy zákazníkovi není');

    $model = TradesmanTurns::ask($this->scene, 'Napiš jí to.', [wcsWrite(fn () => [TradesmanTurns::lastSaid($this->scene), $older]), Reply::withText('Dám ti to na kartu.')]);

    expect(ReplyTurns::results($model))->toBe([[sprintf(TradesmanSaid::NOT_IN_TURN, 2), true]])
        ->and(TradesmanSaid::NOT_IN_TURN)->toContain(DraftCustomerMessageTool::NAME)
        ->and(wcsFacts($model))->toBe([])
        ->and(wcsSent($this->scene, $this->room))->toBe([]);
});

it('zpráva cizího rozhovoru, kolegy, Báry ani podvržené ID oporou nejsou a dopadnou stejně', function (Closure $entryOf) {
    $id = $entryOf($this->scene);
    BlindFake::knows($id, 'schválně cizí nebo podvržené ID zprávy: test hlídá, že opora neprojde');

    $model = TradesmanTurns::ask($this->scene, WCS_SAID, [wcsWrite(fn () => [$id]), Reply::withText('Dám ti to na kartu.')]);

    expect(ReplyTurns::results($model))->toBe([[sprintf(TradesmanSaid::NOT_IN_TURN, 1), true]])
        ->and(wcsFacts($model))->toBe([])
        ->and(wcsSent($this->scene, $this->room))->toBe([]);
})->with([
    'zpráva řemeslníka jiné firmy' => [function (): string {
        $other = Appointments::scene(Companies::create('Novák instalace'), '602333444');
        $id = (string) Str::uuid7();
        Conversations::append($other->tradesman(), $other->workerId, 'text_user', ['text' => WCS_SAID], entryId: $id);

        return $id;
    }],
    'zpráva kolegy z téže firmy' => [function (Appointments $scene): string {
        $colleague = Companies::user();
        Companies::addMember($scene->company, $colleague);
        $id = (string) Str::uuid7();
        Conversations::append(Actor::tradesman($scene->company->id, $colleague->id), $colleague->id, 'text_user', ['text' => WCS_SAID], entryId: $id);

        return $id;
    }],
    'odpověď Báry v jeho rozhovoru' => [function (Appointments $scene): string {
        $id = (string) Str::uuid7();
        Conversations::append(Actor::system($scene->company->id), $scene->workerId, 'text_assistant', ['text' => 'Přijdeš zítra v osm.'], entryId: $id);

        return $id;
    }],
    'ID, které neexistuje' => [fn (): string => (string) Str::uuid7()],
]);

it('doptání bez odkazu: kontrola podklad tradesman_said nedostane a zpráva odejde jako dřív', function () {
    $ask = 'Dobrý den, paní Nováková, pošlete nám prosím fotky koupelny.';
    $model = TradesmanTurns::ask($this->scene, 'Ozvi se Novákové, ať pošle fotky koupelny.', [
        wcsWrite(null, $ask), ReplyTurns::checkPasses(), Reply::withText('Napsala jsem jí, ať pošle fotky.'),
    ]);

    expect(ReplyTurns::results($model))->toBe([[TradesmanWriting::SENT, false]])
        ->and(wcsSaid(wcsFacts($model)[0]))->toBe([])
        ->and(wcsSent($this->scene, $this->room))->toHaveCount(1);
});

it('ťukl „Ano“ na otázku Báry: kontrola dostane jeho odpověď i otázku, takže „Ano“ něco znamená', function () {
    $question = 'Mám Novákové napsat, že přijdeš zítra v osm?';
    $drain = function (): void {
        do {
            $processed = app(EventConsumers::class)->run();
        } while ($processed > 0);
    };
    $proposal = Proposals::id(Proposals::raise($this->scene->company, 'question', ['kind' => 'text', 'text' => $question, 'options' => ['Ano', 'Ne']], $this->scene->workerId, subjectType: 'conversation'));
    $drain();
    Proposals::answer($this->scene->company, $this->scene->workerId, $proposal, ['option' => 'Ano']);
    $drain();

    $model = FakeModel::swap([wcsWrite(fn () => [TradesmanTurns::lastOutcome($this->scene)]), ReplyTurns::checkPasses(), Reply::withText('Napsala jsem jí to.')]);
    TradesmanTurns::run($this->scene);
    $said = wcsSaid(wcsFacts($model)[0]);

    expect(ReplyTurns::results($model))->toBe([[TradesmanWriting::SENT, false]])
        ->and($said)->toHaveCount(1)
        ->and($said[0]['content'])->toMatchArray(['said' => 'Ano', 'question' => $question]);
});
