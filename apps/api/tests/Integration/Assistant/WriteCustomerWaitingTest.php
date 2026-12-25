<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\Modes\Tradesman\Writing\TradesmanWriting;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Tools\CustomerCard\CustomerCard;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\WithdrawProposal\WithdrawProposalTool;
use App\Domain\Assistant\Tools\WriteCustomer\Waiting\WaitingOwnText;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Assistant\WaitingStep\WaitingStepNote;
use App\Domain\People\Actions\AddPersonIdentifier;
use App\Domain\Proposals\Commands\CustomerReply\Contents\OwnText\OwnTextReply;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WriteCustomerScene;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rules;

/*
 * Zpráva, která zákazníkovi čeká na ano řemeslníka z dřívějšího tahu, zastaví každou další z `write_customer` (#2064, review
 * #2172 kolo 3 S1), i když dohoda o zprávách dovoluje poslat ji hned. Tah 1: „Napiš jí, že přijdu v osm, ale ukaž mi to
 * nejdřív.“ (`show_first`), tah 2: „Radši v devět.“
 *
 * | Tah 2 | Výsledek |
 * |---|---|
 * | nový text | nic neodejde ani se nepřipraví, kontrola se neplatí; model dostane fakt se zněním čekající zprávy a jejím id |
 * | Bára čekající zprávu vezme zpátky a napíše znovu | odejde jen nová |
 * | řemeslník čekající zprávu mezitím schválil | odejde i nová |
 * | nedoručená zpráva jiným kanálem (`resend`) | nic neodejde, týž fakt |
 * | Hlídač nad místností zákazníka | nic neodejde, týž fakt |
 * | jiný zákazník | odejde |
 * | Bára zprávu vzala zpátky už v tahu 1, dřív než o ní řemeslník mohl rozhodnout | další znění čeká na jeho ano, dokud o něm nerozhodne |
 * | v místnosti čeká jiná karta (odpověď na dotaz) | odejde |
 */

uses(CleanDatabase::class);

const WCW_EIGHT = 'Pan Hájek přijde v osm.';

const WCW_NINE = 'Pan Hájek přijde v devět.';

beforeEach(function () {
    TradesmanTurns::install();
    WriteCustomerScene::install();
    Outbound::at('2026-11-09 10:00');
    $this->scene = Appointments::scene();
    Rules::messagesDefault($this->scene->company);
    $this->novakova = WriteCustomerScene::introduced($this->scene, 'Jana Nováková', '+420777555444');
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** Tah 1: zpráva s osmou čeká na jeho ano; vrátí ID karty. */
function wcwWaits(Appointments $scene): string
{
    TradesmanTurns::ask($scene, 'Napiš Novákové, že přijdu v osm, ale ukaž mi to nejdřív.', [
        WriteCustomerScene::write($scene, ['name' => 'Jana Nováková', 'text' => WCW_EIGHT, TradesmanWriting::SHOW_FIRST => true]), ReplyTurns::checkPasses(), Reply::withText('Mám to nachystané.'),
    ]);
    $cards = wcwCards($scene);
    expect($cards)->toHaveCount(1)->and(wcwBodies($scene))->toBe([]);

    return $cards[0];
}

/** Volání v tahu 2, bez přání znění vidět. @param array<string, mixed> $input @return Closure(Prompt): Reply */
function wcwNine(Appointments $scene, array $input = [], string $id = 'call_nine'): Closure
{
    return WriteCustomerScene::write($scene, [...['name' => 'Jana Nováková', 'text' => WCW_NINE], ...$input], $id);
}

/** @return list<string> ID karet se zprávou, které firma má */
function wcwCards(Appointments $scene): array
{
    return array_column(array_filter(WriteCustomerScene::cards($scene), fn (array $card) => $card['type'] === 'approval'), 'id');
}

/** @return list<string> znění zpráv, které Bára napsala */
function wcwBodies(Appointments $scene): array
{
    return array_map(fn (RoomMessage $message) => $message->body, WriteCustomerScene::sent($scene));
}

/** Fakt o čekající zprávě s osmou, doslova jak ho dostane model. */
function wcwWaiting(string $card): string
{
    return sprintf(WaitingOwnText::WAITS, WCW_EIGHT, WaitingStepNote::BY_WORD, sprintf(ToolOutcome::CARD_ID, $card));
}

/** Výsledek posledního volání, doslova i s id. */
function wcwLast(FakeModel $model): string
{
    return ReplyTurns::lastResult(array_last(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN)));
}

function wcwChecks(FakeModel $model): int
{
    return count(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === InitiatedMessageCheck::NAME));
}

it('další zpráva v dalším tahu při dohodě „sama“ neodejde ani se nepřipraví: model dostane, co čeká', function () {
    $card = wcwWaits($this->scene);

    $model = TradesmanTurns::ask($this->scene, 'Radši v devět.', [wcwNine($this->scene), Reply::withText('Ještě ti tu čeká ta s osmou.')]);

    expect(wcwLast($model))->toBe(wcwWaiting($card))->not->toContain('kart')
        ->and(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(wcwChecks($model))->toBe(0)
        ->and(wcwCards($this->scene))->toBe([$card])
        ->and(wcwBodies($this->scene))->toBe([]);
});

it('Bára čekající zprávu vezme zpátky podle id z výsledku a napíše znovu: odejde jen nová', function () {
    $card = wcwWaits($this->scene);

    TradesmanTurns::ask($this->scene, 'Radši v devět.', [
        wcwNine($this->scene),
        function (Prompt $prompt): Reply {
            $id = Str::betweenFirst(ReplyTurns::lastResult($prompt), Str::before(ToolOutcome::CARD_ID, '%s'), Str::after(ToolOutcome::CARD_ID, '%s'));

            return Reply::withToolCall(WithdrawProposalTool::NAME, ['proposal_id' => $id], id: 'call_withdraw');
        },
        wcwNine($this->scene, id: 'call_again'), ReplyTurns::checkPasses(), Reply::withText('Napsala jsem jí, že přijdeš v devět.'),
    ]);

    expect(Proposals::load($this->scene->company, $card)->status->value)->toBe('withdrawn')
        ->and(wcwBodies($this->scene))->toBe([WCW_NINE]);
});

it('po jeho ano už nic nečeká: další zpráva odejde', function () {
    $card = wcwWaits($this->scene);
    Proposals::answer($this->scene->company, $this->scene->workerId, $card, ['decision' => 'approve']);
    WriteCustomerScene::drain();

    TradesmanTurns::ask($this->scene, 'A ještě jí napiš, že radši v devět.', [wcwNine($this->scene), ReplyTurns::checkPasses(), Reply::withText('Napsala jsem jí to.')]);

    expect(wcwBodies($this->scene))->toBe([WCW_EIGHT, WCW_NINE]);
});

it('nedoručená zpráva jiným kanálem také neodejde, dokud jiná zpráva čeká', function () {
    People::run($this->scene->company, new AddPersonIdentifier($this->novakova['person'], 'email', 'jana.novakova@example.cz'));
    $failed = Outbound::queued($this->scene->company, Outbound::send($this->scene->company, $this->novakova['room'], new ReminderTemplate, InitiatedBy::Assistant))->id;
    // Jiné znění než připomínka z přípravy, která došla: tatáž zpráva by se znovu neposlala z jiného důvodu.
    Dossiers::patchMessage($failed, ['status' => OutboundStatus::Failed->value, 'status_reason' => 'undeliverable', 'body' => 'Pošlete nám prosím rozměry koupelny.']);
    BlindFake::knows($failed, 'nedoručená zpráva z přípravy testu');
    $card = wcwWaits($this->scene);

    $model = TradesmanTurns::ask($this->scene, 'Ta připomínka jí nedošla, pošli ji e-mailem.', [wcwNine($this->scene, ['text' => null, 'resend' => $failed, 'channel' => 'email']), Reply::withText('Ještě ti tu čeká ta s osmou.')]);

    expect(wcwLast($model))->toBe(wcwWaiting($card))
        ->and(wcwCards($this->scene))->toBe([$card])
        ->and(array_filter(Outbound::outgoing($this->scene->company, $this->novakova['room']), fn (RoomMessage $message) => $message->channel === 'email'))->toBe([]);
});

it('Hlídač zákazníkovi také nenapíše, dokud zpráva z rozhovoru čeká', function () {
    $card = wcwWaits($this->scene);
    CompanyActions::run($this->scene->company, new RecordCue('room', $this->novakova['room'], CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), '2026-11-09'));
    $model = FakeModel::swap([Reply::withToolCall(WriteCustomerTool::NAME, ['text' => 'Pošlete nám prosím fotky koupelny.', 'topic' => 'messages'], id: 'call_watcher'), ReplyTurns::silent()]);
    Turns::repairInserts();
    Turns::startAt(CarbonImmutable::now());
    Turns::run($this->scene->company, $this->novakova['room'], AssistantMode::Watcher);

    expect(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(wcwLast($model))->toBe(wcwWaiting($card))
        ->and(wcwBodies($this->scene))->toBe([]);
});

it('jinému zákazníkovi zpráva odejde', function () {
    WriteCustomerScene::introduced($this->scene, 'Petr Dvořák', '+420777666555');
    wcwWaits($this->scene);

    $model = TradesmanTurns::ask($this->scene, 'Dvořákovi napiš, že přijdu v devět.', [wcwNine($this->scene, ['name' => 'Petr Dvořák']), ReplyTurns::checkPasses(), Reply::withText('Napsala jsem mu to.')]);

    expect(ReplyTurns::results($model)[0])->toBe([TradesmanWriting::SENT.CustomerCard::recipientNamed('Petr Dvořák'), false])
        ->and(wcwBodies($this->scene))->toBe([WCW_NINE]);
});

it('jiná karta v místnosti (odpověď na dotaz zákaznice) zprávu nezastaví', function () {
    $reply = CustomerReplyCommand::call(InitiatedBy::Assistant, ['text' => 'Dobrý den, děláme i koupelny.'], null);
    Proposals::approval($this->scene->company, $this->novakova['room'], ['type' => $reply->name, 'input' => $reply->input]);

    TradesmanTurns::ask($this->scene, 'Napiš Novákové, že přijdu v devět.', [wcwNine($this->scene), ReplyTurns::checkPasses(), Reply::withText('Napsala jsem jí to.')]);

    expect(wcwBodies($this->scene))->toBe([WCW_NINE]);
});

/** Tah 1: kontrola ve zprávě s osmou něco našla a Bára ji v témž tahu vzala zpátky, nové znění nenapsala. */
function wcwTakenBack(Appointments $scene): void
{
    $finding = json_encode(['checked' => [['quote' => 'v osm', 'reason' => 'v tradesman_said není', 'is_finding' => true]], 'instructed' => true], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    TradesmanTurns::ask($scene, 'Napiš Novákové, že přijdu ráno.', [
        WriteCustomerScene::write($scene, ['name' => 'Jana Nováková', 'text' => WCW_EIGHT]), Reply::withText($finding),
        fn (): Reply => Reply::withToolCall(WithdrawProposalTool::NAME, ['proposal_id' => wcwCards($scene)[0]], id: 'call_withdraw'),
        Reply::withText('Ještě se na to podívám.'),
    ]);
    expect(wcwCards($scene))->toHaveCount(1)
        ->and(Proposals::load($scene->company, wcwCards($scene)[0])->status->value)->toBe('withdrawn')
        ->and(wcwBodies($scene))->toBe([]);
}

/** Další tah, ve kterém Bára napíše Novákové zprávu s devátou a kontrola ji pustí; vrátí ID karet, které potom čekají. @return list<string> */
function wcwNext(Appointments $scene, string $said): array
{
    TradesmanTurns::ask($scene, $said, [wcwNine($scene), ReplyTurns::checkPasses(), Reply::withText('Hotovo.')]);

    return array_values(array_filter(wcwCards($scene), fn (string $card): bool => Proposals::load($scene->company, $card)->status->value === 'pending'));
}

it('zpráva s nálezem vzatá zpátky dřív, než o ní mohl rozhodnout: další znění čeká na jeho ano, a až o něm rozhodne, další zprávy zase odchází', function (string $decision, array $bodies) {
    wcwTakenBack($this->scene);

    $waiting = wcwNext($this->scene, 'Díky.');
    expect($waiting)->toHaveCount(1)
        ->and(wcwBodies($this->scene))->toBe([]);

    Proposals::answer($this->scene->company, $this->scene->workerId, $waiting[0], ['decision' => $decision]);
    WriteCustomerScene::drain();

    expect(wcwNext($this->scene, 'Napiš jí, že přijdu v devět.'))->toBe([])
        ->and(wcwBodies($this->scene))->toBe($bodies);
})->with([
    'schválil' => ['approve', [WCW_NINE, WCW_NINE]],
    'odmítl' => ['decline', [WCW_NINE]],
]);

it('rozhodnutí o kartě, která nevznikla v rozhovoru, nález nezavře: další znění čeká na jeho ano', function () {
    wcwTakenBack($this->scene);
    $reply = CustomerReplyCommand::call(InitiatedBy::Assistant, ['text' => 'Pošlete nám prosím fotky koupelny.'], null, OwnTextReply::NAME);
    $card = Proposals::approval($this->scene->company, $this->novakova['room'], ['type' => $reply->name, 'input' => $reply->input]);
    Proposals::answer($this->scene->company, $this->scene->workerId, $card, ['decision' => 'decline']);
    WriteCustomerScene::drain();

    expect(wcwNext($this->scene, 'Díky.'))->toHaveCount(1)
        ->and(wcwBodies($this->scene))->toBe([]);
});

it('zpráva vzatá zpátky jiné zákaznici dalšímu zákazníkovi nebrání: odejde', function () {
    WriteCustomerScene::introduced($this->scene, 'Petr Dvořák', '+420777666555');
    wcwTakenBack($this->scene);

    TradesmanTurns::ask($this->scene, 'Dvořákovi napiš, že přijdu v devět.', [wcwNine($this->scene, ['name' => 'Petr Dvořák']), ReplyTurns::checkPasses(), Reply::withText('Napsala jsem mu to.')]);

    expect(wcwBodies($this->scene))->toBe([WCW_NINE]);
});
