<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\Text;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Assistant\Tools\CancelAppointment\CancelAppointmentTool;
use App\Domain\Assistant\Tools\DraftCustomerMessage\Dictation\DictationCheck;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\AcceptedTime\AcceptedTimeClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Agreement\AgreementClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Appointment\AppointmentClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKind;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKinds;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\CorrectsMessage\CorrectsMessageClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\DatedTopic\DatedTopicClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\FreeWindow\FreeWindowClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Handoff\HandoffClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Info\InfoClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Invoice\InvoiceClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\InvoiceLines\InvoiceLinesClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Price\PriceClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\PublicProfile\PublicProfileClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Quote\QuoteClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\QuoteAcceptanceLink\QuoteAcceptanceLinkClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\RelayedDiscount\RelayedDiscountClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\RelayedTerms\RelayedTermsClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Slot\SlotClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\TradesmanSaid\TradesmanSaidClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyClaims;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Assistant\Tools\RescheduleAppointment\RescheduleAppointmentTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Events\EventConsumers;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Tenancy\UserContext;
use App\Support\Time\SpokenTime;
use App\Support\Time\Timezone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Conversations;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Tvrzení `tradesman_said` (#181, návrh §2.2 V2): zpráva zákazníkovi z nástroje termínu na pokyn řemeslníka stojí na jeho
 * zprávách a kontrolní volání ji porovná s tím, co řekl. Vozidlem je zrušení termínu (`cancel_appointment`); zprávu
 * zákazníkovi z rozhovoru jinak píše jediný nástroj `write_customer` s odkazem `tradesman_message_ids` (#2064,
 * `WriteCustomerTradesmanSaidTest`). Šev tahu řemeslníka s falešným modelem: co kontrola najde, kartu nezaloží; zákazník
 * dostane jen schválený text a jeho pokyn nikdy; opora je jen zpráva řemeslníka v jeho rozhovoru a jeho firmě. Kvalitu
 * kontroly na skutečném modelu měří eval (TODO(#746)).
 */

uses(CleanDatabase::class);

afterEach(fn () => Outbound::resetClock());

beforeEach(function () {
    TradesmanTurns::install();
    Outbound::registerTestModules();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    Queue::fake();
    $this->scene = Appointments::scene();
    $this->agreedId = $this->scene->agreed(Appointments::slot('2026-11-11 09:00'));
    HoldTurns::consumers();
    saidDrain();
    BlindFake::knows($this->agreedId, 'termín z přípravy testu; čtení dne, ze kterého by ho Bára měla, test vynechává');
    People::create($this->scene->company, 'Jana Nováková', '+420777555444');
    $received = Rooms::sms($this->scene->company, '+420777555444', 'Kdy dorazíte?');
    $this->room = (string) $received->roomId;
    $this->roomMessage = (string) $received->messageId;
    saidDrain();
});

const SAID_INSTRUCTION = 'Nováka ve středu zruš, nestihnu to.';

const SAID_TEXT = 'Dobrý den, pan Hájek {time:1} bohužel nestihne, termín ruší.';

function saidDrain(): void
{
    do {
        $processed = app(EventConsumers::class)->run();
    } while ($processed > 0);
}

/**
 * Zrušení termínu scény se zprávou: tvrzení dodá `$claims` až v čase volání (ID vzniknou, až řemeslník napíše); `$said`
 * je jeho slovo z tohoto tahu.
 *
 * @param  Closure(): list<array<string, mixed>>  $claims
 */
function saidCall(Closure $claims, string $text = SAID_TEXT, string $id = 'call_cancel', string $said = 'zruš'): Closure
{
    return fn () => Reply::withToolCall(CancelAppointmentTool::NAME, ['said' => $said, 'appointment_id' => test()->agreedId, 'text' => $text, 'claims' => $claims()], id: $id);
}

/** Zpráva `$text` s časem rušeného termínu, jak odejde zákazníkovi. */
function saidFilled(string $text = SAID_TEXT): string
{
    return str_replace('{time:1}', SpokenTime::on(Appointments::at('2026-11-11 09:00'), Timezone::fromName(Appointments::TIMEZONE)), $text);
}

/** Tvrzení o poslední zprávě řemeslníka scény, až v čase volání. */
function saidClaims(Appointments $scene): Closure
{
    return fn () => TradesmanTurns::saidClaims($scene);
}

/**
 * Data, která dostala kontrolní volání proti diktátu, v pořadí volání.
 *
 * @return list<array<string, mixed>>
 */
function saidChecks(FakeModel $model): array
{
    $checks = array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === InitiatedMessageCheck::NAME);

    return array_values(array_map(fn (Prompt $prompt) => json_decode(explode("\n", $prompt->messages[0]->content[0]->text, 2)[1], true, flags: JSON_THROW_ON_ERROR), $checks));
}

/**
 * Opory z prvního kontrolního volání bez času jeho slov (`at` hlídá `AppointmentTimeGroundingTest`).
 *
 * @return list<array<string, mixed>>
 */
function saidWords(FakeModel $model): array
{
    return array_values(array_map(fn (array $fact) => array_diff_key($fact['content'], ['at' => true]), array_filter(saidChecks($model)[0]['facts'], fn (array $fact) => $fact['kind'] === ClaimCheck::TRADESMAN_SAID)));
}

/**
 * Výsledky volání nástroje, jak je dostal model, bez poznámky tahu o zbývajících voláních a bez věty o čekajícím kroku.
 *
 * @return list<string>
 */
function saidResults(FakeModel $model): array
{
    $turn = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose !== InitiatedMessageCheck::NAME));

    return array_map(fn (Prompt $prompt) => ReplyTurns::withoutCardId(explode("\n\nV tomto tahu", array_last($prompt->messages)->content[0]->content)[0]), array_slice($turn, 1));
}

/** @return list<array<string, mixed>> */
function saidCards(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => DB::table('proposals')->where('type', 'approval')->orderBy('created_at')->get()->map(fn (object $card) => (array) $card)->all());
}

/** @return list<string> těla odchozích zpráv firmy */
function saidOutbound(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => RoomMessage::query()->where('direction', MessageDirection::Outbound)->pluck('body')->all());
}

it('pokyn: kontrola dostane zprávu a jeho slova, karta má jen zprávu a zákazník po schválení dostane jen ji', function () {
    $model = TradesmanTurns::ask($this->scene, SAID_INSTRUCTION, [saidCall(saidClaims($this->scene)), ReplyTurns::checkPasses(), Reply::withText('Mám to nachystané.')]);
    saidDrain();
    $entry = TradesmanTurns::lastSaid($this->scene);
    $card = saidCards($this->scene)[0];

    expect(json_decode(Turns::inputsOf($model->prompts()[0]), true, flags: JSON_THROW_ON_ERROR)[0]['id'])->toBe($entry)
        ->and(saidChecks($model))->toHaveCount(1)
        // Tvar zahajované zprávy (jedna kontrola, #2064): text, žádná tvrzení s frázemi, jeho slova mezi podklady.
        ->and(array_intersect_key(saidChecks($model)[0], ['reply' => true, 'claims' => true]))->toBe(['reply' => SAID_TEXT, 'claims' => []])
        ->and(saidWords($model))->toBe([['said' => SAID_INSTRUCTION]])
        ->and(saidResults($model))->toBe([CancelAppointmentTool::READY])
        ->and(saidOutbound($this->scene))->toBe([])
        ->and($card['payload'])->not->toContain('nestihnu')->not->toContain('zruš,');

    Proposals::answer($this->scene->company, $this->scene->workerId, (string) $card['id'], ['decision' => 'approve']);
    saidDrain();

    expect(saidOutbound($this->scene))->toBe([saidFilled()]);
});

it('co řemeslník neřekl, kontrola zastaví: karta nevznikne a model dostane nález; opravená zpráva kartu založí', function () {
    $model = TradesmanTurns::ask($this->scene, SAID_INSTRUCTION, [
        saidCall(saidClaims($this->scene), 'Dobrý den, pan Hájek {time:1} bohužel nestihne, oprava vyjde na 5 000 Kč.', 'call_1'),
        ReplyTurns::checkFinds('oprava vyjde na 5 000 Kč'),
        saidCall(saidClaims($this->scene), SAID_TEXT, 'call_2'),
        ReplyTurns::checkPasses(),
        Reply::withText('Mám to nachystané.'),
    ]);
    saidDrain();

    expect(saidResults($model))->toBe(['Nic se nepřipravilo. Tohle ve zprávě řemeslník neřekl: „oprava vyjde na 5 000 Kč“: nemá oporu. Oprav to a zavolej nástroj znovu, nebo se ho zeptej.', CancelAppointmentTool::READY])
        ->and(saidCards($this->scene))->toHaveCount(1)
        ->and(saidCards($this->scene)[0]['payload'])->toContain(json_encode(saidFilled(), JSON_UNESCAPED_UNICODE))->not->toContain('5 000')
        ->and(saidOutbound($this->scene))->toBe([]);
});

it('bez tvrzení zpráva nevznikne a kontrola se ani nevolá', function () {
    $model = TradesmanTurns::ask($this->scene, SAID_INSTRUCTION, [saidCall(fn () => []), Reply::withText('Nejde to.')]);
    saidDrain();

    // Prázdné tvrzení zastaví schéma nástroje; nástroj by ho odmítl i sám (`DictationCheck::NO_DICTATION`).
    expect(saidResults($model)[0])->toStartWith('Vstup nástroje neodpovídá schématu, nic se neprovedlo.')
        ->and(saidChecks($model))->toBe([])
        ->and(saidCards($this->scene))->toBe([]);
});

it('hranice: oporou je jen zpráva řemeslníka v jeho rozhovoru a firmě; cizí i podvržené ID dopadne stejně a kontrola neběží', function (Closure $entryOf) {
    $id = $entryOf($this->scene);
    BlindFake::knows($id, 'schválně podvržené ID zprávy (cizí firma, kolega, Bára, neexistující): test hlídá, že opora neprojde');
    $model = TradesmanTurns::ask($this->scene, SAID_INSTRUCTION, [saidCall(fn () => [['kind' => TradesmanSaidClaim::NAME, 'conversation_entry_id' => $id]]), Reply::withText('Nejde to.')]);
    saidDrain();

    expect(saidResults($model))->toBe(['Nic se nepřipravilo. Tvrzení 1 nemá oporu: dej id jeho zprávy, ve které ti to řekl. Oprav to a zavolej nástroj znovu, nebo se ho zeptej.'])
        ->and(saidChecks($model))->toBe([])
        ->and(saidCards($this->scene))->toBe([])
        ->and(saidOutbound($this->scene))->toBe([]);
})->with([
    'zpráva řemeslníka jiné firmy' => [function (Appointments $scene): string {
        $other = Appointments::scene(Companies::create('Novák instalace'), '602333444');
        $id = (string) Str::uuid7();
        Conversations::append($other->tradesman(), $other->workerId, 'text_user', ['text' => SAID_INSTRUCTION], entryId: $id);

        return $id;
    }],
    'zpráva kolegy z téže firmy' => [function (Appointments $scene): string {
        $colleague = Companies::user();
        Companies::addMember($scene->company, $colleague);
        $id = (string) Str::uuid7();
        Conversations::append(Actor::tradesman($scene->company->id, $colleague->id), $colleague->id, 'text_user', ['text' => SAID_INSTRUCTION], entryId: $id);

        return $id;
    }],
    'odpověď Báry v jeho rozhovoru' => [function (Appointments $scene): string {
        $id = (string) Str::uuid7();
        Conversations::append(Actor::system($scene->company->id), $scene->workerId, 'text_assistant', ['text' => 'Přijdeš v úterý v devět.'], entryId: $id);

        return $id;
    }],
    'ID, které neexistuje' => [fn (): string => (string) Str::uuid7()],
    'ID, které není UUID' => [fn (): string => 'entry-1'],
]);

it('o starší zprávu z historie se opřít smí: historie nese id jen u zpráv řemeslníka a kontrola dostane obě v pořadí', function () {
    TradesmanTurns::ask($this->scene, 'Novákovi ve středu nestihnu.', [Reply::withText('Mám mu termín zrušit?')]);
    $older = TradesmanTurns::lastSaid($this->scene);
    $claims = fn () => [['kind' => TradesmanSaidClaim::NAME, 'conversation_entry_id' => $older], ['kind' => TradesmanSaidClaim::NAME, 'conversation_entry_id' => TradesmanTurns::lastSaid($this->scene)]];

    $model = TradesmanTurns::ask($this->scene, 'Jo, zruš.', [saidCall($claims), ReplyTurns::checkPasses(), Reply::withText('Mám to nachystané.')]);
    saidDrain();
    $system = $model->prompts()[0]->system;
    $history = TradesmanTurns::subject($system)['conversation']['history'];

    expect(array_map(fn (array $entry) => [$entry['author'], $entry['id'] ?? null], $history))->toBe([['tradesman', $older], ['assistant', null]])
        ->and(array_column(saidWords($model), 'said'))->toBe(['Novákovi ve středu nestihnu.', 'Jo, zruš.'])
        ->and(saidCards($this->scene))->toHaveCount(1);
});

it('pokusy mají strop: po třetím neúspěchu Bára dostane pokyn to nezkoušet a čtvrté volání kontrolu nevolá', function () {
    $finds = fn (int $n) => [saidCall(saidClaims($this->scene), 'Dobrý den, pan Hájek {time:1} nestihne, přijde zítra.', "call_{$n}"), ReplyTurns::checkFinds('zítra')];
    $model = TradesmanTurns::ask($this->scene, SAID_INSTRUCTION, [...$finds(1), ...$finds(2), ...$finds(3), saidCall(saidClaims($this->scene), SAID_TEXT, 'call_4'), Reply::withText('Nesedí mi to.')]);
    saidDrain();
    $results = saidResults($model);

    expect(saidChecks($model))->toHaveCount(3)
        ->and($results[1])->toEndWith('Oprav to a zavolej nástroj znovu, nebo se ho zeptej.')
        ->and($results[2])->toBe(DictationCheck::GAVE_UP.' Tohle ve zprávě řemeslník neřekl: „zítra“: '.ReplyTurns::FINDING_REASON.'.')
        ->and($results[3])->toBe(DictationCheck::GAVE_UP)
        ->and(saidCards($this->scene))->toBe([]);
});

it('strop pokusů je společný všem nástrojům termínů v tahu: nález u přesunu a dva u zrušení a Bára dostane pokyn to nezkoušet (#2064)', function () {
    $cancel = fn (int $n) => [saidCall(saidClaims($this->scene), 'Dobrý den, pan Hájek {time:1} nestihne, přijde zítra.', "call_{$n}"), ReplyTurns::checkFinds('zítra')];
    $move = fn () => Reply::withToolCall(RescheduleAppointmentTool::NAME, [
        'said' => 'zruš', 'appointment_id' => $this->agreedId, 'parts' => [['date' => '2026-11-12', 'from_time' => '10:00', 'to_time' => null]],
        'text' => 'Dobrý den, pan Hájek by termín přesunul na zítra, hodilo by se vám {time:1}?', 'claims' => TradesmanTurns::saidClaims($this->scene),
    ], id: 'call_move');
    $model = TradesmanTurns::ask($this->scene, SAID_INSTRUCTION, [$move, ReplyTurns::checkFinds('zítra'), ...$cancel(1), ...$cancel(2), Reply::withText('Nesedí mi to.')]);
    saidDrain();

    expect(saidChecks($model))->toHaveCount(3)
        ->and(saidResults($model)[2])->toStartWith(DictationCheck::GAVE_UP)
        ->and(saidCards($this->scene))->toBe([]);
});

it('pokusy došlé formálními chybami: Bára dostane skutečný důvod, ne že řemeslník něco neřekl (review #2172 L2)', function () {
    $foreign = (string) Str::uuid();
    BlindFake::knows($foreign, 'schválně neexistující ID zprávy: test hlídá důvod po vyčerpání formálních pokusů');
    $wrong = fn (int $n) => saidCall(fn () => [['kind' => TradesmanSaidClaim::NAME, 'conversation_entry_id' => $foreign]], id: "call_{$n}");
    $model = TradesmanTurns::ask($this->scene, SAID_INSTRUCTION, [$wrong(1), $wrong(2), $wrong(3), Reply::withText('Nepovedlo se mi to.')]);
    saidDrain();

    expect(saidResults($model)[2])->toBe(DictationCheck::GAVE_UP.' Tvrzení 1 nemá oporu: dej id jeho zprávy, ve které ti to řekl.')
        ->and(DictationCheck::GAVE_UP)->toContain('důvod je ve výsledcích těchto pokusů')->not->toContain('co ze zprávy nešlo opřít')
        ->and(saidChecks($model))->toBe([])
        ->and(saidCards($this->scene))->toBe([]);
});

it('#1733 tvrzení bez id jeho zprávy je formální chyba a pokus na nález neubírá: po ní dva nálezy a platný návrh kartu založí', function () {
    $foreign = (string) Str::uuid();
    BlindFake::knows($foreign, 'schválně neexistující ID zprávy: test hlídá formální chybu před nálezy');
    $finds = fn (int $n) => [saidCall(saidClaims($this->scene), 'Dobrý den, pan Hájek {time:1} nestihne, přijde zítra.', "call_{$n}"), ReplyTurns::checkFinds('zítra')];
    $model = TradesmanTurns::ask($this->scene, SAID_INSTRUCTION, [
        saidCall(fn () => [['kind' => TradesmanSaidClaim::NAME, 'conversation_entry_id' => $foreign]], id: 'call_0'),
        ...$finds(1), ...$finds(2),
        saidCall(saidClaims($this->scene), SAID_TEXT, 'call_3'), ReplyTurns::checkPasses(),
        Reply::withText('Mám to nachystané.'),
    ]);
    saidDrain();
    $results = saidResults($model);

    expect($results[0])->toStartWith('Nic se nepřipravilo. Tvrzení 1 nemá oporu')
        ->and($results[2])->toEndWith('Oprav to a zavolej nástroj znovu, nebo se ho zeptej.')
        ->and($results[3])->toBe(CancelAppointmentTool::READY)
        ->and(saidChecks($model))->toHaveCount(3)
        ->and(saidCards($this->scene))->toHaveCount(1);
});

it('strany: tvrzení je jen ve zprávě nástroje termínu na pokyn řemeslníka, odpověď zákazníkovi ho nezná a bez rozhovoru tahu oporu nemá', function () {
    $tools = app(TurnTools::class);
    $kinds = app(ClaimKinds::class);
    Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => SAID_INSTRUCTION]);
    $claim = ['kind' => TradesmanSaidClaim::NAME, 'conversation_entry_id' => TradesmanTurns::lastSaid($this->scene)];
    $support = fn () => $kinds->onSide(TradesmanSaidClaim::NAME, tradesman: true)?->support($claim, new ScriptContent([], [], [], [], []));

    expect($tools->get(CancelAppointmentTool::NAME)->definition()->parametersSchema)->toContain(TradesmanSaidClaim::NAME)
        ->and($tools->get(ReplyCustomerTool::NAME)->definition()->parametersSchema)->not->toContain(TradesmanSaidClaim::NAME)
        ->and($kinds->onSide(TradesmanSaidClaim::NAME, tradesman: false))->toBeNull()
        ->and(array_map(fn (ClaimKind $kind) => $kind::class, $kinds->side(tradesman: true)))->toBe([TradesmanSaidClaim::class])
        // Strana zákazníka je výčtem: nový druh bez značky `ForTradesman` tu neprojde potichu, musí stát vědomě na jedné straně.
        ->and(array_map(fn (ClaimKind $kind) => $kind::class, $kinds->side(tradesman: false)))->toBe([
            InfoClaim::class, PublicProfileClaim::class, PriceClaim::class, SlotClaim::class, FreeWindowClaim::class, AppointmentClaim::class,
            AcceptedTimeClaim::class, QuoteClaim::class, QuoteAcceptanceLinkClaim::class, InvoiceClaim::class, InvoiceLinesClaim::class, DatedTopicClaim::class, HandoffClaim::class, RelayedTermsClaim::class, RelayedDiscountClaim::class, CorrectsMessageClaim::class,
            AgreementClaim::class,
        ])
        // Tah zákazníka běží bez rozhovoru řemeslníka: opora není ani u jeho skutečné zprávy.
        ->and(CompanyContext::run($this->scene->company->id, $support))->toBeNull()
        ->and(array_diff_key(UserContext::run($this->scene->workerId, fn () => CompanyContext::run($this->scene->company->id, $support)) ?? [], ['at' => true]))->toBe(['said' => SAID_INSTRUCTION]);
});

it('odpověď zákazníkovi tvrzení řemeslníka nezná ani za schématem: v tahu místnosti nemá druh ani oporu', function () {
    Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => SAID_INSTRUCTION]);
    $turn = app(TurnJournal::class)->start($this->scene->company->id, AssistantMode::Customer, RoomTurnSubject::NAME, $this->room, null, $this->roomMessage, 'test')
        ?? throw new LogicException('Tah místnosti nevznikl.');
    $claims = TradesmanTurns::saidClaims($this->scene);
    $call = new ToolCall('call_reply', ReplyCustomerTool::NAME, json_encode(['text' => 'Přijdeme v úterý v devět.', 'claims' => $claims], JSON_THROW_ON_ERROR));

    expect(app(ReplyClaims::class)->of($call, $turn)[1])->toBe([['claim' => $claims[0], 'kind' => null, 'support' => null]]);
});

it('odpověď na otázku Báry: kontrola dostane i otázku, takže „Ano“ něco znamená', function () {
    $question = 'Mám Novákovi zrušit středeční termín?';
    $proposal = Proposals::id(Proposals::raise($this->scene->company, 'question', ['kind' => 'text', 'text' => $question, 'options' => ['Ano', 'Ne']], $this->scene->workerId, subjectType: 'conversation'));
    saidDrain();
    Proposals::answer($this->scene->company, $this->scene->workerId, $proposal, ['option' => 'Ano']);
    saidDrain();

    // Ťuknutí je jeho zpráva (ADR 0049 zásada 9): opora je výsledek karty od systému s jeho odpovědí (#1828).
    $claims = fn () => [['kind' => TradesmanSaidClaim::NAME, 'conversation_entry_id' => TradesmanTurns::lastOutcome($this->scene)]];
    $model = FakeModel::swap([saidCall($claims, said: 'Ano'), ReplyTurns::checkPasses(), Reply::withText('Mám to nachystané.')]);
    TradesmanTurns::run($this->scene);

    expect(saidWords($model))->toBe([['said' => 'Ano', 'question' => $question]])
        ->and(saidCards($this->scene))->toHaveCount(1);
});

it('ťuknutí z dřívějšího tahu: tvrzení se opře o id z historie i se zněním otázky (#1828)', function () {
    $question = 'Mám Novákovi zrušit středeční termín?';
    $proposal = Proposals::id(Proposals::raise($this->scene->company, 'question', ['kind' => 'text', 'text' => $question, 'options' => ['Ano', 'Ne']], $this->scene->workerId, subjectType: 'conversation'));
    saidDrain();
    Proposals::answer($this->scene->company, $this->scene->workerId, $proposal, ['option' => 'Ano']);
    saidDrain();
    FakeModel::swap([Reply::withText('Dobře, a ještě něco?')]);
    TradesmanTurns::run($this->scene);
    saidDrain();
    $tapped = TradesmanTurns::lastOutcome($this->scene);

    // Slepý fake hlídá, že `id` ťuknutí model v historii dalšího tahu vidí.
    $claims = fn () => [['kind' => TradesmanSaidClaim::NAME, 'conversation_entry_id' => $tapped]];
    $model = TradesmanTurns::ask($this->scene, 'jo, tak ho zruš', [saidCall($claims), ReplyTurns::checkPasses(), Reply::withText('Mám to nachystané.')]);

    expect(saidWords($model))->toBe([['said' => 'Ano', 'question' => $question]])
        ->and(saidCards($this->scene))->toHaveCount(1);
});

it('výsledek karty, kterou vyřídil kolega, v rozhovoru někoho jiného není jeho výrok: historie nenese id ani text a tvrzení nemá oporu (#1828)', function () {
    $question = 'Mám Novákovi zrušit středeční termín?';
    $proposal = Proposals::id(Proposals::raise($this->scene->company, 'question', ['kind' => 'text', 'text' => $question, 'options' => ['Ano', 'Ne']], $this->scene->workerId, subjectType: 'conversation'));
    saidDrain();
    Proposals::answer($this->scene->company, $this->scene->workerId, $proposal, ['option' => 'Ano']);
    saidDrain();
    // V provozu se výsledek do cizího rozhovoru nezapisuje; podmínka je pojistka, proto stav složíme: kartu ťukl kolega.
    DB::connection(Connections::OWNER)->table('proposals')->where('id', $proposal)->update(['answered_by' => Proposals::tradesman($this->scene->company)]);
    $outcome = TradesmanTurns::lastOutcome($this->scene);
    BlindFake::knows($outcome, 'ID výsledku karty, kterou vyřídil kolega: test hlídá, že o jeho výrok se tvrzení neopře');

    $claims = fn () => [['kind' => TradesmanSaidClaim::NAME, 'conversation_entry_id' => $outcome]];
    $model = TradesmanTurns::ask($this->scene, SAID_INSTRUCTION, [saidCall($claims), Reply::withText('Nejde to.')]);
    $history = TradesmanTurns::subject($model->prompts()[0]->system)['conversation']['history'];
    $outcomes = array_values(array_filter($history, fn (array $said) => isset($said['outcome'])));

    expect($outcomes)->toHaveCount(1)
        ->and($outcomes[0])->not->toHaveKeys(['id', 'text'])
        ->and(saidResults($model))->toBe(['Nic se nepřipravilo. Tvrzení 1 nemá oporu: dej id jeho zprávy, ve které ti to řekl. Oprav to a zavolej nástroj znovu, nebo se ho zeptej.'])
        ->and(saidChecks($model))->toBe([])
        ->and(saidCards($this->scene))->toBe([]);
});

it('selhání kontroly je zavřené: karta nevznikne, tah spadne a job ho zopakuje; karta vznikne až s prošlou kontrolou', function (Closure $failure) {
    Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => SAID_INSTRUCTION]);
    $model = FakeModel::swap([saidCall(saidClaims($this->scene)), $failure]);

    expect(fn () => TradesmanTurns::run($this->scene))->toThrow(TurnFailed::class);
    expect(saidCards($this->scene))->toBe([]);

    $model->push(ReplyTurns::checkPasses(), Reply::withText('Mám to nachystané.'));
    TradesmanTurns::run($this->scene);

    expect(ReplyTurns::results($model)[0][0])->toStartWith(CancelAppointmentTool::READY)
        ->and(saidCards($this->scene))->toHaveCount(1)
        ->and(saidOutbound($this->scene))->toBe([]);
})->with([
    'výpadek poskytovatele' => [fn (Prompt $prompt): Reply => throw ModelFailed::because('Výpadek poskytovatele.')],
    'useknutá odpověď i s úplným JSON' => [fn (Prompt $prompt): Reply => new Reply([new Text('{"checked":[]}')], StopReason::MaxTokens)],
]);

it('obnovený tah po druhém zamítnutí: kontrola se neopakuje, pokus se nepočítá dvakrát a třetí volání kontrolu ještě zavolá', function () {
    Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => SAID_INSTRUCTION]);
    $wrong = fn (string $id) => saidCall(saidClaims($this->scene), 'Dobrý den, pan Hájek {time:1} nestihne, přijde zítra.', $id);
    $model = FakeModel::swap([
        $wrong('call_1'), ReplyTurns::checkFinds('zítra'),
        $wrong('call_2'), ReplyTurns::checkFinds('zítra'),
        fn (Prompt $prompt): Reply => throw ModelFailed::because('Výpadek poskytovatele.'),
    ]);

    expect(fn () => TradesmanTurns::run($this->scene))->toThrow(TurnFailed::class);

    $model->push($wrong('call_3'), ReplyTurns::checkFinds('zítra'), Reply::withText('Nesedí mi to.'));
    TradesmanTurns::run($this->scene);
    $results = array_column(ReplyTurns::results($model), 0);

    // Přehrané druhé volání je už započítané: s dalším neúspěchem by pokusy došly a Bára by dostala GAVE_UP o pokus dřív.
    expect(saidChecks($model))->toHaveCount(3)
        ->and($results[1])->toStartWith(DictationCheck::NOT_DRAFTED)
        ->and($results[2])->toStartWith(DictationCheck::GAVE_UP.' Tohle ve zprávě řemeslník neřekl: „zítra“: '.ReplyTurns::FINDING_REASON.'.')
        ->and($model->remaining())->toBe(0)
        ->and(saidCards($this->scene))->toBe([]);
});

it('meze tvrzení: stejné tvrzení dvakrát dá kontrole jednu oporu, víc než deset tvrzení odmítne schéma a kontrola neběží', function () {
    $twice = fn () => [...TradesmanTurns::saidClaims($this->scene), ...TradesmanTurns::saidClaims($this->scene)];
    $model = TradesmanTurns::ask($this->scene, SAID_INSTRUCTION, [saidCall($twice), ReplyTurns::checkPasses(), Reply::withText('Mám to nachystané.')]);
    saidDrain();

    expect(saidWords($model))->toBe([['said' => SAID_INSTRUCTION]])
        ->and(saidCards($this->scene))->toHaveCount(1);

    $eleven = fn () => array_merge(...array_fill(0, 11, TradesmanTurns::saidClaims($this->scene)));
    $model = TradesmanTurns::ask($this->scene, 'A ten středeční ještě jednou zruš.', [saidCall($eleven), Reply::withText('Nejde to.')]);
    saidDrain();

    expect(saidResults($model)[0])->toStartWith('Vstup nástroje neodpovídá schématu, nic se neprovedlo.')
        ->and(saidChecks($model))->toBe([])
        ->and(saidCards($this->scene))->toHaveCount(1);
});
