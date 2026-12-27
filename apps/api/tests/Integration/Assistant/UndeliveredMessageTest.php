<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\Modes\Tradesman\Writing\TradesmanStops;
use App\Domain\Assistant\Modes\Tradesman\Writing\TradesmanWriting;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Outgoing\InstructedMessage\InstructedMessageChannel;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\CustomerCard\CustomerCard;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Invoice\InvoiceClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Quote\QuoteClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Rechecks\LostSupport\LostSupportRecheck;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyClaims;
use App\Domain\Assistant\Tools\SendCustomerTemplate\Guards\TemplateGuards;
use App\Domain\Assistant\Tools\WriteCustomer\Opening\OpeningCheck;
use App\Domain\Assistant\Tools\WriteCustomer\Resend\UndeliveredResend;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Company\Company;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\People\Actions\AddPersonIdentifier;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Actions\QueueMessage;
use App\Domain\Rooms\Outbound\FirstContact\FirstContact;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\Undelivered;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\InvoiceReminders;
use Tests\Support\Documents\Issuing;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Outbound\TestTransport;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\QuoteFollowUps;
use Tests\Support\Quotes;
use Tests\Support\Rooms;
use Tests\Support\Rules;

/*
 * Nedoručená zpráva zákazníkovi (#1592, story #37 UC-6) bez karty: změna stavu na `failed` budí myšlení nad místností
 * pro všechny kanály (podnět hlídá `CueingEventsTest`), složka nese, co nedošlo, proč a kudy jde člověku napsat, a Bára
 * zprávu pošle jiným kanálem stejnou cestou jako každou svou (`write_customer` s `channel`: dohody, strop, tiché hodiny,
 * kontrola tvrzení beze změny). Zakladatel 11. 12. 2026: „vzdy poslat na kontakt to nedava smysl jinak.“ Co s nedoručenou
 * udělá (jiný kanál, oznámení řemeslníkovi, otázka na kontakt), rozhodne model; kód nevybírá. Model je slepý fake.
 * Co o nedoručené zprávě nese složka, je v `UndeliveredInDossierTest`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | Hlídač: `write_customer` s `channel` email | zpráva po kontrole odejde e-mailem s původem `assistant`, nedoručená zůstane `failed` a ze složky zmizí |
 * | Hlídač: kanál, kterým teď nedojde (e-mail bez adresy) | odmítnutí s důvodem z `ChannelWish` a `OTHER_CHANNEL`, bez kontroly, nic neodejde |
 * | Hlídač: kanál, kterým teď nedojde (testovací e-mail nedoručí) | odmítnutí s důvodem z `ChannelWish` a `OTHER_CHANNEL`, bez kontroly, nic neodejde |
 * | Hlídač: kanál z volání u zákazníka „mluvím jen já“ | odmítnutí pojistky, bez kontroly, nic neodejde |
 * | Hlídač: SMS s představením už došla, e-mail ještě ne, `channel` email | první volání dostane větu o představení pro e-mail (`OpeningCheck`), po přepsání zpráva e-mailem |
 * | řemeslník: „pošli jí to e-mailem“, SMS s představením už jí došla, e-mail ještě ne | první volání dostane větu o představení pro e-mail (`OpeningCheck`), po přepsání zpráva e-mailem s původem `tradesman`; když nedojde, je ve složce s `author: assistant` |
 * | řemeslník: „Pošli jí to e-mailem.“ ve 21:00 / nad denním stropem (#2064, „Odejít hned, je to můj pokyn“) | `resend` odejde hned s původem `tradesman`; že je to pokyn, řekla kontrola |
 * | řemeslník napsal jen „Díky.“, ve 21:00 / nad denním stropem | karta z téhož znění, nic neodejde |
 * | řemeslník: „Pošli jí to e-mailem.“ a tutéž zprávu mezitím, co běží kontrola, pošle Hlídač | druhá neodejde, zákaznice ji dostane jednou |
 * | řemeslník: „Pošli jí to e-mailem.“, zákazník má zákaz kontaktu | odmítnuto, nic neodejde ani nečeká |
 * | Hlídač: `write_customer` s `resend` (ID ze složky) a `channel` email, dohoda „sama a dej vědět“ | tatáž zpráva e-mailem beze změny znění (text z volání se nebere), bez kontroly tvrzení, s jejím tématem; řemeslník dostane oznámení |
 * | nedoručená začínala oznámením AI | znovu se zařadí text bez něj; o oznámení v e-mailu rozhodne převzetí jednou |
 * | dohoda o zprávách „zeptej se“ | totéž znění čeká na souhlas řemeslníka s vybraným kanálem, nic neodejde (#1281 A4) |
 * | řemeslník znovu poslat nechtěl (zamítl) | další zamyšlení ji znovu nepředloží (`DECLINED`) |
 * | totéž, ale řemeslník si o ni pak v rozhovoru řekne / napíše jen „Díky.“ | předloží mu ji znovu / `DECLINED`: zamítnutí drží jen vlastní iniciativu |
 * | zákaz kontaktu | odmítnuto, nic neodejde ani se nepředloží |
 * | druhé `resend` téže zprávy (opakování čeká), opakování nedošlo ani e-mailem | odmítnuto, tatáž zpráva jinudy nejvýš jednou |
 * | nedoručená nese cenu nabídky, kterou řemeslník mezitím upravuje, nebo už poslal novou verzi | odmítnuto s důvodem, nic neodejde; bez úpravy odejde |
 * | totéž přes kartu, řemeslník nabídku upraví mezi kartou a souhlasem | zpráva se před odesláním stáhne; bez úpravy odejde |
 * | zpráva doručená, neznámá, psaná řemeslníkem, s odkazem, týmž kanálem, bez kanálu | odmítnuto s důvodem, nic neodejde |
 *
 * „Teď“ je pondělí 9. 11. 2026, okno firmy je otevřené od rána.
 */

uses(CleanDatabase::class);

const UNDELIVERED_TEXT = 'Dobrý den, posílám znovu: pan Hájek potřebuje fotky koupelny.';

beforeEach(function () {
    Outbound::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake([RunAssistantTurn::class, FillAccountGender::class, FillAccountNameForms::class]);
    Outbound::at('2026-11-09 10:00');
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** Myslící tah nad místností `$room` s odpověďmi `$replies`; vrátí model. @param list<Reply> $replies */
function undeliveredThought(Company $company, string $room, array $replies): FakeModel
{
    CompanyActions::run($company, new RecordCue('room', $room, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())));
    $model = FakeModel::swap($replies);
    // Složka tahu se skládá k jeho začátku: tah začne v čase testu, ne databáze.
    Turns::repairInserts();
    Turns::startAt(CarbonImmutable::now());
    Turns::run($company, $room, AssistantMode::Watcher);

    return $model;
}

/** @param array<string, mixed> $input */
function undeliveredWrite(array $input = []): Reply
{
    return Reply::withToolCall(WriteCustomerTool::NAME, ['text' => UNDELIVERED_TEXT, 'topic' => 'messages', 'channel' => 'email', ...$input], id: 'call_write');
}

/** `write_customer`, které pošle nedoručenou zprávu `$message` znovu; `text` z volání se nebere. @param array<string, mixed> $input */
function undeliveredResend(string $message, array $input = []): Reply
{
    $call = ['resend' => $message, 'channel' => 'email', 'topic' => 'messages', 'text' => 'Potvrzuji termín: ve čtvrtek v 10:00 přijde pan Hájek.', ...$input];

    return Reply::withToolCall(WriteCustomerTool::NAME, array_filter($call, fn (mixed $value) => $value !== null), id: 'call_resend');
}

/** Odpověď kontroly nad zprávou, která jde znovu: jen jestli je to pokyn, znění už jednou prošlo. */
function undeliveredVerdict(bool $instructed): Reply
{
    return Reply::withText(json_encode([InstructedMessageChannel::INSTRUCTED.ClaimCheck::REASON_SUFFIX => 'Podle tradesman_said.', InstructedMessageChannel::INSTRUCTED => $instructed], JSON_THROW_ON_ERROR));
}

/** Kolik kontrolních volání zahajované zprávy tah udělal. */
function undeliveredChecks(FakeModel $model): int
{
    return count(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === InitiatedMessageCheck::NAME));
}

/** @return list<RoomMessage> odchozí zprávy místnosti bez šablony */
function undeliveredOwn(Company $company, string $room): array
{
    return array_values(array_filter(Outbound::outgoing($company, $room), fn (RoomMessage $message) => $message->template === null));
}

/** Do místnosti `$room` už došla SMS s představením a pak jedna SMS nedošla; vrátí ID nedoručené. */
function undeliveredAfterOpening(Company $company, string $room): string
{
    Outbound::send($company, $room, new ReminderTemplate, InitiatedBy::Assistant);
    Outbound::dispatch('2026-11-09 10:05');

    return Undelivered::message($company, $room);
}

it('Hlídač pošle nedoručenou znovu e-mailem jako každou svou zprávu: po kontrole, s původem assistant; stará zůstane nedoručená', function () {
    [$company, $customer] = Undelivered::shop();
    $failed = Undelivered::message($company, $customer['room']);

    $model = undeliveredThought($company, $customer['room'], [undeliveredWrite(), ReplyTurns::checkPasses()]);
    $own = undeliveredOwn($company, $customer['room']);

    expect($own)->toHaveCount(1)
        ->and($own[0])->channel->toBe('email')->initiated_by->toBe(InitiatedBy::Assistant)->body->toBe(UNDELIVERED_TEXT)
        ->and(undeliveredChecks($model))->toBe(1)
        ->and(Outbound::message($company, $failed)->status)->toBe(OutboundStatus::Failed)
        ->and(Undelivered::items($company, $customer['room']))->toBe([]);
});

it('Hlídač chce kanál, kterým teď nedojde: odmítnutí s důvodem a co dál, bez kontroly, nic neodejde', function () {
    [$company, $customer] = Undelivered::shop(email: false);
    Undelivered::message($company, $customer['room']);
    // Testovací e-mail doručí komukoli; bez adresy tudy zpráva nedojde jako u skutečného (#1926).
    TestTransport::$reaches = false;

    $model = undeliveredThought($company, $customer['room'], [undeliveredWrite(), ReplyTurns::silent()]);
    [[$refusal, $isError]] = ReplyTurns::results($model);

    expect($refusal)->toStartWith('E-mailem teď zpráva nedojde')
        ->toEndWith('Nic neodešlo. Jde to jen: SMS. '.WriteCustomerTool::OTHER_CHANNEL)
        ->and($isError)->toBeTrue()
        ->and(undeliveredChecks($model))->toBe(0)
        ->and(undeliveredOwn($company, $customer['room']))->toBe([]);
});

it('Hlídač: kanál z volání pojistky neobejde, zákazníkovi „mluvím jen já“ nic neodejde', function () {
    [$company, $customer] = Undelivered::shop();
    Undelivered::message($company, $customer['room']);
    Outbound::silent($company, $customer['person']);

    $model = undeliveredThought($company, $customer['room'], [undeliveredWrite(), ReplyTurns::silent()]);
    [[, $isError]] = ReplyTurns::results($model);

    expect($isError)->toBeTrue()
        ->and(undeliveredChecks($model))->toBe(0)
        ->and(undeliveredOwn($company, $customer['room']))->toBe([]);
});

it('Hlídač: SMS s představením už došla, e-mailem ještě nic: věta o představení pro e-mail, po přepsání odejde', function () {
    [$company, $customer] = Undelivered::shop();
    undeliveredAfterOpening($company, $customer['room']);

    $model = undeliveredThought($company, $customer['room'], [
        undeliveredWrite(), undeliveredWrite(['text' => 'Posílám znovu: pan Hájek potřebuje fotky koupelny.']), ReplyTurns::checkPasses(),
    ]);
    $results = ReplyTurns::results($model);
    $own = undeliveredOwn($company, $customer['room']);

    expect($results[0][0])->toStartWith(Str::before(OpeningCheck::TEXT, '%s').$customer['room'].' začne představení. Před tvoji odpověď')
        ->and($results[0][1])->toBeTrue()
        ->and(undeliveredChecks($model))->toBe(1)
        ->and($own)->toHaveCount(1)
        ->and($own[0])->channel->toBe('email')->body->toEndWith('Posílám znovu: pan Hájek potřebuje fotky koupelny.');
});

it('řemeslník: „pošli jí to e-mailem“: představení podle e-mailu, kudy zpráva odejde, pak e-mailem s jeho původem', function () {
    TradesmanTurns::install();
    $scene = Appointments::scene();
    Rules::messagesDefault($scene->company);
    $person = People::create($scene->company, 'Jana Nováková', '+420777555444');
    $room = (string) Rooms::sms($scene->company, '+420777555444', 'Dobrý den, kdy se můžete podívat?')->roomId;
    People::run($scene->company, new AddPersonIdentifier($person, 'email', 'jana.novakova@example.cz'));
    // SMS s představením už jí došla; e-mailem jí Bára ještě nic neposlala, takže ho zpráva e-mailem začne.
    undeliveredAfterOpening($scene->company, $room);

    $model = TradesmanTurns::ask($scene, 'Novákové nedošla SMS, pošli jí to e-mailem.', [
        fn (Prompt $prompt): Reply => undeliveredWrite(['name' => 'Jana Nováková']),
        fn (Prompt $prompt): Reply => Reply::withToolCall(WriteCustomerTool::NAME, ['name' => 'Jana Nováková', 'text' => 'Posílám znovu: pan Hájek potřebuje fotky koupelny.', 'topic' => 'messages', 'channel' => 'email'], id: 'call_again'),
        ReplyTurns::checkPasses(), Reply::withText('Poslala jsem jí to e-mailem.'),
    ]);
    $results = ReplyTurns::results($model);
    $own = undeliveredOwn($scene->company, $room);

    expect($results[0][0])->toStartWith(Str::before(OpeningCheck::TEXT, '%s').$room.' začne představení. Před tvoji odpověď')
        ->and($results[1])->toBe([TradesmanWriting::SENT.CustomerCard::recipientNamed('Jana Nováková'), false])
        ->and($own)->toHaveCount(1)
        ->and($own[0])->channel->toBe('email')->initiated_by->toBe(InitiatedBy::Tradesman)->body->toBe('Posílám znovu: pan Hájek potřebuje fotky koupelny.');

    // Zpráva na jeho pokyn je Bářina: když nedojde, složka ji neoznačí jako „Píšu sám“.
    Dossiers::patchMessage($own[0]->id, ['status' => OutboundStatus::Failed->value, 'status_reason' => 'email_bounced']);
    expect(array_map(fn (array $item) => [$item['channel'], $item['author']], Undelivered::items($scene->company, $room)))->toBe([['sms', 'assistant'], ['email', 'assistant']]);
});

it('řemeslník o nedoručené zprávě mluví: na jeho pokyn odejde jinudy hned i ve 21:00 a nad stropem, bez pokynu čeká na jeho ano', function (string $at, bool $capped, bool $instructed) {
    TradesmanTurns::install();
    $scene = Appointments::scene();
    Rules::messagesDefault($scene->company);
    $person = People::create($scene->company, 'Jana Nováková', '+420777555444');
    $room = (string) Rooms::sms($scene->company, '+420777555444', 'Dobrý den, kdy se můžete podívat?')->roomId;
    People::run($scene->company, new AddPersonIdentifier($person, 'email', 'jana.novakova@example.cz'));
    foreach ($capped ? range(1, 3) : [] as $n) {
        $sent = Outbound::queued($scene->company, Outbound::send($scene->company, $room, new ReminderTemplate, InitiatedBy::Assistant));
        Outbound::dispatch("2026-11-09 10:0{$n}");
        // Jiné znění než nedoručená zpráva: tatáž zpráva jinudy smí nejvýš jednou.
        Dossiers::patchMessage($sent->id, ['body' => "Připomínka č. {$n}."]);
    }
    Outbound::at('2026-11-09 10:10');
    $failed = Outbound::queued($scene->company, Outbound::send($scene->company, $room, new ReminderTemplate, InitiatedBy::Tradesman))->id;
    Dossiers::patchMessage($failed, ['status' => OutboundStatus::Failed->value, 'status_reason' => 'undeliverable', 'channel' => 'sms']);
    BlindFake::knows($failed, 'nedoručená zpráva z přípravy testu');
    $now = Outbound::at($at);
    expect(CompanyContext::run($scene->company->id, fn () => app(TradesmanStops::class)->ownInitiative($room)))->toBe($capped ? TradesmanStops::CAP : TradesmanStops::QUIET);

    $model = TradesmanTurns::ask($scene, $instructed ? 'Pošli jí to e-mailem.' : 'Díky.', [
        undeliveredResend($failed, ['name' => 'Jana Nováková']), undeliveredVerdict($instructed), Reply::withText('Hotovo.'),
    ]);
    $emails = array_values(array_filter(undeliveredOwn($scene->company, $room), fn (RoomMessage $message) => $message->channel === 'email'));
    [$check] = ReplyTurns::checkCalls($model, InitiatedMessageCheck::NAME);
    $input = ReplyTurns::checkInput($check);
    $facts = array_column($input['facts'], 'content', 'kind');

    // Kontrola dostala znění, které jde znovu, jeho slova, příjemce a to, že zpráva nedošla; odpovídá jen na otázku po pokynu.
    expect(undeliveredChecks($model))->toBe(1)
        ->and(json_decode((string) $check->outputSchema?->schema, true, flags: JSON_THROW_ON_ERROR)['required'])->toBe([InstructedMessageChannel::INSTRUCTED.ClaimCheck::REASON_SUFFIX, InstructedMessageChannel::INSTRUCTED])
        ->and($input['reply'])->toBe('Připomínám nabídku na podlahu.')
        ->and($facts[ClaimCheck::UNDELIVERED_MESSAGE])->toBe(['failed_channel' => 'sms', 'channel' => 'email'])
        ->and($facts[ClaimCheck::TRADESMAN_SAID]['said'])->toBe($instructed ? 'Pošli jí to e-mailem.' : 'Díky.')
        ->and($facts[ClaimCheck::RECIPIENT]['name'])->toBe('Jana Nováková')
        ->and(ReplyTurns::results($model)[0])->toBe([($instructed ? TradesmanWriting::SENT : CustomerCard::PENDING).CustomerCard::recipientNamed('Jana Nováková'), false])
        ->and(Outbound::proposals($scene->company))->toHaveCount($instructed ? 0 : 1)
        ->and(array_map(fn (RoomMessage $message) => [$message->initiated_by, $message->body], $emails))->toBe($instructed ? [[InitiatedBy::Tradesman, 'Připomínám nabídku na podlahu.']] : []);
    if ($instructed) {
        // Odejde hned, ne až ráno v okně zpráv.
        Outbound::dispatch($now->addMinute()->setTimezone('Europe/Prague')->format('Y-m-d H:i'));
        expect(Outbound::message($scene->company, $emails[0]->id)->status)->toBe(OutboundStatus::Sent);
    }
})->with([
    've 21:00 na pokyn' => ['2026-11-09 21:00', false, true],
    've 21:00 bez pokynu' => ['2026-11-09 21:00', false, false],
    'nad denním stropem na pokyn' => ['2026-11-09 11:00', true, true],
    'nad denním stropem bez pokynu' => ['2026-11-09 11:00', true, false],
]);

it('tutéž nedoručenou zprávu poslal Hlídač, zatímco běžela kontrola: na jeho pokyn už podruhé neodejde', function () {
    TradesmanTurns::install();
    $scene = Appointments::scene();
    Rules::messagesDefault($scene->company);
    $person = People::create($scene->company, 'Jana Nováková', '+420777555444');
    $room = (string) Rooms::sms($scene->company, '+420777555444', 'Dobrý den, kdy se můžete podívat?')->roomId;
    People::run($scene->company, new AddPersonIdentifier($person, 'email', 'jana.novakova@example.cz'));
    $failed = Undelivered::message($scene->company, $room);
    BlindFake::knows($failed, 'nedoručená zpráva z přípravy testu');

    $model = TradesmanTurns::ask($scene, 'Pošli jí to e-mailem.', [
        undeliveredResend($failed, ['name' => 'Jana Nováková']),
        function () use ($scene, $room): Reply {
            // Totéž znění od Hlídače po čtení „ještě znovu nešla“ a před zařazením.
            expect(Outbound::send($scene->company, $room, new ReminderTemplate, InitiatedBy::Assistant)->ok())->toBeTrue();

            return undeliveredVerdict(true);
        },
        Reply::withText('Už k ní jde znovu.'),
    ]);
    $again = array_values(array_filter(Outbound::outgoing($scene->company, $room), fn (RoomMessage $message) => $message->id !== $failed));

    expect(ReplyTurns::results($model)[0])->toBe([sprintf(TradesmanWriting::NOT_SENT, QueueMessage::ALREADY_RESENT_REASON), true])
        ->and(array_map(fn (RoomMessage $message) => [$message->initiated_by, $message->body], $again))->toBe([[InitiatedBy::Assistant, 'Připomínám nabídku na podlahu.']]);
});

it('zákaz kontaktu platí i na jeho pokyn: nedoručená zpráva neodejde, nečeká a kontroly se nikdo neptá', function () {
    TradesmanTurns::install();
    $scene = Appointments::scene();
    Rules::messagesDefault($scene->company);
    $person = People::create($scene->company, 'Jana Nováková', '+420777555444');
    $room = (string) Rooms::sms($scene->company, '+420777555444', 'Dobrý den, kdy se můžete podívat?')->roomId;
    People::run($scene->company, new AddPersonIdentifier($person, 'email', 'jana.novakova@example.cz'));
    $failed = Undelivered::message($scene->company, $room);
    BlindFake::knows($failed, 'nedoručená zpráva z přípravy testu');
    CompanyActions::run($scene->company, new SetContactRefusal($person, true));

    $model = TradesmanTurns::ask($scene, 'Pošli jí to e-mailem.', [undeliveredResend($failed, ['name' => 'Jana Nováková']), Reply::withText('Nechce, abychom jí psali.')]);

    expect(ReplyTurns::results($model)[0])->toBe([TradesmanWriting::REFUSED, true])
        ->and(undeliveredChecks($model))->toBe(0)
        ->and(array_filter(undeliveredOwn($scene->company, $room), fn (RoomMessage $message) => $message->channel === 'email'))->toBe([])
        ->and(Outbound::proposals($scene->company))->toBe([]);
});

it('Hlídač pošle tutéž zprávu e-mailem: znění beze změny, text z volání se nebere, bez kontroly; řemeslník dostane oznámení', function () {
    [$company, $customer] = Undelivered::shop();
    $failed = Undelivered::message($company, $customer['room']);

    // Téma i znění jsou zprávy, ne volání: s tématem termínů z volání by dohoda „zeptej se“ zprávu zastavila.
    $model = undeliveredThought($company, $customer['room'], [undeliveredResend($failed, ['topic' => 'appointments'])]);
    $own = undeliveredOwn($company, $customer['room']);

    expect($own)->toHaveCount(1)
        ->and($own[0])->channel->toBe('email')->initiated_by->toBe(InitiatedBy::Assistant)->body->toBe('Připomínám nabídku na podlahu.')->topic->toBe('messages')
        ->and(undeliveredChecks($model))->toBe(0)
        ->and(array_map(fn ($card) => $card->type, Outbound::proposals($company)))->toBe([NoticeType::NAME])
        ->and(Outbound::message($company, $failed)->status)->toBe(OutboundStatus::Failed)
        ->and(Undelivered::items($company, $customer['room']))->toBe([]);
});

it('nedoručená začínala oznámením AI: znovu se zařadí text bez něj, e-mail ho při odeslání dostane jednou', function () {
    [$company, $customer] = Undelivered::shop();
    $failed = Undelivered::message($company, $customer['room']);
    $opening = CompanyContext::run($company->id, fn () => app(FirstContact::class)->disclosure(Outbound::message($company, $failed)));
    Dossiers::patchMessage($failed, ['ai_disclosure' => true, 'body' => "{$opening} Připomínám nabídku na podlahu."]);

    undeliveredThought($company, $customer['room'], [undeliveredResend($failed)]);
    $queued = undeliveredOwn($company, $customer['room'])[0]->body;
    Outbound::dispatch('2026-11-09 10:10');

    expect($queued)->toBe('Připomínám nabídku na podlahu.')
        ->and(undeliveredOwn($company, $customer['room'])[0]->body)->toBe("{$opening} Připomínám nabídku na podlahu.");
});

it('zákaz kontaktu nedoručenou zprávu znovu nepustí ani nepředloží', function () {
    [$company, $customer] = Undelivered::shop();
    $failed = Undelivered::message($company, $customer['room']);
    CompanyActions::run($company, new SetContactRefusal($customer['person'], true));

    $model = undeliveredThought($company, $customer['room'], [undeliveredResend($failed), ReplyTurns::silent()]);

    expect(ReplyTurns::results($model)[0])->toBe([TemplateGuards::REFUSED, true])
        ->and(undeliveredOwn($company, $customer['room']))->toBe([])
        ->and(Outbound::proposals($company))->toBe([]);
});

it('dohoda „zeptej se“: nedoručená zpráva čeká beze změny znění na souhlas řemeslníka, s kanálem z volání', function () {
    [$company, $customer] = Undelivered::shop(level: 'ask');
    $failed = Undelivered::message($company, $customer['room']);

    $model = undeliveredThought($company, $customer['room'], [undeliveredResend($failed)]);
    [$card] = Outbound::proposals($company);

    expect(undeliveredChecks($model))->toBe(0)
        ->and(undeliveredOwn($company, $customer['room']))->toBe([])
        ->and($card->payload['command']['input'])->toMatchArray(['channel' => 'email', 'initiated_by' => InitiatedBy::Tradesman->value])
        ->and($card->payload['command']['input']['reply']['text'])->toBe('Připomínám nabídku na podlahu.');
});

it('řemeslník nedoručenou zprávu znovu poslat nechtěl: další zamyšlení mu ji nepředloží', function () {
    [$company, $customer] = Undelivered::shop(level: 'ask');
    $failed = Undelivered::message($company, $customer['room']);
    Outbound::at('2026-11-09 10:05');
    undeliveredThought($company, $customer['room'], [undeliveredResend($failed)]);
    Proposals::answer($company, Proposals::tradesman($company), Outbound::proposals($company)[0]->id, ['decision' => 'decline']);
    Turns::drainEvents();

    $model = undeliveredThought($company, $customer['room'], [undeliveredResend($failed), ReplyTurns::silent()]);

    expect(ReplyTurns::results($model)[0])->toBe([UndeliveredResend::DECLINED, true])
        ->and(Outbound::proposals($company))->toHaveCount(1)
        ->and(undeliveredOwn($company, $customer['room']))->toBe([]);
});

it('zamítnutou nedoručenou zprávu Bára připraví znovu jen na pokyn řemeslníka: zamítnutí drží její iniciativu', function (bool $instructed) {
    TradesmanTurns::install();
    $scene = Appointments::scene();
    Rules::agree($scene->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'ask', 'area' => 'messages']);
    $person = People::create($scene->company, 'Jana Nováková', '+420777555444');
    $room = (string) Rooms::sms($scene->company, '+420777555444', 'Dobrý den, kdy se můžete podívat?')->roomId;
    People::run($scene->company, new AddPersonIdentifier($person, 'email', 'jana.novakova@example.cz'));
    $failed = Undelivered::message($scene->company, $room);
    BlindFake::knows($failed, 'nedoručená zpráva z přípravy testu');
    Outbound::at('2026-11-09 10:05');
    undeliveredThought($scene->company, $room, [undeliveredResend($failed)]);
    Proposals::answer($scene->company, $scene->workerId, Outbound::proposals($scene->company)[0]->id, ['decision' => 'decline']);
    Turns::drainEvents();
    Outbound::at('2026-11-09 10:10');

    $model = TradesmanTurns::ask($scene, $instructed ? 'Pošli to Novákové přece jen e-mailem.' : 'Díky.', [
        undeliveredResend($failed, ['name' => 'Jana Nováková']), undeliveredVerdict($instructed), Reply::withText('Dobře.'),
    ]);

    expect(ReplyTurns::results($model)[0])->toBe($instructed ? [CustomerCard::PENDING.CustomerCard::recipientNamed('Jana Nováková'), false] : [UndeliveredResend::DECLINED, true])
        ->and(array_map(fn (Proposal $card) => $card->status, Outbound::proposals($scene->company)))->toBe($instructed ? [ProposalStatus::Answered, ProposalStatus::Pending] : [ProposalStatus::Answered]);
})->with(['na pokyn' => [true], 'bez pokynu' => [false]]);

it('tatáž zpráva jinudy nejvýš jednou: druhé resend odmítne, i když opakování e-mailem nedošlo', function () {
    [$company, $customer] = Undelivered::shop();
    $failed = Undelivered::message($company, $customer['room']);
    undeliveredThought($company, $customer['room'], [undeliveredResend($failed)]);
    $copy = undeliveredOwn($company, $customer['room'])[0]->id;

    $waiting = undeliveredThought($company, $customer['room'], [undeliveredResend(Rules::refused($failed)), ReplyTurns::silent()]);
    Dossiers::patchMessage($copy, ['status' => OutboundStatus::Failed->value, 'status_reason' => 'email_bounced']);
    $again = undeliveredThought($company, $customer['room'], [undeliveredResend($failed), undeliveredResend($copy, ['channel' => 'sms']), ReplyTurns::silent()]);

    expect(ReplyTurns::results($waiting)[0])->toBe([UndeliveredResend::NOT_UNDELIVERED, true])
        ->and(array_slice(ReplyTurns::results($again), 0, 2))->toBe([[UndeliveredResend::NOT_RESENDABLE, true], [UndeliveredResend::NOT_RESENDABLE, true]])
        ->and(undeliveredOwn($company, $customer['room']))->toHaveCount(1);
});

// Zakladatel 25. 12. 2026: „Bez ceny, starší karta neprojde (Doporučeno)“: stará cena neodejde ani jiným kanálem.
it('nedoručená s cenou nabídky: jiným kanálem odejde, jen dokud cena platí', function (Closure $change, ?string $lost) {
    [$company, $customer] = Undelivered::shop();
    $quote = (string) CompanyActions::run($company, new CreateQuote(Jobs::create($company, $customer['person']), Quotes::content()))->data['quote_id'];
    expect(Quotes::run($company, SendQuote::direct($quote, 1))->ok())->toBeTrue();
    $failed = Undelivered::message($company, $customer['room']);
    Dossiers::patchMessage($failed, ['body' => 'Nabídka vychází na 7 000 Kč s platností do 5. prosince.', 'claims' => [['kind' => 'quote', 'quote_id' => $quote, 'stated' => ['total' => '7 000 Kč', 'valid_until' => '2026-12-05']]]]);
    $change($company, $quote);

    $model = undeliveredThought($company, $customer['room'], [undeliveredResend($failed), ...($lost === null ? [] : [ReplyTurns::silent()])]);

    expect(array_map(fn (RoomMessage $message) => $message->body, undeliveredOwn($company, $customer['room'])))->toBe($lost === null ? ['Nabídka vychází na 7 000 Kč s platností do 5. prosince.'] : []);
    if ($lost !== null) {
        expect(ReplyTurns::results($model)[0])->toBe([sprintf(UndeliveredResend::OUTDATED, $lost), true]);
    }
})->with([
    'nabídka beze změny' => [fn () => null, null],
    'řemeslník ji upravuje' => [fn (Company $company, string $quote) => QuoteFollowUps::unsentRevision($company, $quote), QuoteClaim::OUTDATED],
    'odešla nová verze' => [function (Company $company, string $quote) {
        QuoteFollowUps::unsentRevision($company, $quote);
        expect(Quotes::run($company, SendQuote::direct($quote, 3))->ok())->toBeTrue();
    }, ReplyClaims::NO_LONGER_HOLDS],
]);

// Zakladatel 25. 12. 2026 k faktuře (#2448): „Stejně jako u nabídky (Doporučeno)“.
it('nedoručená se zůstatkem faktury: jiným kanálem odejde, jen dokud zůstatek platí', function (?int $paid) {
    [$company, $customer] = Undelivered::shop();
    Issuing::bankAccount($company);
    $invoice = InvoiceReminders::issued($company, Jobs::create($company, $customer['person']));
    $failed = Undelivered::message($company, $customer['room']);
    Dossiers::patchMessage($failed, ['body' => 'Faktura 2026000001 je na 12 400 Kč.', 'claims' => [['kind' => 'invoice', 'invoice_id' => $invoice, 'stated' => ['outstanding' => '12 400 Kč']]]]);
    if ($paid !== null) {
        expect(CompanyActions::run($company, new RecordManualPayment($invoice, $paid), actor: Outbound::tradesman($company))->ok())->toBeTrue();
    }

    $model = undeliveredThought($company, $customer['room'], [undeliveredResend($failed), ...($paid === null ? [] : [ReplyTurns::silent()])]);

    expect(array_map(fn (RoomMessage $message) => $message->body, undeliveredOwn($company, $customer['room'])))->toBe($paid === null ? ['Faktura 2026000001 je na 12 400 Kč.'] : []);
    if ($paid !== null) {
        expect(ReplyTurns::results($model)[0])->toBe([sprintf(UndeliveredResend::OUTDATED, InvoiceClaim::OUTDATED), true]);
    }
})->with(['beze změny' => [null], 'zapsaná platba' => [500000]]);

// Zakladatel 25. 12. 2026: „Neposlat a říct Vám to (Doporučeno)“: tvrzení jde s kartou až ke zprávě a cena se ověří před odesláním.
it('nedoručená s cenou nabídky přes kartu: po schválení odejde, jen když řemeslník nabídku mezitím nezměnil', function (bool $edited, OutboundStatus $status, ?string $reason) {
    [$company, $customer] = Undelivered::shop(level: 'ask');
    $quote = (string) CompanyActions::run($company, new CreateQuote(Jobs::create($company, $customer['person']), Quotes::content()))->data['quote_id'];
    expect(Quotes::run($company, SendQuote::direct($quote, 1))->ok())->toBeTrue();
    $failed = Undelivered::message($company, $customer['room']);
    Dossiers::patchMessage($failed, ['body' => 'Nabídka vychází na 7 000 Kč s platností do 5. prosince.', 'claims' => [['kind' => 'quote', 'quote_id' => $quote, 'stated' => ['total' => '7 000 Kč', 'valid_until' => '2026-12-05']]]]);
    undeliveredThought($company, $customer['room'], [undeliveredResend($failed)]);
    [$card] = Outbound::proposals($company);
    if ($edited) {
        QuoteFollowUps::unsentRevision($company, $quote);
    }

    Proposals::answer($company, Proposals::tradesman($company), $card->id, ['decision' => 'approve']);
    Turns::drainEvents();
    Outbound::dispatch('2026-11-09 10:20');
    [$sent] = undeliveredOwn($company, $customer['room']);

    expect($sent)->channel->toBe('email')->status->toBe($status)->status_reason->toBe($reason);
})->with([
    'nabídka beze změny' => [false, OutboundStatus::Sent, null],
    'řemeslník ji upravuje' => [true, OutboundStatus::Withdrawn, LostSupportRecheck::NAME],
]);

it('znovu jen nedoručenou zprávu Báry bez odkazu jiným kanálem: jinak odmítnutí s důvodem, nic neodejde', function (Closure $change, array $input, string $text) {
    [$company, $customer] = Undelivered::shop();
    $failed = Undelivered::message($company, $customer['room']);
    $input = [...$input, ...($change($failed) ?? [])];

    $model = undeliveredThought($company, $customer['room'], [undeliveredResend(Rules::refused($failed), $input), ReplyTurns::silent()]);

    expect(ReplyTurns::results($model)[0])->toBe([$text, true])
        ->and(undeliveredChecks($model))->toBe(0)
        ->and(undeliveredOwn($company, $customer['room']))->toBe([]);
})->with([
    'doručená' => [fn (string $id) => Dossiers::patchMessage($id, ['status' => OutboundStatus::Sent->value, 'status_reason' => null]), [], UndeliveredResend::NOT_UNDELIVERED],
    'neznámá' => [fn () => ['resend' => Rules::refused((string) Str::uuid7())], [], UndeliveredResend::NOT_UNDELIVERED],
    'psal ji řemeslník' => [fn (string $id) => Dossiers::patchMessage($id, ['author_kind' => 'tradesman']), [], UndeliveredResend::NOT_RESENDABLE],
    's odkazem' => [fn (string $id) => Dossiers::patchMessage($id, ['link_kind' => 'portal', 'link_ref' => (string) Str::uuid7()]), [], UndeliveredResend::NOT_RESENDABLE],
    'týmž kanálem' => [fn () => null, ['channel' => 'sms'], UndeliveredResend::OTHER_CHANNEL],
    'bez kanálu' => [fn () => null, ['channel' => null], UndeliveredResend::OTHER_CHANNEL],
    'kanálem, kterým teď nedojde' => [function () {
        TestTransport::$reaches = false;
    }, [], 'E-mailem teď zpráva nedojde: buď na to není zapsaný kontakt, nebo tudy zprávy neodcházejí. Nic neodešlo. Jde to jen: SMS. '.WriteCustomerTool::OTHER_CHANNEL],
]);
