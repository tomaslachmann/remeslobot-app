<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\Modes\Tradesman\Writing\TradesmanWriting;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Outgoing\InstructedMessage\InstructedMessageChannel;
use App\Domain\Assistant\ToolMemory\ToolMemoryBlock;
use App\Domain\Assistant\Tools\AnswerCard\AnswerCardTool;
use App\Domain\Assistant\Tools\AnswerCard\Reach\CardInReach;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\WithdrawProposal\Watcher\WithdrawOwnProposalTool;
use App\Domain\Assistant\Tools\WithdrawProposal\WithdrawProposalTool;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\CardOutcomeWaits;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\ToolMemories;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WriteCustomerScene;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Rules;

/*
 * Nabídka zprávy (#2311, živá zkouška: „Ano.“ na otázku Báry jen v odpovědi kontrola jako pokyn většinou nepoznala a řemeslník
 * souhlasil podruhé). Když se Bára ptá, jestli zprávu poslat, připraví ji (`show_first`): nabídka je čekající krok s přesným
 * zněním (ADR 0049) a jeho „Ano.“ ji schválí větou stejnou cestou jako každou kartu (`answer_card`). Jestli zprávu chtěl,
 * pak nikdo z textu nesoudí. Je 21:00, mimo okno zpráv, dohoda o zprávách je výchozí „sama“.
 *
 * | Co se stane | Výsledek |
 * |---|---|
 * | Bára nabídne zprávu, i kdyby kontrola řekla „pokyn“ | nic neodejde, čeká přesné znění |
 * | „Ano.“ na nabídku | zpráva odejde hned s původem `tradesman`, kontrola se znovu nevolá |
 * | „Ano.“ na jinou otázku, zprávu Bára připraví až v tom tahu | „Ano.“ ji neschválí, nic neodejde, čeká |
 * | „Ano, ale napiš tam i…“ | nabídka se vezme zpět, nové znění jde znovu kontrolou; s nálezem samo neodejde a čeká na jeho ano (#2311) |
 * | mezi nabídkou a „Pošli jí to.“ je tah o něčem jiném | nabídka čeká dál, Bára se napřed zeptá (#2336) a pošle ji až jeho další ano |
 * | další zpráva téže zákaznici, dokud nabídka čeká | neodejde, ale Bára tím nabídku znovu předloží: „Ano.“ hned potom ji pošle napoprvé (živé přehrání k6: třikrát ano a nic) |
 * | potom „A teď jí napiš tu středu.“ | odmítnutí je v paměti nástrojů dřívější stav a zpráva o středě odejde (review k7 L1) |
 * | Hlídač nechá v rozhovoru větu o jiné kartě a pak narazí na čekající nabídku | jeho věta nabídku nepředkládá: „Ano.“ na ni nic nepošle (review k7 S1) |
 * | Bára na kartu zapíše slova, která neřekl | nic se nezapíše a v dalším tahu se to nepřehraje (review k7 L2) |
 * | „Ne, napiš jí to jinak.“ | první znění neodejde nikdy, nové čeká a „Ano.“ ho pošle napoprvé |
 * | otázka kontroly | před odpovědí ano/ne má její důvod |
 */

uses(CleanDatabase::class);

const WOF_TEXT = 'Paní Nováková, pošlete nám prosím fotky koupelny, ať to pan Hájek může nacenit.';

const WOF_MORE = 'Paní Nováková, pošlete nám prosím fotky koupelny a její rozměry, ať to pan Hájek může nacenit.';

beforeEach(function () {
    CardOutcomeWaits::install();
    TradesmanTurns::install();
    WriteCustomerScene::install();
    Outbound::at('2026-11-09 10:00');
    $this->scene = Appointments::scene();
    Rules::messagesDefault($this->scene->company);
    // Představení dostala ve dne; nabídka a odpovědi na ni jsou večer.
    $this->novakova = WriteCustomerScene::introduced($this->scene, 'Jana Nováková', '+420777555444');
    Outbound::at('2026-11-09 21:00');
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** Verdikt kontroly bez nálezu, který o pokynu říká `$instructed`. */
function wofVerdict(bool $instructed): Reply
{
    return Reply::withText(json_encode(['checked' => [], InstructedMessageChannel::INSTRUCTED => $instructed], JSON_THROW_ON_ERROR));
}

/** Tah 1: řemeslník se zeptá, co by Bára napsala, a ta zprávu nabídne; vrátí ID čekající nabídky. */
function wofOffered(Appointments $scene): string
{
    wofLater(0);
    TradesmanTurns::ask($scene, 'Nováková mi ještě neposlala fotky koupelny. Co bys jí napsala?', [
        WriteCustomerScene::write($scene, ['name' => 'Jana Nováková', 'text' => WOF_TEXT, TradesmanWriting::SHOW_FIRST => true]),
        // I kdyby kontrola v jeho otázce viděla pokyn, nabídka čeká: o cestě rozhodlo `show_first`.
        wofVerdict(true),
        Reply::withText('Napsala bych jí o fotky koupelny. Mám to poslat?'),
    ]);
    $cards = wofWaiting($scene);
    expect($cards)->toHaveCount(1)->and(wofBodies($scene))->toBe([]);

    return $cards[0];
}

/** @return list<string> ID zpráv zákazníkovi, které čekají na jeho ano */
function wofWaiting(Appointments $scene): array
{
    return array_column(array_filter(WriteCustomerScene::cards($scene), fn (array $card) => $card['type'] === 'approval' && $card['status'] === ProposalStatus::Pending->value), 'id');
}

/** @return list<string> znění zpráv, které Bára zákazníkovi napsala */
function wofBodies(Appointments $scene): array
{
    return array_map(fn (RoomMessage $message) => $message->body, WriteCustomerScene::sent($scene));
}

/** @return list<Prompt> volání kontroly zahajované zprávy v tahu */
function wofChecks(FakeModel $model): array
{
    return array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === InitiatedMessageCheck::NAME));
}

/**
 * Řemeslník píše v `$minute` minutě po deváté večer: hodiny PHP i databáze, ať nabídku mohl vidět. Ve stejný čas začne
 * i tah: podle začátků tahů se přehrává paměť nástrojů a výchozí čas řádku tahu zmrazené hodiny neberou.
 */
function wofLater(int $minute): void
{
    $at = Outbound::at(sprintf('2026-11-09 21:%02d', $minute));
    Turns::repairInserts();
    Turns::startAt($at);
}

/** Volání `answer_card` se souhlasem a jeho slovy `$said`. */
function wofYes(string $card, string $said, string $id = 'call_yes'): Reply
{
    return Reply::withToolCall(AnswerCardTool::NAME, ['proposal_id' => $card, 'said' => $said, 'answer' => ['decision' => 'approve', 'send_at' => 'now']], id: $id);
}

/** ID čekající zprávy z posledního výsledku nástroje v `$prompt`. */
function wofIdIn(Prompt $prompt): string
{
    return Str::betweenFirst(ReplyTurns::lastResult($prompt), Str::before(ToolOutcome::CARD_ID, '%s'), Str::after(ToolOutcome::CARD_ID, '%s'));
}

it('„Ano.“ na nabídku zprávy ji pošle hned i ve 21:00 a o pokynu už nikdo nesoudí', function () {
    $card = wofOffered($this->scene);

    wofLater(1);
    $model = TradesmanTurns::ask($this->scene, 'Ano.', [wofYes($card, 'Ano.'), Reply::withText('Odesláno.')]);
    Turns::drainEvents();
    $sent = WriteCustomerScene::sent($this->scene);
    Outbound::dispatch('2026-11-09 21:05');

    expect(ReplyTurns::results($model)[0][1])->toBeFalse()
        ->and(wofChecks($model))->toBe([])
        ->and($sent)->toHaveCount(1)
        ->and($sent[0])->body->toBe(WOF_TEXT)->initiated_by->toBe(InitiatedBy::Tradesman)->held_until->toBeNull()
        ->and(Outbound::message($this->scene->company, $sent[0]->id))->status->toBe(OutboundStatus::Sent)
        ->and(Proposals::load($this->scene->company, $card)->status)->toBe(ProposalStatus::Answered)
        ->and(wofWaiting($this->scene))->toBe([]);
});

it('„Ano.“ na jinou otázku neschválí zprávu, kterou Bára připravila až v tom tahu: nic neodejde', function () {
    TradesmanTurns::ask($this->scene, 'Zítra budu u Novákové do oběda.', [Reply::withText('Mám ti zítřek do oběda zapsat jako obsazený?')]);

    wofLater(1);
    $model = TradesmanTurns::ask($this->scene, 'Ano.', [
        WriteCustomerScene::write($this->scene, ['name' => 'Jana Nováková', 'text' => WOF_TEXT]),
        wofVerdict(false),
        fn (Prompt $prompt): Reply => wofYes(wofIdIn($prompt), 'Ano.'),
        Reply::withText('Zpráva paní Novákové čeká na tvé ano.'),
    ]);
    Turns::drainEvents();

    expect(ReplyTurns::results($model)[1])->toBe([AnswerCardTool::NOT_SEEN, true])
        ->and(wofBodies($this->scene))->toBe([])
        ->and(wofWaiting($this->scene))->toHaveCount(1);
});

it('„Ano, ale napiš tam i…“: nabídka se vezme zpět a změněné znění jde znovu kontrolou', function (Reply|Closure $verdict, array $bodies, int $waiting) {
    $card = wofOffered($this->scene);

    wofLater(1);
    $model = TradesmanTurns::ask($this->scene, 'Ano, ale napiš tam i, ať pošle rozměry.', [
        Reply::withToolCall(WithdrawProposalTool::NAME, ['proposal_id' => $card], id: 'call_withdraw'),
        WriteCustomerScene::write($this->scene, ['name' => 'Jana Nováková', 'text' => WOF_MORE], 'call_more'),
        $verdict,
        Reply::withText('Hotovo.'),
    ]);
    Turns::drainEvents();

    expect(wofChecks($model))->toHaveCount(1)
        ->and(ReplyTurns::firstMessage(wofChecks($model)[0]))->toContain('její rozměry')
        ->and(Proposals::load($this->scene->company, $card)->status)->toBe(ProposalStatus::Withdrawn)
        ->and(wofBodies($this->scene))->toBe($bodies)
        ->and(wofWaiting($this->scene))->toHaveCount($waiting);
})->with([
    'kontrola pozná pokyn: odejde nové znění' => [fn () => wofVerdict(true), [WOF_MORE], 0],
    'kontrola pokyn nepozná: nové znění čeká na jeho ano' => [fn () => wofVerdict(false), [], 1],
    'kontrola má nález: nové znění samo neodejde a čeká na jeho ano' => [fn () => ReplyTurns::checkFinds('její rozměry'), [], 1],
]);

it('nabídka po tahu o něčem jiném čeká dál: na „Pošli jí to.“ se Bára napřed zeptá a pošle ji až jeho další ano', function () {
    $card = wofOffered($this->scene);

    wofLater(1);
    TradesmanTurns::ask($this->scene, 'Zítra budu u Novákové do oběda.', [Reply::withText('Dobře.')]);
    Turns::drainEvents();

    // Poslední odpověď Báry nabídku nepředložila (#2336): jeho slova se na ni napoprvé nezapíšou.
    wofLater(2);
    $model = TradesmanTurns::ask($this->scene, 'Tu zprávu Novákové jí pošli.', [wofYes($card, 'Tu zprávu Novákové jí pošli.'), Reply::withText('Myslíš tu o fotkách koupelny?')]);
    Turns::drainEvents();
    $between = [wofBodies($this->scene), wofWaiting($this->scene)];

    wofLater(3);
    $again = TradesmanTurns::ask($this->scene, 'Ano.', [wofYes($card, 'Ano.', 'call_again'), Reply::withText('Odesláno.')]);
    Turns::drainEvents();

    expect(ReplyTurns::results($model)[0])->toBe([CardInReach::notAsked(true), true])
        // Odmítnutí platilo jen o slovech toho tahu: v dalším, kdy se Bára na nabídku už zeptala, by nebylo pravda (živé přehrání k6).
        ->and($again->prompts()[0]->system)->toContain(ToolMemoryBlock::HEADER)->not->toContain(CardInReach::NOT_ASKED)
        ->and($between)->toBe([[], [$card]])
        ->and(wofBodies($this->scene))->toBe([WOF_TEXT])
        ->and(wofWaiting($this->scene))->toBe([]);
});

it('další zprávu zastaví čekající nabídka a Bára se na ni znovu zeptá: jeho „Ano.“ ji pošle napoprvé (živé přehrání k6)', function () {
    $card = wofOffered($this->scene);

    // Tenhle tah nabídku nezaložil ani se na ni neptá nástrojem: předloží ji jen odmítnutí další zprávy.
    wofLater(1);
    $refused = TradesmanTurns::ask($this->scene, 'A ještě jí napiš, že přijedu ve středu v devět.', [
        WriteCustomerScene::write($this->scene, ['name' => 'Jana Nováková', 'text' => 'Pan Hájek přijede ve středu v devět.'], 'call_wednesday'),
        Reply::withText('Napřed ta zpráva o fotkách koupelny. Mám ji poslat?'),
    ]);
    Turns::drainEvents();
    expect(ReplyTurns::results($refused)[0][1])->toBeTrue()->and(wofBodies($this->scene))->toBe([]);

    wofLater(2);
    $model = TradesmanTurns::ask($this->scene, 'Ano.', [wofYes($card, 'Ano.'), Reply::withText('Odesláno.')]);
    Turns::drainEvents();

    expect(ReplyTurns::results($model)[0][1])->toBeFalse()
        ->and(wofBodies($this->scene))->toBe([WOF_TEXT])
        ->and(wofWaiting($this->scene))->toBe([])
        // Dokud nabídka čekala, odmítnutí platilo.
        ->and(ToolMemories::remembered($model->prompts()[0], WriteCustomerTool::NAME)['result'])->toStartWith(ToolMemoryBlock::ERROR);

    wofLater(3);
    $wednesday = 'Pan Hájek přijede ve středu v devět.';
    $next = TradesmanTurns::ask($this->scene, 'A teď jí napiš tu středu v devět.', [
        WriteCustomerScene::write($this->scene, ['name' => 'Jana Nováková', 'text' => $wednesday], 'call_now'), wofVerdict(true), Reply::withText('Odesláno.'),
    ]);
    Turns::drainEvents();

    expect(ToolMemories::remembered($next->prompts()[0], WriteCustomerTool::NAME)['result'])->toStartWith(ToolMemoryBlock::STALE.ToolMemoryBlock::ERROR)
        ->and(wofBodies($this->scene))->toBe([WOF_TEXT, $wednesday]);
});

it('Hlídač nechá větu o jiné kartě a pak narazí na čekající nabídku: „Ano.“ na jeho větu nabídku nepošle (review k7 S1)', function () {
    $card = wofOffered($this->scene);
    $company = $this->scene->company;
    $room = $this->novakova['room'];

    wofLater(1);
    $question = ['kind' => 'text', 'text' => 'Mám Novákové připomenout nabídku?', 'options' => ['ano', 'ne']];
    $own = Proposals::id(Proposals::send($company, Proposals::make('question', $question, $room, turnId: Turns::finished($company, AssistantMode::Watcher, $room))));
    wofLater(2);
    CompanyActions::run($company, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), '2026-11-09'));
    $watcher = FakeModel::swap([
        Reply::withToolCall(WithdrawOwnProposalTool::NAME, ['proposal_id' => $own, 'note' => 'Beru zpátky otázku na připomenutí nabídky.'], id: 'call_own'),
        Reply::withToolCall(WriteCustomerTool::NAME, ['text' => 'Pan Hájek se vám ozve zítra.', 'topic' => 'messages'], id: 'call_watcher'),
        Reply::withText('Hotovo.'),
    ]);
    Turns::run($company, $room, AssistantMode::Watcher);
    // Věta je v rozhovoru a odmítnutí kvůli nabídce je poslední, co tah nástroji udělal.
    expect(array_column(ReplyTurns::results($watcher), 1))->toBe([false, true])
        ->and(ReplyTurns::lastResult(array_last($watcher->prompts())))->toContain($card)
        ->and(array_last(TradesmanTurns::entries($this->scene))[1]['text'] ?? null)->toBe('Beru zpátky otázku na připomenutí nabídky.');

    wofLater(3);
    $model = TradesmanTurns::ask($this->scene, 'Ano.', [wofYes($card, 'Ano.'), Reply::withText('Myslíš tu zprávu o fotkách koupelny?')]);
    Turns::drainEvents();

    expect(ReplyTurns::results($model)[0])->toBe([CardInReach::notAsked(true), true])
        ->and(wofBodies($this->scene))->toBe([])
        ->and(wofWaiting($this->scene))->toBe([$card]);
});

it('slova, která neřekl, se na nabídku nezapíšou a v dalším tahu se to nepřehraje (review k7 L2)', function () {
    $card = wofOffered($this->scene);

    wofLater(1);
    $model = TradesmanTurns::ask($this->scene, 'Ano.', [wofYes($card, 'Pošli to hned.'), Reply::withText('Mám ji poslat?')]);
    Turns::drainEvents();

    wofLater(2);
    $again = TradesmanTurns::ask($this->scene, 'Hm.', [Reply::withText('Dobře.')]);

    expect(ReplyTurns::results($model)[0])->toBe([AnswerCardTool::NOT_HIS_WORDS, true])
        ->and($again->prompts()[0]->system)->toContain(ToolMemoryBlock::HEADER)->not->toContain(AnswerCardTool::NOT_HIS_WORDS)
        ->and(wofBodies($this->scene))->toBe([])
        ->and(wofWaiting($this->scene))->toBe([$card]);
});

it('nabídku odmítne a Bára připraví nové znění: jeho „Ano.“ pošle napoprvé to nové, odmítnuté nikdy', function () {
    $card = wofOffered($this->scene);

    wofLater(1);
    TradesmanTurns::ask($this->scene, 'Ne, takhle ne. Napiš jí i o rozměry a ukaž mi to.', [
        Reply::withToolCall(AnswerCardTool::NAME, ['proposal_id' => $card, 'said' => 'Ne, takhle ne.', 'answer' => ['decision' => 'decline']], id: 'call_no'),
        WriteCustomerScene::write($this->scene, ['name' => 'Jana Nováková', 'text' => WOF_MORE, TradesmanWriting::SHOW_FIRST => true], 'call_more'),
        wofVerdict(true),
        Reply::withText('Napsala bych jí o fotky i rozměry. Mám to poslat?'),
    ]);
    Turns::drainEvents();
    [$new] = wofWaiting($this->scene);

    wofLater(2);
    $model = TradesmanTurns::ask($this->scene, 'Ano.', [wofYes($new, 'Ano.'), Reply::withText('Odesláno.')]);
    Turns::drainEvents();

    expect($new)->not->toBe($card)
        ->and(ReplyTurns::results($model)[0][1])->toBeFalse()
        ->and(wofBodies($this->scene))->toBe([WOF_MORE])
        ->and(wofWaiting($this->scene))->toBe([]);
});

it('kontrola před odpovědí na otázku po pokynu píše její důvod', function () {
    $model = TradesmanTurns::ask($this->scene, 'Ozvi se Novákové, ať pošle fotky koupelny.', [
        WriteCustomerScene::write($this->scene, ['name' => 'Jana Nováková', 'text' => WOF_TEXT]), wofVerdict(true), Reply::withText('Hotovo.'),
    ]);
    $schema = json_decode((string) wofChecks($model)[0]->outputSchema?->schema, true, flags: JSON_THROW_ON_ERROR);
    $reason = InstructedMessageChannel::INSTRUCTED.ClaimCheck::REASON_SUFFIX;

    expect(array_keys($schema['properties']))->toBe(['checked', $reason, InstructedMessageChannel::INSTRUCTED])
        ->and($schema['required'])->toBe(['checked', $reason, InstructedMessageChannel::INSTRUCTED])
        ->and($schema['properties'][$reason])->toBe(['type' => 'string', 'description' => sprintf(ClaimCheck::ANSWER_REASON, InstructedMessageChannel::INSTRUCTED)])
        ->and(wofBodies($this->scene))->toBe([WOF_TEXT]);
});
