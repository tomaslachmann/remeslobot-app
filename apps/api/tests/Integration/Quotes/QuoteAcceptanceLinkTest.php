<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Outcome\ToolHandover;
use App\Domain\Assistant\Outcome\ToolTemplate;
use App\Domain\Assistant\Tools\QuoteAcceptanceLink\QuoteToAccept;
use App\Domain\Assistant\Tools\QuoteAcceptanceLink\SendQuoteAcceptanceLinkTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Company\Company;
use App\Domain\CustomerPortal\Messages\PortalMessageLink;
use App\Domain\CustomerPortal\Messages\PortalMessageRecipient;
use App\Domain\CustomerPortal\Messages\PortalMessages;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\People\Actions\SetReplyMode;
use App\Domain\People\ReplyMode;
use App\Domain\Proposals\Commands\SendQuote\QuoteSentMessage;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Messages\AcceptLink\QuoteAcceptLinkTemplate;
use App\Domain\Quotes\Messages\QuoteMessageClaim;
use App\Domain\Quotes\Messages\Sent\QuoteSentTemplate;
use App\Domain\Quotes\Quote;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Links\MessageLinkRef;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\InvoiceMessages;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Quotes;
use Tests\Support\Rooms;
use Tests\Support\Rooms\RecordingOutbound;

/*
 * Zákazník zprávou napíše, že nabídku bere (#1962, zakladatel 25. 11. 2026: „Pošle odkaz na přijetí (Doporučeno)“):
 * Bára zavolá `send_quote_acceptance_link` a zákazník místo odpovědi dostane šablonu `quote_accept_link` s týmž odkazem
 * do portálu, který dostal se zprávou o nabídce; řemeslník zprávu. Nabídka se sama nepřijme. Šev tahu zákazníka s fake
 * modelem, fronta odchozích zpráv skutečná. „Dnes“ je pondělí 23. 11. 2026 10:00, nabídka z `Quotes::content()` platí
 * do 5. 12. 2026; Jan Novák napsal SMS, dostal zprávu o nabídce a pak napsal „Beru to.“
 *
 * | Situace | Výsledek |
 * |---|---|
 * | jedna odeslaná nabídka, zpráva o ní odešla | zákazník dostane poděkování s tímtéž odkazem jako odpověď tahu, řemeslník zprávu; nabídka čeká dál, nový odkaz nevznikne |
 * | zákazník řekl „nepište mi“ | odkaz dostane: je to odpověď na jeho zprávu |
 * | „mluvím jen já“ | nic neodejde, rada předat řemeslníkovi |
 * | nabídka přijatá, odmítnutá, stažená, po platnosti | nic neodejde, model dostane stav nabídky |
 * | nad odeslanou nabídkou čeká novější neodeslaná verze | nic neodejde, model dostane důvod |
 * | dvě nabídky téže zakázky, jednu řemeslník upravuje | odkaz jen na druhou |
 * | žádná odeslaná nabídka | nic neodejde |
 * | nabídka odeslaná, zpráva s odkazem ale neodešla nebo je stažená, nebo je odkaz odvolaný | nic neodejde, rada předat řemeslníkovi |
 * | nabídky u dvou zakázek | bez `job_id` nic neodejde a model dostane zakázky; s `job_id` odkaz té zakázky |
 * | `job_id` cizí zakázky, nebo zakázky, která mezi otevřenými zákazníka není | nic neodejde |
 * | v noci | odkaz odejde hned, tiché hodiny ho nedrží |
 * | nová verze téže nabídky | odkaz ze zprávy o nejnovější verzi |
 * | tah spadne po odeslání a obnoví se | druhý odkaz ani druhá zpráva řemeslníkovi nevznikne |
 * | zákazník napíše „beru“ podruhé | druhý odkaz (odpověď na novou zprávu) i druhá zpráva řemeslníkovi |
 * | odpověď v tahu už odešla (dnes jen pojistka: odpověď tah končí, jedno volání na odpověď) | nástroj odmítne, nic neodejde, řemeslník nic |
 * | tah přestal platit (zrušený) | nic neodejde, řemeslník nic |
 * | odchozí zprávy odkaz odmítnou | řemeslník jen předání ze zálohy, žádná zpráva o odkazu |
 */

uses(CleanDatabase::class);

const ACCEPT_NOTICE = 'Zákazník napsal, že bere nabídku k zakázce „Podlaha v obýváku“. Odkaz, kde ji přijme tlačítkem „Přijímám“, mu odchází; přijatá zatím není.';

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    InvoiceMessages::realOutbound();
    Outbound::at('2026-11-23 10:00');
    $this->company = Companies::create('Hájek podlahy');
    $this->novak = People::create($this->company, 'Jan Novák', '+420777123456');
    $this->room = (string) Rooms::sms($this->company, '+420777123456', 'Dobrý den, pošlete mi nabídku na podlahu.')->roomId;
    $this->job = Jobs::create($this->company, $this->novak, 'Podlaha v obýváku');
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** Odeslaná nabídka zakázky `$job`; s `$message` jí řemeslník pošle i zprávu s odkazem do portálu (`quote_sent`). */
function acceptedQuote(Company $company, string $job, string $person, bool $message = true): string
{
    $quote = (string) CompanyActions::run($company, new CreateQuote($job, Quotes::content()))->data['quote_id'];
    expect(Quotes::run($company, SendQuote::direct($quote, 1))->ok())->toBeTrue();
    if ($message) {
        $revision = Quotes::revision($company, $quote)->id;
        app(PortalMessages::class)->send(Outbound::tradesman($company), new PortalMessageRecipient($job, $person, $quote), QuoteSentTemplate::NAME, QuoteSentMessage::key($revision), 'sms', fn (): array => [QuoteMessageClaim::of(null, $company->timezone)]);
    }

    return $quote;
}

/** Zákazník napíše „Beru to.“ a model zavolá nástroj se vstupem `$input`; po chybě odpoví přes `reply_customer`. */
function acceptTurn(Company $company, string $room, ?string $jobId = null): FakeModel
{
    Rooms::sms($company, '+420777123456', 'Beru to.');
    $model = FakeModel::swap([Reply::withToolCall(SendQuoteAcceptanceLinkTool::NAME, ['job_id' => $jobId]), ReplyTurns::call('Děkuji, dám vědět panu Hájkovi.'), ReplyTurns::checkPasses()]);
    Turns::run($company, $room);
    Turns::drainEvents();

    return $model;
}

/** @return list<RoomMessage> */
function acceptLinks(Company $company): array
{
    return array_values(array_filter(InvoiceMessages::sent($company), fn (RoomMessage $message): bool => $message->template === QuoteAcceptLinkTemplate::NAME));
}

/** @return list<string> texty zpráv řemeslníkovi */
function acceptNotices(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', NoticeType::NAME)->orderBy('created_at')->pluck('payload')->map(fn (string $payload): string => json_decode($payload, true)['text'])->all());
}

/** @return list<string|null> zprávy zákazníka, o kterých oznámení jsou */
function acceptNoticeInputs(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', NoticeType::NAME)->orderBy('created_at')->pluck('payload')->map(fn (string $payload): ?string => json_decode($payload, true)[NoticeType::CUSTOMER_INPUT] ?? null)->all());
}

/** Výsledek nástroje pro model (první výsledek tahu). */
function acceptResult(FakeModel $model): array
{
    [$text, $error] = ReplyTurns::results($model)[0];

    return [explode("\n\nV tomto tahu", $text)[0], $error];
}

it('zákazník, který nabídku bere, dostane poděkování s tímtéž odkazem jako odpověď tahu; řemeslník zprávu, nabídka čeká dál', function () {
    $quote = acceptedQuote($this->company, $this->job, $this->novak);
    $links = InvoiceMessages::portalLinks($this->company);

    $model = acceptTurn($this->company, $this->room);
    [$sent] = array_values(array_filter(InvoiceMessages::sent($this->company), fn (RoomMessage $message): bool => $message->template === QuoteSentTemplate::NAME));
    $reply = acceptLinks($this->company);
    $beru = CompanyContext::run($this->company->id, fn () => RoomMessage::query()->where('body', 'Beru to.')->value('id'));

    expect($reply)->toHaveCount(1)
        ->and([$reply[0]->room_id, $reply[0]->channel, $reply[0]->initiated_by, $reply[0]->reply_to_id, $reply[0]->link_kind, $reply[0]->link_ref])
        ->toBe([$this->room, 'sms', InitiatedBy::Reply, $beru, PortalMessageLink::NAME, $sent->link_ref])
        ->and($reply[0]->body)->toBe('Děkuji! Nabídku přijmete tlačítkem „Přijímám“ v odkazu níže, přijetí se potvrzuje tam, ne touhle zprávou: [odkaz do portálu]')
        // Odpověď tahu je jen tahle zpráva: žádná odpověď po kontrole ani šablona předání.
        ->and(count(InvoiceMessages::sent($this->company)))->toBe(2)
        ->and(InvoiceMessages::portalLinks($this->company))->toBe($links)
        ->and(acceptNotices($this->company))->toBe([ACCEPT_NOTICE])
        ->and(acceptNoticeInputs($this->company))->toBe([$beru])
        ->and(Quotes::load($this->company, $quote)->state)->toBe(Quote::SENT)
        // Zprávou tah skončil: model se po nástroji už nevolá.
        ->and(array_filter($model->prompts(), fn (Prompt $prompt): bool => $prompt->purpose === Prompt::PURPOSE_TURN))->toHaveCount(1);
});

it('odkaz šablony nese i kopie výsledku nástroje', function () {
    $link = new MessageLinkRef(PortalMessageLink::NAME, 'odkaz');

    expect((new ToolOutcome('text', handover: new ToolHandover(template: new ToolTemplate(QuoteAcceptLinkTemplate::NAME, link: $link))))->saying('jiný text')->handover->template?->link)->toBe($link);
});

it('zákazníkovi, který řekl „nepište mi“, odkaz odejde: je to odpověď na jeho zprávu', function () {
    acceptedQuote($this->company, $this->job, $this->novak);
    expect(CompanyActions::run($this->company, new SetContactRefusal($this->novak, true))->ok())->toBeTrue();

    acceptTurn($this->company, $this->room);

    expect(acceptLinks($this->company))->toHaveCount(1);
});

it('v režimu „mluvím jen já“ nic neodejde a model dostane radu předat to řemeslníkovi', function () {
    acceptedQuote($this->company, $this->job, $this->novak);
    expect(CompanyActions::run($this->company, new SetReplyMode($this->novak, ReplyMode::Silent))->ok())->toBeTrue();

    $model = acceptTurn($this->company, $this->room);

    expect(acceptResult($model))->toBe([SendQuoteAcceptanceLinkTool::SILENT, true])
        ->and(acceptLinks($this->company))->toBe([])
        ->and(acceptNotices($this->company))->toBe([]);
});

it('nabídka, která na přijetí nečeká, odkaz nepošle a model dostane její stav', function (string $state, string $said) {
    $quote = acceptedQuote($this->company, $this->job, $this->novak);
    Quotes::setState($this->company, $quote, $state);

    $model = acceptTurn($this->company, $this->room);

    expect(acceptResult($model))->toBe([sprintf(QuoteToAccept::NOT_AWAITING, "zakázka „Podlaha v obýváku“: {$said}"), true])
        ->and(acceptLinks($this->company))->toBe([])
        ->and(acceptNotices($this->company))->toBe([])
        ->and(Quotes::load($this->company, $quote)->state)->toBe($state);
})->with([
    'přijatá' => [Quote::ACCEPTED, 'už přijatá'],
    'odmítnutá' => [Quote::DECLINED, 'odmítnutá'],
    'stažená' => [Quote::WITHDRAWN, 'stažená řemeslníkem'],
]);

it('nabídka, nad kterou čeká novější verze, odkaz nepošle a model dostane důvod', function () {
    $quote = acceptedQuote($this->company, $this->job, $this->novak);
    expect(CompanyActions::run($this->company, new EditQuote($quote, 2, Quotes::content('Druhá verze')))->ok())->toBeTrue();

    $model = acceptTurn($this->company, $this->room);

    expect(acceptResult($model))->toBe([sprintf(QuoteToAccept::NOT_AWAITING, 'zakázka „Podlaha v obýváku“: řemeslník ji upravuje a novou verzi ještě neposlal'), true])
        ->and(acceptLinks($this->company))->toBe([])
        ->and(acceptNotices($this->company))->toBe([]);
});

it('dvě nabídky téže zakázky, novější řemeslník upravuje: odkaz odejde jen na tu druhou', function () {
    $kept = acceptedQuote($this->company, $this->job, $this->novak);
    Outbound::at('2026-11-23 11:00');
    $edited = acceptedQuote($this->company, $this->job, $this->novak);
    expect(CompanyActions::run($this->company, new EditQuote($edited, 2, Quotes::content('Druhá verze')))->ok())->toBeTrue();
    $found = CompanyContext::run($this->company->id, fn () => app(QuoteToAccept::class)->of($this->novak, null));
    $sentLink = fn (string $quote): string => (string) CompanyContext::run($this->company->id, fn () => RoomMessage::query()
        ->where('idempotency_key', QuoteSentMessage::key(Quotes::revision($this->company, $quote)->id))->value('link_ref'));
    // `Quotes::revision()` dá u upravované nabídky koncept; klíč zprávy nese ID odeslané verze.
    $editedSent = CompanyContext::run($this->company->id, fn () => DB::table('quote_revisions')->where('quote_id', $edited)->whereNotNull('sent_at')->value('id'));
    $editedLink = CompanyContext::run($this->company->id, fn () => RoomMessage::query()->where('idempotency_key', QuoteSentMessage::key($editedSent))->value('link_ref'));

    acceptTurn($this->company, $this->room);
    [$reply] = acceptLinks($this->company);

    expect($found['quote_ids'])->toBe([$kept])
        ->and($reply->link_ref)->toBe($sentLink($kept))->not->toBe($editedLink);
});

it('nabídka po dni platnosti odkaz nepošle', function () {
    acceptedQuote($this->company, $this->job, $this->novak);
    Outbound::at('2026-12-07 10:00');

    $model = acceptTurn($this->company, $this->room);

    expect(acceptResult($model))->toBe([sprintf(QuoteToAccept::NOT_AWAITING, 'zakázka „Podlaha v obýváku“: po platnosti'), true])
        ->and(acceptLinks($this->company))->toBe([]);
});

it('bez odeslané nabídky nic neodejde', function () {
    CompanyActions::run($this->company, new CreateQuote($this->job, Quotes::content()));

    $model = acceptTurn($this->company, $this->room);

    expect(acceptResult($model))->toBe([QuoteToAccept::NONE, true])
        ->and(acceptLinks($this->company))->toBe([]);
});

it('odeslaná nabídka bez platného odkazu (zpráva neodešla nebo je stažená, odkaz odvolaný) odkaz nepošle a model dostane radu předat to řemeslníkovi', function (bool $message, bool $withdrawn = false) {
    acceptedQuote($this->company, $this->job, $this->novak, message: $message);
    foreach (InvoiceMessages::sent($this->company) as $sent) {
        $withdrawn ? DB::connection(Connections::OWNER)->table('room_messages')->where('id', $sent->id)->update(['status' => OutboundStatus::Withdrawn->value])
            : expect(app(PortalLinks::class)->revoke(Outbound::tradesman($this->company), (string) $sent->link_ref)->ok())->toBeTrue();
    }

    $model = acceptTurn($this->company, $this->room);

    expect(acceptResult($model))->toBe([SendQuoteAcceptanceLinkTool::NO_LINK, true])
        ->and(acceptLinks($this->company))->toBe([])
        ->and(acceptNotices($this->company))->toBe([]);
})->with(['zpráva neodešla' => [false], 'odkaz odvolaný' => [true], 'zpráva stažená před odesláním' => [true, true]]);

it('nabídky u dvou zakázek: bez job_id nic neodejde a model dostane zakázky, s job_id odkaz té zakázky', function () {
    acceptedQuote($this->company, $this->job, $this->novak);
    $other = Jobs::create($this->company, $this->novak, 'Terasa');
    acceptedQuote($this->company, $other, $this->novak);

    $model = acceptTurn($this->company, $this->room);

    expect(acceptResult($model))->toBe([sprintf(QuoteToAccept::MANY, "„Podlaha v obýváku“ (job_id {$this->job}), „Terasa“ (job_id {$other})"), true])
        ->and(acceptLinks($this->company))->toBe([]);

    acceptTurn($this->company, $this->room, $other);
    [$reply] = acceptLinks($this->company);
    $link = CompanyContext::run($this->company->id, fn () => DB::table('portal_links')->where('id', $reply->link_ref)->value('job_id'));

    expect($link)->toBe($other)
        ->and(acceptNotices($this->company))->toBe([sprintf(SendQuoteAcceptanceLinkTool::NOTICE, 'Terasa')]);
});

it('job_id, která mezi otevřenými zakázkami zákazníka není, nic nepošle', function () {
    acceptedQuote($this->company, $this->job, $this->novak);
    $invented = (string) Str::uuid7();
    BlindFake::knows($invented, 'model pošle vymyšlené id zakázky');

    $model = acceptTurn($this->company, $this->room, $invented);

    expect(acceptResult($model))->toBe([QuoteToAccept::NOT_OPEN, true])
        ->and(acceptLinks($this->company))->toBe([]);
});

it('job_id zakázky jiného zákazníka nic nepošle', function () {
    acceptedQuote($this->company, $this->job, $this->novak);
    $stranger = Jobs::create($this->company, People::create($this->company, 'Eva Malá', '+420777999888'), 'Plot');
    BlindFake::knows($stranger, 'model pošle id zakázky, kterou v rozhovoru nevidí (vymyšlené nebo z injekce)');

    $model = acceptTurn($this->company, $this->room, $stranger);

    expect(acceptResult($model)[1])->toBeTrue()
        ->and(acceptLinks($this->company))->toBe([]);
});

it('v noci odkaz odejde hned: je to odpověď na zprávu zákazníka, tiché hodiny ho nedrží', function () {
    acceptedQuote($this->company, $this->job, $this->novak);
    Outbound::at('2026-11-23 23:30');

    acceptTurn($this->company, $this->room);
    [$reply] = acceptLinks($this->company);

    expect($reply->held_until)->toBeNull()
        ->and(acceptNotices($this->company))->toBe([ACCEPT_NOTICE]);
});

it('nová verze téže nabídky: odkaz ze zprávy o nejnovější verzi', function () {
    $quote = acceptedQuote($this->company, $this->job, $this->novak);
    Outbound::at('2026-11-23 11:00');
    expect(CompanyActions::run($this->company, new EditQuote($quote, 2, Quotes::content('Druhá verze')))->ok())->toBeTrue()
        ->and(Quotes::run($this->company, SendQuote::direct($quote, 3))->ok())->toBeTrue();
    $revision = Quotes::revision($this->company, $quote)->id;
    app(PortalMessages::class)->send(Outbound::tradesman($this->company), new PortalMessageRecipient($this->job, $this->novak, $quote), QuoteSentTemplate::NAME, QuoteSentMessage::key($revision), 'sms', fn (): array => [QuoteMessageClaim::of(null, $this->company->timezone)]);
    $newest = CompanyContext::run($this->company->id, fn () => RoomMessage::query()->where('idempotency_key', QuoteSentMessage::key($revision))->value('link_ref'));
    Outbound::at('2026-11-23 12:00');

    acceptTurn($this->company, $this->room);
    [$reply] = acceptLinks($this->company);

    expect($newest)->not->toBeNull()
        ->and($reply->link_ref)->toBe($newest);
});

it('obnovený tah po odeslání odkazu: druhý odkaz ani druhá zpráva řemeslníkovi nevznikne', function () {
    acceptedQuote($this->company, $this->job, $this->novak);
    Rooms::sms($this->company, '+420777123456', 'Beru to.');
    FakeModel::swap([Reply::withToolCall(SendQuoteAcceptanceLinkTool::NAME, ['job_id' => null])]);
    Turns::breakInserts('assistant_turn_steps', 'tool_result');

    expect(fn () => Turns::run($this->company, $this->room))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    Turns::run($this->company, $this->room);

    expect(acceptLinks($this->company))->toHaveCount(1)
        ->and(acceptNotices($this->company))->toBe([ACCEPT_NOTICE])
        ->and(Turns::all($this->company)[0]->state)->toBe('done');
});

it('zákazník napíše „beru“ podruhé: dostane odkaz znovu (odpověď na novou zprávu) a řemeslník druhou zprávu', function () {
    acceptedQuote($this->company, $this->job, $this->novak);

    acceptTurn($this->company, $this->room);
    acceptTurn($this->company, $this->room);

    expect(acceptLinks($this->company))->toHaveCount(2)
        ->and(acceptNotices($this->company))->toBe([ACCEPT_NOTICE, ACCEPT_NOTICE]);
});

it('nástroj po odpovědi, která v tahu už odešla: nic dalšího neodejde, nástroj odmítne a řemeslník nic nedostane', function () {
    acceptedQuote($this->company, $this->job, $this->novak);
    Rooms::sms($this->company, '+420777123456', 'Beru to, a kdy můžete přijít?');
    FakeModel::swap([ReplyTurns::call('Děkuji, termín vám pošlu.'), ReplyTurns::checkPasses()]);
    Turns::run($this->company, $this->room);
    // Odpověď tah ukončí a režim pustí jedno volání na odpověď modelu: v tahu to dnes nenastane, nástroj se jistí sám.
    $turn = Turns::first($this->company);
    $run = new ToolRun($turn, TurnKey::call($turn->id, 2, 0), Actor::assistant($this->company->id));

    $outcome = app(SendQuoteAcceptanceLinkTool::class)->run(new ToolCall('call_link', SendQuoteAcceptanceLinkTool::NAME, '{"job_id":null}'), $run);

    expect([$outcome->text, $outcome->isError, $outcome->pendingNotice])->toBe([SendQuoteAcceptanceLinkTool::ALREADY_REPLIED, true, null])
        ->and(acceptLinks($this->company))->toBe([])
        ->and(acceptNotices($this->company))->toBe([])
        ->and(array_column(Turns::outbound($this->company, $this->room), 'body'))->toContain('Děkuji, termín vám pošlu.');
});

it('tah, který mezitím přestal platit, odkaz nepošle a řemeslník nic nedostane', function () {
    acceptedQuote($this->company, $this->job, $this->novak);
    Rooms::sms($this->company, '+420777123456', 'Beru to.');
    // Tah přestane platit až během volání nástroje (při čtení zprávy o nabídce), těsně před odesláním šablony.
    RoomMessage::retrieved(function () {
        if (array_any(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), fn (array $frame): bool => ($frame['class'] ?? null) === SendQuoteAcceptanceLinkTool::class)) {
            DB::connection(Connections::OWNER)->table('assistant_turns')->update(['cancelled_at' => now()]);
        }
    });
    FakeModel::swap([Reply::withToolCall(SendQuoteAcceptanceLinkTool::NAME, ['job_id' => null])]);

    Turns::run($this->company, $this->room);

    expect(acceptLinks($this->company))->toBe([])
        ->and(acceptNotices($this->company))->toBe([]);
});

it('odkaz odchozí zprávy odmítnou: řemeslník dostane jen předání ze zálohy, ne zprávu, že odkaz odchází', function () {
    acceptedQuote($this->company, $this->job, $this->novak);
    RecordingOutbound::reset();
    RecordingOutbound::$rejectWith = 'limit';
    RecordingOutbound::$rejectOnly = QuoteAcceptLinkTemplate::NAME;

    acceptTurn($this->company, $this->room);

    expect(array_map(fn (array $sent): ?string => RecordingOutbound::template($sent['message']), RecordingOutbound::$sent))->toContain(QuoteAcceptLinkTemplate::NAME)
        ->and(acceptLinks($this->company))->toBe([])
        ->and(acceptNotices($this->company))->toBe([])
        ->and(Turns::handoffs($this->company))->toHaveCount(1);
});
