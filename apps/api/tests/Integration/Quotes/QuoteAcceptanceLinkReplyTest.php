<?php

use App\Domain\Actions\Rejection;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\QuoteAcceptanceLink\QuoteToAccept;
use App\Domain\Assistant\Tools\QuoteAcceptanceLink\SendQuoteAcceptanceLinkTool;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\QuoteAcceptanceLink\QuoteAcceptanceLinkClaim;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Company\Company;
use App\Domain\Company\Persona\AssistantGender;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\CustomerPortal\Messages\PortalMessageLink;
use App\Domain\CustomerPortal\Messages\PortalMessageRecipient;
use App\Domain\CustomerPortal\Messages\PortalMessages;
use App\Domain\Events\EventConsumers;
use App\Domain\People\Actions\SetReplyMode;
use App\Domain\People\ReplyMode;
use App\Domain\Proposals\Commands\SendQuote\QuoteSentMessage;
use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Messages\QuoteMessageClaim;
use App\Domain\Quotes\Messages\Sent\QuoteSentTemplate;
use App\Domain\Quotes\Quote;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\ApprovedReply;
use App\Domain\Rooms\Outbound\Links\MessageLinkRef;
use App\Domain\Rooms\Outbound\Links\MessageLinks;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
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

/*
 * Odkaz na přijetí nabídky jako součást odpovědi Báry (#1965, zakladatel 12. 12. 2026: „Odkaz v odpovědi Báry
 * (Doporučeno)“): zákazník napíše „beru to, a kdy můžete přijít?“, Bára odpoví vlastními slovy na vše přes
 * `reply_customer` a za tvrzení `quote_acceptance_link` doplní kód zástupné místo odkazu; zpráva nese týž odkaz, který
 * zákazník dostal se zprávou o nabídce. Řemeslník se o „beru to“ dozví jako u nástroje. Nabídka se sama nepřijme. Šev tahu
 * zákazníka s fake modelem, fronta odchozích zpráv skutečná. „Dnes“ je pondělí 23. 11. 2026 10:00.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „beru to, a kdy přijdete?“, jedna odeslaná nabídka a zpráva o ní odešla | jedna odpověď Báry s jejím textem a tímtéž odkazem (adresa až v SMS), řemeslník zprávu o „beru to“; nabídka čeká dál, nový odkaz nevznikne |
 * | „mluvím jen já“, nabídka nečeká, zpráva s odkazem neodešla, nabídky u dvou zakázek | odpověď s tvrzením neodejde, model dostane radu jako od nástroje |
 * | místo odkazu dvakrát v textu | odpověď neodejde, tah skončí zálohou; řemeslník jen předání |
 * | odpověď jde na kartu (cena nabídky bez povolení) | karta nese odkaz, schválená odpověď ho pošle |
 * | tah spadne po odeslání a obnoví se | druhá odpověď ani druhá zpráva řemeslníkovi nevznikne |
 * | zástupné místo odkazu bez odkazu, dvakrát, nebo s odkazem jiného druhu | odchozí zprávy text odmítnou (`unrenderable_reply`) |
 */

uses(CleanDatabase::class);

const LINK_REPLY_NOTICE = 'Zákazník napsal, že bere nabídku k zakázce „Podlaha v obýváku“. Odkaz, kde ji přijme tlačítkem „Přijímám“, mu odchází; přijatá zatím není.';

const LINK_REPLY_TEXT = 'Děkuji! Nabídku přijmete tlačítkem „Přijímám“ tady: {claim:1}. Na termín se zeptám pana Hájka.';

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
function linkReplyQuote(Company $company, string $job, string $person, bool $message = true): string
{
    $quote = (string) CompanyActions::run($company, new CreateQuote($job, Quotes::content()))->data['quote_id'];
    expect(Quotes::run($company, SendQuote::direct($quote, 1))->ok())->toBeTrue();
    if ($message) {
        $revision = Quotes::revision($company, $quote)->id;
        app(PortalMessages::class)->send(Outbound::tradesman($company), new PortalMessageRecipient($job, $person, $quote), QuoteSentTemplate::NAME, QuoteSentMessage::key($revision), 'sms', fn (): array => [QuoteMessageClaim::of(null, $company->timezone)]);
    }

    return $quote;
}

/** Zákazník napíše „Beru to, a kdy můžete přijít?“ a model odpoví odpovědí `$reply`, po chybě odpovědí bez odkazu. */
function linkReplyTurn(Company $company, string $room, Reply $reply, Reply ...$after): FakeModel
{
    Rooms::sms($company, '+420777123456', 'Beru to, a kdy můžete přijít?');
    $model = FakeModel::swap([$reply, ...($after === [] ? [ReplyTurns::checkPasses(), ReplyTurns::call('Děkuji, dám vědět panu Hájkovi.'), ReplyTurns::checkPasses()] : $after)]);
    Turns::run($company, $room);
    Turns::drainEvents();

    return $model;
}

/** @return list<RoomMessage> odpovědi Báry s odkazem */
function linkReplies(Company $company): array
{
    return array_values(array_filter(InvoiceMessages::sent($company), fn (RoomMessage $message): bool => $message->template === null && $message->link_ref !== null));
}

/** @return list<string> texty zpráv řemeslníkovi */
function linkReplyNotices(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('proposals')->where('type', NoticeType::NAME)->orderBy('created_at')->pluck('payload')->map(fn (string $payload): string => json_decode($payload, true)['text'])->all());
}

it('zákazník, který nabídku bere a ptá se i na termín, dostane jednu odpověď Báry s tímtéž odkazem; řemeslník zprávu, nabídka čeká dál', function () {
    $quote = linkReplyQuote($this->company, $this->job, $this->novak);
    $links = InvoiceMessages::portalLinks($this->company);

    $model = linkReplyTurn($this->company, $this->room, ReplyTurns::call(LINK_REPLY_TEXT, [['kind' => QuoteAcceptanceLinkClaim::NAME]]));
    [$sent] = array_values(array_filter(InvoiceMessages::sent($this->company), fn (RoomMessage $message): bool => $message->template === QuoteSentTemplate::NAME));
    $reply = linkReplies($this->company);
    $input = CompanyContext::run($this->company->id, fn () => RoomMessage::query()->where('body', 'Beru to, a kdy můžete přijít?')->value('id'));
    $notice = CompanyContext::run($this->company->id, fn () => json_decode((string) DB::table('proposals')->where('type', NoticeType::NAME)->value('payload'), true));

    expect($reply)->toHaveCount(1)
        ->and([$reply[0]->room_id, $reply[0]->initiated_by, $reply[0]->reply_to_id, $reply[0]->link_kind, $reply[0]->link_ref])
        ->toBe([$this->room, InitiatedBy::Reply, $input, PortalMessageLink::NAME, $sent->link_ref])
        ->and($reply[0]->body)->toBe('Děkuji! Nabídku přijmete tlačítkem „Přijímám“ tady: [odkaz do portálu]. Na termín se zeptám pana Hájka.')
        // Odpovědí tahu je jen tahle zpráva: žádná šablona odkazu ani předání.
        ->and(count(InvoiceMessages::sent($this->company)))->toBe(2)
        ->and(InvoiceMessages::portalLinks($this->company))->toBe($links)
        ->and(linkReplyNotices($this->company))->toBe([LINK_REPLY_NOTICE])
        ->and($notice[NoticeType::CUSTOMER_INPUT] ?? null)->toBe($input)
        ->and(Quotes::load($this->company, $quote)->state)->toBe(Quote::SENT)
        // Kontrola vidí, co tvrzení dokládá, a místo odkazu jen zástupné místo.
        ->and(ReplyTurns::checkedClaims(ReplyTurns::checkCalls($model)[0])[0])->toBe(['kind' => QuoteAcceptanceLinkClaim::NAME, 'job' => 'Podlaha v obýváku', 'link' => QuoteAcceptanceLinkClaim::SUPPORT, 'phrase' => PortalMessageLink::PLACEHOLDER]);

    // Adresu složí až odeslání kanálem: SMS nese odkaz do portálu, ne zástupné místo.
    Outbound::dispatch('2026-11-23 10:01');
    $sms = array_values(array_filter(array_column(Outbound::sms(), 'text'), fn (string $text): bool => str_contains($text, 'Na termín se zeptám')));
    expect($sms)->toHaveCount(1)->and($sms[0])->not->toContain(PortalMessageLink::PLACEHOLDER)->toContain(url('/p/'));
});

it('tvrzení bez opory: odpověď neodejde a model dostane tutéž radu jako od nástroje', function (Closure $arrange, Closure $advice) {
    $arrange($this);

    $model = linkReplyTurn($this->company, $this->room, ReplyTurns::call(LINK_REPLY_TEXT, [['kind' => QuoteAcceptanceLinkClaim::NAME]]), ReplyTurns::call('Děkuji, dám vědět panu Hájkovi.'), ReplyTurns::checkPasses());
    [$text, $error] = ReplyTurns::results($model)[0];

    expect($error)->toBeTrue()
        ->and($text)->toContain($advice($this))
        ->and(linkReplies($this->company))->toBe([])
        ->and(linkReplyNotices($this->company))->not->toContain(LINK_REPLY_NOTICE);
})->with([
    'mluvím jen já' => [function ($test) {
        linkReplyQuote($test->company, $test->job, $test->novak);
        expect(CompanyActions::run($test->company, new SetReplyMode($test->novak, ReplyMode::Silent))->ok())->toBeTrue();
    }, fn () => SendQuoteAcceptanceLinkTool::SILENT],
    'nabídka přijatá' => [function ($test) {
        Quotes::setState($test->company, linkReplyQuote($test->company, $test->job, $test->novak), Quote::ACCEPTED);
    }, fn () => sprintf(QuoteToAccept::NOT_AWAITING, 'zakázka „Podlaha v obýváku“: už přijatá')],
    'zpráva s odkazem neodešla' => [fn ($test) => linkReplyQuote($test->company, $test->job, $test->novak, message: false), fn () => QuoteToAccept::NO_LINK],
    'nabídky u dvou zakázek' => [function ($test) {
        linkReplyQuote($test->company, $test->job, $test->novak);
        $test->other = Jobs::create($test->company, $test->novak, 'Terasa');
        linkReplyQuote($test->company, $test->other, $test->novak);
    }, fn ($test) => sprintf(QuoteToAccept::MANY, "„Podlaha v obýváku“ (job_id {$test->job}), „Terasa“ (job_id {$test->other})")],
]);

it('místo odkazu dvakrát v textu: odpověď neodejde a tah skončí zálohou, řemeslník nedostane zprávu o odkazu', function () {
    linkReplyQuote($this->company, $this->job, $this->novak);

    linkReplyTurn($this->company, $this->room, ReplyTurns::call('Nabídku přijmete tady: {claim:1}, kdyby to nešlo, zkuste znovu {claim:1}.', [['kind' => QuoteAcceptanceLinkClaim::NAME]]), ReplyTurns::checkPasses());

    expect(linkReplies($this->company))->toBe([])
        ->and(linkReplyNotices($this->company))->not->toContain(LINK_REPLY_NOTICE)
        ->and(Turns::handoffs($this->company))->toHaveCount(1);
});

it('odpověď s cenou nabídky na kartě: karta nese odkaz a schválená odpověď ho pošle', function () {
    $quote = linkReplyQuote($this->company, $this->job, $this->novak);
    BlindFake::knows($quote, 'nabídka z přípravy testu; v rozhovoru je z get_job_details');

    linkReplyTurn($this->company, $this->room, ReplyTurns::call('Nabídka na {claim:1} je vaše, přijmete ji tady: {claim:2}.', [['kind' => 'quote', 'quote_id' => $quote], ['kind' => QuoteAcceptanceLinkClaim::NAME]]), ReplyTurns::checkPasses());
    $card = CompanyContext::run($this->company->id, fn () => DB::table('proposals')->where('type', 'approval')->first());
    [$sent] = array_values(array_filter(InvoiceMessages::sent($this->company), fn (RoomMessage $message): bool => $message->template === QuoteSentTemplate::NAME));

    expect($card)->not->toBeNull()
        ->and(json_decode((string) $card->payload, true)['command']['input']['reply']['link'] ?? null)->toEqual(['kind' => PortalMessageLink::NAME, 'ref' => $sent->link_ref])
        ->and(linkReplies($this->company))->toBe([]);

    Proposals::answer($this->company, Proposals::tradesman($this->company), $card->id, ['decision' => 'approve']);
    app(EventConsumers::class)->run();
    [$reply] = linkReplies($this->company);

    expect($reply->link_ref)->toBe($sent->link_ref)
        ->and($reply->body)->toEndWith('je vaše, přijmete ji tady: [odkaz do portálu].');
});

it('obnovený tah po odeslání odpovědi s odkazem: druhá odpověď ani druhá zpráva řemeslníkovi nevznikne', function () {
    linkReplyQuote($this->company, $this->job, $this->novak);
    Rooms::sms($this->company, '+420777123456', 'Beru to, a kdy můžete přijít?');
    FakeModel::swap([ReplyTurns::call(LINK_REPLY_TEXT, [['kind' => QuoteAcceptanceLinkClaim::NAME]]), ReplyTurns::checkPasses()]);
    Turns::breakInserts('assistant_turn_steps', 'tool_result');

    expect(fn () => Turns::run($this->company, $this->room))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    Turns::run($this->company, $this->room);

    expect(linkReplies($this->company))->toHaveCount(1)
        ->and(linkReplyNotices($this->company))->toBe([LINK_REPLY_NOTICE])
        ->and(Turns::all($this->company)[0]->state)->toBe('done');
});

it('odchozí zprávy přijmou zástupné místo odkazu jen s odkazem jeho druhu a právě jednou', function (string $text, ?MessageLinkRef $link, bool $accepted) {
    $checked = fn () => app(MessageLinks::class)->checked($text, $link);
    $approved = fn () => (new ApprovedReply('karta', ['text' => $text, ...($link === null ? [] : ['link' => ['kind' => $link->kind, 'ref' => $link->ref]])], 'uzivatel'))->text(new AssistantPersona('Bára', AssistantGender::Female, TradesmanAddress::Informal));

    $accepted ? expect($checked())->toBe($text)->and($approved())->toBe($text)
        : expect($checked)->toThrow(Rejection::class)->and($approved)->toThrow(Rejection::class);
})->with([
    'bez odkazu a bez místa' => ['Děkuji.', null, true],
    'místo s odkazem' => ['Tady: [odkaz do portálu]', new MessageLinkRef(PortalMessageLink::NAME, 'odkaz'), true],
    'místo bez odkazu' => ['Tady: [odkaz do portálu]', null, false],
    'místo dvakrát' => ['Tady: [odkaz do portálu] a [odkaz do portálu]', new MessageLinkRef(PortalMessageLink::NAME, 'odkaz'), false],
    'odkaz bez místa' => ['Děkuji.', new MessageLinkRef(PortalMessageLink::NAME, 'odkaz'), false],
    'odkaz jiného druhu' => ['Tady: [odkaz do portálu]', new MessageLinkRef('jiny', 'odkaz'), false],
]);
