<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\Context\Opening\OpeningBrief;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Internal\TurnStepRecord;
use App\Domain\Assistant\Modes\Tradesman\Writing\TradesmanWriting;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Outgoing\InstructedMessage\InstructedMessageChannel;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\AttemptFailure;
use App\Domain\Assistant\Tools\CustomerCard\CustomerCard;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\WriteCustomer\Opening\OpeningCheck;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Company\Principal\CustomerPersonas;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\MessageDirection;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\Outbound\AiDisclosure;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WriteCustomerScene;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Conversations;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;
use Tests\Support\Rules;

/*
 * `write_customer` v tahu řemeslníka (#1997 díl 2b) přes šev tahu se slepým falešným modelem. Zakladatel 13. 12. 2026:
 * „proc se bara SAMA nedoptala v sms na email ?“, „ano? to je clekem core feunkionalita báry proč by to neměla umět ?“;
 * 16. 12. 2026: „Na můj pokyn odejde hned (Doporučeno)“. Pokyn je odkaz na jeho zprávu tohoto tahu v `tradesman_message_ids`
 * (návrh #2064 díl 2), zákaz kontaktu
 * a „nikdy nezahajuj“ platí vždy (rozhodl orchestrátor 16. 12. 2026 po review #2051). Dohody jsou skutečné výchozí
 * dohody nové firmy (`Rules::messagesDefault`), žádné `GrantedAreas`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | s odkazem na jeho zprávu tohoto tahu ve 21:00, zákazník má dnes 3 zahájené zprávy | zpráva s původem `tradesman` odejde hned; tah pokračuje odpovědí řemeslníkovi, oznámení nevznikne |
 * | bez odkazu ve 21:00 / nad denním stropem, dohoda „zeptej se“ / žádná, zákaz kontaktu / „nikdy nezahajuj“ | karta z téhož znění, nebo nic (`WriteCustomerApprovalTest`, #2072) |
 * | bez odkazu v okně zpráv pod stropem | zpráva s původem `assistant` odejde |
 * | zákazník, který ještě nedostal nic | první volání dostane větu o představení (`OpeningBrief`), po přepsání jediný pozdrav |
 * | „mluvím jen já“ | odmítnuto (`SILENT`), nic neodejde |
 * | druhá zpráva témuž zákazníkovi v tahu, i ve stejné odpovědi modelu | odmítnuta (`ALREADY`), tah nekončí; jinému zákazníkovi odejde |
 * | „ukaž mi to nejdřív“ (`show_first`) při dohodě „sama“ | týž text čeká na jeho ano, nic neodejde; po ano odejde přesně on |
 * | `show_first` false | jako bez něj: odejde hned |
 * | `show_first` u zákazu kontaktu, „nikdy nezahajuj“, „mluvím jen já“ | nic, jako bez něj (přání jen zpřísní) |
 * | kontrola najde údaj bez opory | nic neodejde, výsledek vede na otázku řemeslníkovi, tah nekončí |
 * | odchozí zprávy zprávu po kontrole odmítnou | text pro tah řemeslníka (`NOT_SENT`, bez „nebo mlč“) |
 * | `room_id` cizí firmy / rozpor s jménem / dva lidé stejného jména / člověk bez kontaktu | `ROOM_NOBODY` / `CONFLICT` se zákazníkem místnosti / kandidáti / `UNREACHABLE` |
 * | odeslání | výsledek nese příjemce (`CustomerCard::RECIPIENT`), ať Bára netvrdí jiné jméno (živá zkouška #2142: S3) |
 * | obnovený tah po zařazení | `SENT`, tah nekončí, druhá zpráva nevznikne |
 * | představení, pak nález kontroly | odmítnutí cesty pokus nespotřebuje, po nálezu zbývá ještě jeden pokus |
 * | dva noví zákazníci v jednom tahu | každý po představení dostane svou zprávu |
 * | Hlídač s `person_id` jiného člověka a odkazem na zprávu řemeslníka | argument cíle ani pokyn nebere, píše zákazníkovi subjektu tahu s původem `assistant` |
 */

uses(CleanDatabase::class);

const WCT_TEXT = 'Dobrý den, paní Nováková, pošlete nám prosím fotky koupelny, ať to pan Hájek může nacenit.';

const WCT_ANSWER = 'Napsala jsem paní Novákové, ať pošle fotky koupelny.';

beforeEach(function () {
    TradesmanTurns::install();
    Outbound::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake([RunAssistantTurn::class, FillAccountGender::class, FillAccountNameForms::class]);
    Outbound::at('2026-11-09 10:00');
    $this->scene = Appointments::scene();
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/**
 * Jana Nováková, která firmě napsala SMS a už dostala jednu zahájenou zprávu (představení má za sebou); vrátí člověka
 * a místnost.
 *
 * @return array{person: string, room: string}
 */
function wctNovakova(Appointments $scene, string $name = 'Jana Nováková', string $phone = '+420777555444'): array
{
    return WriteCustomerScene::introduced($scene, $name, $phone);
}

/**
 * Volání `write_customer` Nováková jménem, na pokyn řemeslníka (odkaz na jeho poslední zprávu, která je až v čase volání);
 * `$input` přepíše nebo doplní argumenty.
 *
 * @param  array<string, mixed>  $input
 * @return Closure(Prompt): Reply
 */
function wctWrite(string $id = 'call_write', array $input = []): Closure
{
    return fn (Prompt $prompt): Reply => Reply::withToolCall(WriteCustomerTool::NAME, wctInput($input), id: $id);
}

/** Argumenty volání s odkazem na poslední zprávu řemeslníka scény testu. @param array<string, mixed> $input @return array<string, mixed> */
function wctInput(array $input = []): array
{
    $said = TradesmanTurns::lastSaid(test()->scene);

    return array_filter([...['name' => 'Jana Nováková', 'text' => WCT_TEXT, 'topic' => 'messages', TradesmanWriting::MESSAGE_IDS => $said === '' ? null : [$said]], ...$input], fn (mixed $value) => $value !== null);
}

/** Řemeslník napíše pokyn a model odpoví `$replies`; vrátí model. @param list<Reply|Closure(Prompt): Reply> $replies */
function wctAsk(Appointments $scene, array $replies): FakeModel
{
    return TradesmanTurns::ask($scene, 'Ozvi se Novákové, ať pošle fotky koupelny.', $replies);
}

/** @return list<RoomMessage> odchozí zprávy všech místností firmy scény */
function wctOutbound(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => array_values(RoomMessage::query()->where('direction', MessageDirection::Outbound)->orderBy('id')->get()->all()));
}

/** Text poslední odpovědi Báry v rozhovoru řemeslníka: tah po zprávě zákazníkovi pokračoval až k ní. */
function wctAnswer(Appointments $scene): ?string
{
    $answers = array_values(array_filter(TradesmanTurns::entries($scene), fn (array $entry) => $entry[0] === 'text_assistant'));

    return $answers === [] ? null : end($answers)[1]['text'] ?? null;
}

/** Výsledek odeslání zákazníkovi `$name`: komu zpráva jde, nese jako fakt (živá zkouška #2142: S3). */
function wctSent(string $name = 'Jana Nováková'): string
{
    return TradesmanWriting::SENT.CustomerCard::recipientNamed($name);
}

/** Kolik kontrolních volání zahajované zprávy tah udělal. */
function wctChecks(FakeModel $model): int
{
    return count(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === InitiatedMessageCheck::NAME));
}

/** Druhy uložených chybových výsledků `write_customer` v tahu (odmítnutí cesty se do pokusů nepočítá, #2051). @return list<string|null> */
function wctFailures(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => array_values(TurnStepRecord::query()->where('tool_name', WriteCustomerTool::NAME)->where('is_error', true)->orderBy('seq')->pluck('failure')->all()));
}

/** Zprávy Báry do místnosti s původem `$origin` (bez připomínky z přípravy). @return list<RoomMessage> */
function wctMine(Appointments $scene, string $room, InitiatedBy $origin): array
{
    return array_values(array_filter(Outbound::outgoing($scene->company, $room), fn (RoomMessage $message) => $message->initiated_by === $origin && $message->template === null));
}

it('na pokyn ve 21:00 nad denním stropem: zpráva odejde hned s původem řemeslníka, tah pokračuje odpovědí řemeslníkovi', function () {
    Rules::messagesDefault($this->scene->company);
    $novakova = wctNovakova($this->scene);
    foreach (range(1, 2) as $ignored) {
        Outbound::send($this->scene->company, $novakova['room'], new ReminderTemplate, InitiatedBy::Assistant);
    }
    Outbound::dispatch('2026-11-09 10:10');
    Outbound::at('2026-11-09 21:00');

    $model = wctAsk($this->scene, [wctWrite(), ReplyTurns::checkPasses(), Reply::withText(WCT_ANSWER)]);
    $mine = wctMine($this->scene, $novakova['room'], InitiatedBy::Tradesman);
    Outbound::dispatch('2026-11-09 21:05');

    expect(ReplyTurns::results($model))->toBe([[wctSent(), false]])
        ->and($mine)->toHaveCount(1)
        ->and($mine[0])->held_until->toBeNull()
        ->and(Outbound::message($this->scene->company, $mine[0]->id))->status->toBe(OutboundStatus::Sent)->body->toBe(WCT_TEXT)
        ->and(wctAnswer($this->scene))->toBe(WCT_ANSWER)
        ->and(Outbound::proposals($this->scene->company))->toBe([]);
});

it('bez pokynu v okně zpráv pod stropem: doptání odejde s původem asistenta', function () {
    Rules::messagesDefault($this->scene->company);
    $novakova = wctNovakova($this->scene);

    $model = wctAsk($this->scene, [wctWrite(input: [TradesmanWriting::MESSAGE_IDS => null]), ReplyTurns::checkPasses(), Reply::withText(WCT_ANSWER)]);
    $mine = wctMine($this->scene, $novakova['room'], InitiatedBy::Assistant);
    expect($mine)->toHaveCount(1);
    Outbound::dispatch('2026-11-09 10:20');

    expect(ReplyTurns::results($model))->toBe([[wctSent(), false]])
        ->and(Outbound::message($this->scene->company, $mine[0]->id))->status->toBe(OutboundStatus::Sent)
        ->and(wctMine($this->scene, $novakova['room'], InitiatedBy::Tradesman))->toBe([]);
});

it('zákazník, který ještě nic nedostal: Bára dostane větu o představení a zákazník jediný pozdrav', function () {
    Rules::messagesDefault($this->scene->company);
    People::create($this->scene->company, 'Jana Nováková', '+420777555444');
    $withoutGreeting = 'Pošlete nám prosím fotky koupelny, ať to pan Hájek může nacenit.';

    $model = wctAsk($this->scene, [wctWrite(), wctWrite('call_rewrite', ['text' => $withoutGreeting]), ReplyTurns::checkPasses(), Reply::withText(WCT_ANSWER)]);
    $disclosure = AiDisclosure::text(app(CustomerPersonas::class)->of($this->scene->company->id), 'Hájek podlahy');
    $sent = array_values(array_filter(wctOutbound($this->scene), fn (RoomMessage $message) => $message->initiated_by === InitiatedBy::Tradesman));
    Outbound::dispatch('2026-11-09 10:05');

    expect(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(ReplyTurns::results($model)[0][0])->toContain((string) OpeningBrief::of($disclosure))
        ->and(ReplyTurns::results($model)[1])->toBe([wctSent(), false])
        ->and($sent)->toHaveCount(1)
        ->and(Outbound::message($this->scene->company, $sent[0]->id))->status->toBe(OutboundStatus::Sent)->channel->toBe('sms')
        ->body->toBe("{$disclosure} {$withoutGreeting}");
});

it('odmítnutí cesty pokus nespotřebuje: po představení a nálezu kontroly má Bára ještě jeden pokus', function () {
    Rules::messagesDefault($this->scene->company);
    People::create($this->scene->company, 'Jana Nováková', '+420777555444');
    $withoutGreeting = 'Pošlete nám prosím fotky koupelny, ať to pan Hájek může nacenit.';

    $model = wctAsk($this->scene, [
        wctWrite(),
        wctWrite('call_promise', ['text' => 'Pan Hájek přijde ve čtvrtek v 9.']), ReplyTurns::checkFinds('ve čtvrtek v 9'),
        wctWrite('call_rewrite', ['text' => $withoutGreeting]), ReplyTurns::checkPasses(),
        Reply::withText(WCT_ANSWER),
    ]);
    $results = ReplyTurns::results($model);

    expect($results[0][0])->toStartWith(Str::before(OpeningCheck::TEXT, '%s'))
        ->and($results[1][1])->toBeTrue()
        ->and($results[1][0])->toStartWith(WriteCustomerTool::UNSENT)->not->toContain(InstructedMessageChannel::NO_ATTEMPTS)
        ->and($results[2])->toBe([wctSent(), false])
        ->and(array_filter(wctOutbound($this->scene), fn (RoomMessage $message) => $message->initiated_by === InitiatedBy::Tradesman))->toHaveCount(1);
});

it('dva noví zákazníci v jednom tahu: každý po představení dostane svou zprávu', function () {
    Rules::messagesDefault($this->scene->company);
    People::create($this->scene->company, 'Jana Nováková', '+420777555444');
    People::create($this->scene->company, 'Petr Dvořák', '+420602555666');
    $dvorak = ['name' => 'Petr Dvořák', 'text' => 'Pošlete nám prosím fotky kuchyně.'];

    $model = wctAsk($this->scene, [
        wctWrite(), wctWrite('call_novakova', ['text' => 'Pošlete nám prosím fotky koupelny.']), ReplyTurns::checkPasses(),
        wctWrite('call_dvorak', $dvorak), wctWrite('call_dvorak_again', $dvorak), ReplyTurns::checkPasses(),
        Reply::withText('Napsala jsem oběma.'),
    ]);
    $results = ReplyTurns::results($model);
    $sent = array_values(array_filter(wctOutbound($this->scene), fn (RoomMessage $message) => $message->initiated_by === InitiatedBy::Tradesman));

    expect(array_column($results, 1))->toBe([true, false, true, false])
        ->and($results[2][0])->toStartWith(Str::before(OpeningCheck::TEXT, '%s'))
        ->and($results[3][0])->toBe(wctSent('Petr Dvořák'))
        ->and($sent)->toHaveCount(2)
        ->and($sent[0]->room_id)->not->toBe($sent[1]->room_id)
        ->and(wctAnswer($this->scene))->toBe('Napsala jsem oběma.')
        ->and(wctFailures($this->scene))->toBe([AttemptFailure::Refusal->value, AttemptFailure::Refusal->value]);
});

it('„mluvím jen já“: Bára sama nepíše', function () {
    Rules::messagesDefault($this->scene->company);
    $novakova = wctNovakova($this->scene);
    Outbound::silent($this->scene->company, $novakova['person']);

    $model = wctAsk($this->scene, [wctWrite(), Reply::withText('Paní Novákové sama nepíšu.')]);

    expect(ReplyTurns::results($model))->toBe([[TradesmanWriting::SILENT, true]])
        ->and(wctMine($this->scene, $novakova['room'], InitiatedBy::Tradesman))->toBe([]);
});

it('druhá zpráva témuž zákazníkovi v tahu neodejde a tah pokračuje; jinému zákazníkovi ano', function () {
    Rules::messagesDefault($this->scene->company);
    $novakova = wctNovakova($this->scene);
    $dvorak = wctNovakova($this->scene, 'Petr Dvořák', '+420602555666');

    $model = wctAsk($this->scene, [
        wctWrite(), ReplyTurns::checkPasses(),
        wctWrite('call_again', ['text' => 'Ještě jednou prosím o ty fotky.']),
        wctWrite('call_dvorak', ['name' => 'Petr Dvořák', 'text' => 'Dobrý den, pane Dvořáku, pošlete nám prosím fotky kuchyně.']), ReplyTurns::checkPasses(),
        Reply::withText('Napsala jsem oběma.'),
    ]);

    expect(ReplyTurns::results($model))->toBe([[wctSent(), false], [TradesmanWriting::ALREADY, true], [wctSent('Petr Dvořák'), false]])
        ->and(wctMine($this->scene, $novakova['room'], InitiatedBy::Tradesman))->toHaveCount(1)
        ->and(wctMine($this->scene, $dvorak['room'], InitiatedBy::Tradesman))->toHaveCount(1)
        ->and(wctAnswer($this->scene))->toBe('Napsala jsem oběma.');
});

it('dvě volání témuž zákazníkovi v jedné odpovědi modelu: druhé neodejde', function () {
    Rules::messagesDefault($this->scene->company);
    $novakova = wctNovakova($this->scene);
    $call = fn (string $id, string $text) => new ToolCall($id, WriteCustomerTool::NAME, json_encode(wctInput(['text' => $text]), JSON_THROW_ON_ERROR));

    $model = wctAsk($this->scene, [
        fn (Prompt $prompt): Reply => new Reply([$call('call_one', WCT_TEXT), $call('call_two', 'Ještě jednou prosím o ty fotky.')], StopReason::ToolCall),
        ReplyTurns::checkPasses(),
        Reply::withText(WCT_ANSWER),
    ]);

    expect(ReplyTurns::results($model))->toBe([[wctSent(), false], [TradesmanWriting::ALREADY, true]])
        ->and(wctMine($this->scene, $novakova['room'], InitiatedBy::Tradesman))->toHaveCount(1);
});

it('„ukaž mi to nejdřív“ při dohodě „sama“: týž text čeká na jeho ano, nic neodejde a po ano odejde přesně on (#2064)', function () {
    Rules::messagesDefault($this->scene->company);
    $novakova = wctNovakova($this->scene);

    $model = wctAsk($this->scene, [wctWrite(input: [TradesmanWriting::SHOW_FIRST => true]), ReplyTurns::checkPasses(), Reply::withText('Mám to nachystané, stačí říct ano.')]);
    $cards = array_values(array_filter(Outbound::proposals($this->scene->company), fn (Proposal $card) => $card->type === 'approval'));
    [[$result, $error]] = ReplyTurns::results($model);

    expect($error)->toBeFalse()
        ->and($result)->toStartWith(CustomerCard::PENDING)->not->toContain('kart')
        ->and(wctChecks($model))->toBe(1)
        ->and($cards)->toHaveCount(1)
        ->and(wctMine($this->scene, $novakova['room'], InitiatedBy::Tradesman))->toBe([]);

    Proposals::answer($this->scene->company, $this->scene->workerId, $cards[0]->id, ['decision' => 'approve']);
    Turns::drainEvents();

    expect(array_map(fn (RoomMessage $message) => $message->body, wctMine($this->scene, $novakova['room'], InitiatedBy::Tradesman)))->toBe([WCT_TEXT]);
});

it('show_first false je jako bez něj: při dohodě „sama“ zpráva odejde hned', function () {
    Rules::messagesDefault($this->scene->company);
    $novakova = wctNovakova($this->scene);

    $model = wctAsk($this->scene, [wctWrite(input: [TradesmanWriting::SHOW_FIRST => false]), ReplyTurns::checkPasses(), Reply::withText(WCT_ANSWER)]);

    expect(ReplyTurns::results($model))->toBe([[wctSent(), false]])
        ->and(Outbound::proposals($this->scene->company))->toBe([])
        ->and(wctMine($this->scene, $novakova['room'], InitiatedBy::Tradesman))->toHaveCount(1);
});

it('„ukaž mi to nejdřív“ zákaz neobejde: zákaz kontaktu, „nikdy nezahajuj“ i „mluvím jen já“ dál nic nepošlou ani nepřipraví', function (Closure $forbid, string $refusal) {
    Rules::messagesDefault($this->scene->company);
    $novakova = wctNovakova($this->scene);
    $forbid($this->scene, $novakova['person']);

    $model = wctAsk($this->scene, [wctWrite(input: [TradesmanWriting::SHOW_FIRST => true]), Reply::withText('Paní Novákové sama nepíšu.')]);

    expect(ReplyTurns::results($model))->toBe([[$refusal, true]])
        ->and(wctChecks($model))->toBe(0)
        ->and(Outbound::proposals($this->scene->company))->toBe([])
        ->and(wctMine($this->scene, $novakova['room'], InitiatedBy::Tradesman))->toBe([]);
})->with([
    'zákaz kontaktu' => [fn (Appointments $scene, string $person) => expect(CompanyActions::run($scene->company, new SetContactRefusal($person, true))->ok())->toBeTrue(), TradesmanWriting::REFUSED],
    '„nikdy nezahajuj“' => [fn (Appointments $scene, string $person) => Rules::agree($scene->company, 'never_initiate', 'person', $person, Rules::COMPOSED, ['forbids' => true, 'topic' => 'messages']), TradesmanWriting::NEVER],
    '„mluvím jen já“' => [fn (Appointments $scene, string $person) => Outbound::silent($scene->company, $person), TradesmanWriting::SILENT],
]);

it('kontrola najde údaj bez opory: nic neodejde, výsledek vede na otázku řemeslníkovi a tah pokračuje', function () {
    Rules::messagesDefault($this->scene->company);
    $novakova = wctNovakova($this->scene);

    $model = wctAsk($this->scene, [wctWrite(input: ['text' => 'Dobrý den, pan Hájek přijde ve čtvrtek v 9.']), ReplyTurns::checkFinds('ve čtvrtek v 9'), Reply::withText('Čtvrtek v 9 jsi mi neřekl, platí?')]);

    expect(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(ReplyTurns::results($model)[0][0])->toStartWith(WriteCustomerTool::UNSENT)->toEndWith(InstructedMessageChannel::INSTEAD)
        ->and(wctMine($this->scene, $novakova['room'], InitiatedBy::Tradesman))->toBe([])
        ->and(wctAnswer($this->scene))->toBe('Čtvrtek v 9 jsi mi neřekl, platí?');
});

it('odchozí zprávy zprávu po kontrole odmítnou: výsledek pro tah řemeslníka, bez „nebo mlč“', function () {
    Rules::messagesDefault($this->scene->company);
    $novakova = wctNovakova($this->scene);
    $silence = function () use ($novakova): Reply {
        Outbound::silent($this->scene->company, $novakova['person']);

        return ReplyTurns::checkPasses();
    };

    $model = wctAsk($this->scene, [wctWrite(), $silence, Reply::withText('Neodešlo to.')]);

    expect(ReplyTurns::results($model)[0][1])->toBeTrue()
        ->and(ReplyTurns::results($model)[0][0])->toStartWith(Str::before(TradesmanWriting::NOT_SENT, '%s'))->not->toContain('mlč')
        ->and(wctMine($this->scene, $novakova['room'], InitiatedBy::Tradesman))->toBe([])
        ->and(wctAnswer($this->scene))->toBe('Neodešlo to.');
});

it('příjemce jinak než jistě: cizí room_id, rozpor, dva lidé stejného jména, člověk bez kontaktu', function (Closure $input, string $result) {
    Rules::messagesDefault($this->scene->company);
    wctNovakova($this->scene);
    $call = $input($this->scene);

    $model = wctAsk($this->scene, [wctWrite(input: $call), Reply::withText('Koho myslíš?')]);

    expect(ReplyTurns::results($model)[0][0])->toContain($result)
        ->and(wctChecks($model))->toBe(0)
        ->and(array_filter(wctOutbound($this->scene), fn (RoomMessage $message) => $message->template === null))->toBe([])
        ->and(wctFailures($this->scene))->each->toBe(AttemptFailure::Refusal->value);
})->with([
    'room_id cizí firmy' => [function (Appointments $scene): array {
        $foreign = (string) Rooms::sms(Companies::create('Cizí firma'), '+420602999888', 'Dobrý den.')->roomId;
        BlindFake::knows($foreign, 'místnost cizí firmy; test hlídá, že nikoho neurčí');

        return ['name' => null, 'room_id' => $foreign];
    }, TradesmanWriting::ROOM_NOBODY],
    'room_id a jméno v rozporu' => [function (Appointments $scene): array {
        $other = wctNovakova($scene, 'Petr Dvořák', '+420602555666');
        BlindFake::knows($other['room'], 'místnost z přípravy testu; test hlídá rozpor s jménem');

        return ['room_id' => $other['room']];
    }, sprintf(TradesmanWriting::CONFLICT, 'Petr Dvořák')],
    'dvě Jany Novákové' => [function (Appointments $scene): array {
        People::create($scene->company, 'Jana Nováková', '+420602111333');

        return [];
    }, TradesmanWriting::AFTER_CANDIDATES],
    'člověk bez kontaktu' => [function (Appointments $scene): array {
        $eva = wctNovakova($scene, 'Eva Malá', '+420602444555');
        People::unreachable($eva['person']);
        BlindFake::knows($eva['person'], 'člověk z přípravy testu; test hlídá člověka bez kontaktu');

        return ['name' => null, 'person_id' => $eva['person']];
    }, TradesmanWriting::UNREACHABLE],
]);

it('obnovený tah po zařazení: výsledek SENT, tah nekončí a druhá zpráva nevznikne', function () {
    Rules::messagesDefault($this->scene->company);
    $novakova = wctNovakova($this->scene);
    wctAsk($this->scene, [wctWrite(), ReplyTurns::checkPasses(), Reply::withText(WCT_ANSWER)]);
    $turn = CompanyContext::run($this->scene->company->id, fn () => TurnRecord::query()->sole()->turn());
    [$key] = app(TurnJournal::class)->steps($turn)->callKeys(WriteCustomerTool::NAME);
    $model = FakeModel::swap([ReplyTurns::checkPasses()]);

    $replayed = app(WriteCustomerTool::class)->run(new ToolCall('call_write', WriteCustomerTool::NAME, json_encode(wctInput(), JSON_THROW_ON_ERROR)), new ToolRun($turn, $key, Actor::assistant($this->scene->company->id)));

    expect($replayed)->text->toBe(TradesmanWriting::SENT)->endsTurn->toBeFalse()->replyRoom->toBeNull()
        ->and($model->prompts())->toBe([])
        ->and(wctMine($this->scene, $novakova['room'], InitiatedBy::Tradesman))->toHaveCount(1);
});

it('Hlídač argumenty cíle ani pokyn nebere: s person_id jiného člověka a odkazem na zprávu řemeslníka píše zákazníkovi subjektu z vlastní iniciativy', function () {
    Rules::messagesDefault($this->scene->company);
    $novakova = wctNovakova($this->scene);
    $dvorak = People::create($this->scene->company, 'Petr Dvořák', '+420602555666');
    BlindFake::knows($dvorak, 'člověk z přípravy testu; Hlídač argument cíle nebere a test hlídá, že ho ignoruje');
    $company = $this->scene->company;
    CompanyActions::run($company, new RecordCue('room', $novakova['room'], CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())));
    // Řemeslník Báře psal; Hlídač jeho zprávu jako pokyn nebere.
    Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'Ozvi se Novákové.']);
    $said = TradesmanTurns::lastSaid($this->scene);
    BlindFake::knows($said, 'zpráva řemeslníka z přípravy testu; test hlídá, že ji Hlídač jako pokyn nebere');
    FakeModel::swap([Reply::withToolCall(WriteCustomerTool::NAME, ['text' => WCT_TEXT, 'topic' => 'messages', 'person_id' => $dvorak, TradesmanWriting::MESSAGE_IDS => [$said]], id: 'call_write'), ReplyTurns::checkPasses()]);

    Turns::run($company, $novakova['room'], AssistantMode::Watcher);

    expect(wctMine($this->scene, $novakova['room'], InitiatedBy::Assistant))->toHaveCount(1)
        ->and(wctMine($this->scene, $novakova['room'], InitiatedBy::Tradesman))->toBe([])
        ->and(wctOutbound($this->scene))->toHaveCount(2);
});
