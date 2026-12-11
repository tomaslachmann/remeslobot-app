<?php

use App\Domain\Company\Company;
use App\Domain\CustomerPortal\Messages\PortalMessageLink;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Events\EventConsumers;
use App\Domain\Jobs\JobCustomer;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\Proposals\Commands\Chain\ChainCommand;
use App\Domain\Proposals\Commands\QuoteMessage\QuoteMessageCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Messages\Sent\QuoteSentTemplate;
use App\Domain\Quotes\Quote;
use App\Domain\Rooms\Channels\Storefront\StorefrontMessages;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\InvoiceMessages;
use Tests\Support\Jobs;
use Tests\Support\Proposals;
use Tests\Support\Quotes;

/*
 * Zpráva zákazníkovi s odkazem na nabídku (#1530): odložený příkaz `send_quote_message` po souhlasu pošle šablonu
 * `quote_sent` s odkazem do portálu tutéž cestou jako faktura (`PortalMessages`, `InvoiceSendTest`). Exekutor návrhů
 * je konzument logu, proto se skutečným commitem; fronta odchozích zpráv skutečná, bez rozeslání jobem. „Dnes“ je
 * 23. 11. 2026, nabídka z `Quotes::content()` platí do 5. 12. 2026; zákazník píše SMS z 777 123 456.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | zákazník se SMS | SMS šablonou `quote_sent`, původ `tradesman`, platnost z verze, odkaz do portálu zakázky pro jejího zákazníka |
 * | zákazník z výlohy | zpráva s odkazem v místnosti výlohy |
 * | zákazník odmítl kontakt | odmítnuto s důvodem, nic neodejde, odkaz se nevydá |
 * | nabídka při provedení neodešla (koncept) | karta vznikne (v řetězu jde napřed `send_quote`), souhlas odmítne `quote_not_sent`, nic neodejde |
 * | nabídka mezitím přijatá | souhlas odmítne `quote_not_sent`, nic neodejde |
 * | druhé odeslání (řetěz dvou zpráv) | krok řetězu; dvě zprávy, dva odkazy, oba platí |
 * | odkaz otevře jiná firma | adresu nesloží, nic nevidí |
 * | nabídka jiného zákazníka | karta nevznikne |
 * | exekutor odpověď zpracuje znovu | druhou zprávu ani odkaz nevydá |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    InvoiceMessages::realOutbound();
    $this->travelTo(CarbonImmutable::parse('2026-11-23 10:00', 'Europe/Prague'));
    $this->company = Companies::create('Hájek');
    $this->quote = Quotes::create($this->company);
    $this->room = Proposals::room($this->company);
    $this->send = fn (?string $quote = null) => expect(Quotes::run($this->company, new SendQuote($quote ?? $this->quote, 1))->ok())->toBeTrue();
    $this->step = fn (?string $channel = 'sms', ?string $quote = null): array => ['type' => QuoteMessageCommand::NAME, 'input' => ['quote_id' => $quote ?? $this->quote, 'channel' => $channel]];
    $this->approve = function (array $command, ?string $room = null): string {
        $proposal = Proposals::approval($this->company, $room ?? $this->room, $command, text: 'Poslat nabídku?');
        Proposals::answer($this->company, Proposals::tradesman($this->company), $proposal, ['decision' => 'approve']);
        app(EventConsumers::class)->run();

        return $proposal;
    };
    $this->spoken = fn (string $proposal): ?string => CompanyContext::run($this->company->id, fn () => app(ProposalTypes::class)->get(ApprovalType::NAME)->spokenAnswer(Proposal::query()->findOrFail($proposal)));
    $this->url = fn (RoomMessage $message, ?Company $company = null): ?string => app(PortalLinks::class)->messageUrl(($company ?? $this->company)->id, (string) $message->link_ref, $message->room_id);
});

it('souhlas pošle zákazníkovi SMS s platností nabídky a odkazem do portálu zakázky', function () {
    ($this->send)();

    $proposal = ($this->approve)(($this->step)());
    [$message] = InvoiceMessages::sent($this->company);
    $link = app(PortalLinks::class)->open(Str::afterLast((string) ($this->url)($message), '/p/'));
    $job = Quotes::load($this->company, $this->quote)->job_id;

    expect([$message->room_id, $message->channel, $message->initiated_by, $message->template, $message->link_kind])->toBe([$this->room, 'sms', InitiatedBy::Tradesman, QuoteSentTemplate::NAME, PortalMessageLink::NAME])
        ->and($message->body)->toBe('Posílám vám nabídku, platí do 5. prosince. Najdete ji tady a můžete ji tam rovnou přijmout: [odkaz do portálu]')
        ->and([$link?->job_id, $link?->person_id])->toBe([$job, CompanyContext::run($this->company->id, fn () => JobCustomer::of($job))])
        ->and(Proposals::load($this->company, $proposal)->outcome)->toBe(SettlementOutcome::Approved)
        ->and(($this->spoken)($proposal))->toBe('Schváleno, je to hotové.');
});

it('zákazník z výlohy dostane zprávu s odkazem v místnosti výlohy', function () {
    $room = (string) app(StorefrontMessages::class)->receive($this->company->id, 'relace-1', 'Dobrý den, pošlete mi nabídku na podlahu.')->roomId;
    $person = (string) CompanyContext::run($this->company->id, fn () => RoomCustomer::of($room));
    $quote = CompanyActions::run($this->company, new CreateQuote(Jobs::create($this->company, $person), Quotes::content()))->data['quote_id'];
    ($this->send)($quote);

    ($this->approve)(($this->step)('storefront', $quote), $room);
    [$message] = InvoiceMessages::sent($this->company);

    expect([$message->room_id, $message->channel, $message->template])->toBe([$room, 'storefront', QuoteSentTemplate::NAME])
        ->and(($this->url)($message))->toBeString();
});

it('zákazník řekl „nepište mi“: souhlas odmítne s důvodem a nic neodejde', function () {
    ($this->send)();
    $customer = (string) CompanyContext::run($this->company->id, fn () => RoomCustomer::of($this->room));
    expect(CompanyActions::run($this->company, new SetContactRefusal($customer, true))->ok())->toBeTrue();

    $proposal = ($this->approve)(($this->step)());

    expect(Proposals::load($this->company, $proposal)->outcome)->toBe(SettlementOutcome::Failed)
        ->and([InvoiceMessages::sent($this->company), InvoiceMessages::portalLinks($this->company)])->toBe([[], 0])
        ->and(($this->spoken)($proposal))->toBe('Schváleno, ale nešlo to: Odkaz na nabídku zákazníkovi neodešel: řekl, ať mu nepíšeme.');
});

it('karta nad konceptem vznikne, ale bez odeslané verze souhlas nic nepošle', function () {
    $proposal = ($this->approve)(($this->step)());

    expect(Proposals::load($this->company, $proposal)->outcome)->toBe(SettlementOutcome::Failed)
        ->and([InvoiceMessages::sent($this->company), InvoiceMessages::portalLinks($this->company)])->toBe([[], 0])
        ->and(($this->spoken)($proposal))->toBe('Schváleno, ale nešlo to: Nabídka na zákazníka nečeká (neodešla, už je vyřízená nebo prošla), odkaz na ni neposílám.');
});

it('přijatá nabídka: odkaz s „můžete ji přijmout“ neodejde', function () {
    ($this->send)();
    Quotes::setState($this->company, $this->quote, Quote::ACCEPTED);

    $proposal = ($this->approve)(($this->step)());

    expect(Proposals::load($this->company, $proposal)->outcome)->toBe(SettlementOutcome::Failed)
        ->and([InvoiceMessages::sent($this->company), InvoiceMessages::portalLinks($this->company)])->toBe([[], 0]);
});

it('zpráva je krok řetězu; druhé odeslání vydá nový odkaz a starý platí dál', function () {
    ($this->send)();

    $proposal = ($this->approve)(['type' => ChainCommand::NAME, 'input' => ['steps' => [($this->step)(), ($this->step)()]]]);
    // Druhý krok spustí až událost provedení prvního.
    app(EventConsumers::class)->run();
    $messages = InvoiceMessages::sent($this->company);
    $urls = array_map(fn (RoomMessage $message) => ($this->url)($message), $messages);

    expect(count($messages))->toBe(2)
        ->and(Proposals::load($this->company, $proposal)->outcome)->toBe(SettlementOutcome::Approved)
        ->and(InvoiceMessages::portalLinks($this->company))->toBe(2)
        ->and($messages[0]->link_ref)->not->toBe($messages[1]->link_ref)
        ->and(array_map(fn (?string $url) => app(PortalLinks::class)->open(Str::afterLast((string) $url, '/p/'))?->job_id, $urls))
        ->toBe(array_fill(0, 2, Quotes::load($this->company, $this->quote)->job_id));
});

it('odkaz jiná firma nesloží', function () {
    ($this->send)();
    ($this->approve)(($this->step)());
    [$message] = InvoiceMessages::sent($this->company);

    expect(($this->url)($message, Companies::create('Cizí')))->toBeNull();
});

it('nabídka jiného zákazníka: karta nevznikne', function () {
    $foreign = Quotes::create($this->company, '777999888');

    $result = Proposals::raise($this->company, 'approval', ['text' => 'Poslat nabídku?', 'command' => ($this->step)('sms', $foreign)], $this->room);

    expect($result->ok())->toBeFalse()->and($result->data['code'] ?? null)->toBe('invalid_payload');
});

it('exekutor odpověď zpracuje znovu: druhou zprávu ani odkaz nevydá', function () {
    ($this->send)();
    ($this->approve)(($this->step)());

    InvoiceMessages::reexecute($this->company);

    expect([count(InvoiceMessages::sent($this->company)), InvoiceMessages::portalLinks($this->company)])->toBe([1, 1]);
});
