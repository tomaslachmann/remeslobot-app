<?php

use App\Domain\Actions\Actor;
use App\Domain\CustomerPortal\Messages\PortalMessages;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Documents\Pdf\RenderFailed;
use App\Domain\Events\EventLog;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Storage\ObjectStore;
use App\Domain\HandoverProtocols\Actions\DraftHandoverProtocol;
use App\Domain\HandoverProtocols\Actions\SignHandoverProtocol;
use App\Domain\HandoverProtocols\Content\HandoverContent;
use App\Domain\HandoverProtocols\Events\HandoverProtocolPdfRendered;
use App\Domain\HandoverProtocols\Messages\HandoverSignedTemplate;
use App\Domain\HandoverProtocols\Messages\SendSignedHandoverProtocols;
use App\Domain\HandoverProtocols\Pdf\RenderHandoverPdf;
use App\Domain\HandoverProtocols\Signing\HandoverSignatureRetention;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\People\Actions\SetReplyMode;
use App\Domain\People\ReplyMode;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\InvoiceMessages;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Files\MemoryObjectStore;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Rules;

/*
 * Podepsaný předávací protokol zákazníkovi zprávou s odkazem do portálu (tabulka chování #1579). Zprávu pošle konzument
 * události `handover_protocol.pdf_rendered` sdílenou cestou zpráv s odkazem (`PortalMessages`, #277); render PDF je
 * fake (phpunit.xml) a běží ručně jako v `HandoverProtocolPdfTest`.
 *
 * Zpráva je zpráva Báry (zakladatel 12. 12. 2026: „Jako zpráva Báry (Doporučeno)“): původ `assistant` jako potvrzení
 * termínu, takže ji drží dohody, „mluvím jen já“ i tiché hodiny; když neodejde, řemeslník dostane zprávu s důvodem.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | protokol podepsán, PDF vzniklo | zpráva `handover_protocol_sent` s odkazem do portálu kanálem zákazníka (zapsané číslo = SMS, místnost založí odeslání), původ `assistant`; odkaz otevře portál s protokolem |
 * | zákazník má místnost v jiném kanálu (výloha) | zpráva jde kanálem místnosti |
 * | protokol podepsán, PDF ještě není | nic neodchází |
 * | render selže, pokusy došly | zpráva bez PDF čeká (nic neodejde), protokol je k ručnímu ověření; PDF po opakování zprávu pošle |
 * | přehraná událost | jedna zpráva, jeden odkaz |
 * | zákazník řekl „nepište mi“ / nemá kontakt / kontakt má, ale nejde na něj psát (#2035) | nic neodejde, odkaz ani místnost nevznikne, stopa `customer_refused` / `no_contact` / `unreachable`; řemeslník dostane zprávu s důvodem |
 * | dohoda „nikdy nezahajuj“ pro zákazníka nebo zakázku / zákazník v režimu „mluvím jen já“ | nic neodejde; řemeslník dostane zprávu s důvodem |
 * | podpis v noci | zpráva počká na ráno |
 * | podpis v noci, do rána dohoda „nikdy nezahajuj“ | zpráva se ráno stáhne; řemeslník dostane zprávu s důvodem |
 * | podpis v noci, do rána „mluvím jen já“ | zpráva se ráno stáhne s otázkou řemeslníkovi; zvláštní zpráva o protokolu nevznikne |
 */

uses(CleanDatabase::class);

afterEach(fn () => Outbound::resetClock());

beforeEach(function () {
    InvoiceMessages::realOutbound();
    FileFixtures::bindRetention();
    app()->instance(ObjectStore::class, new MemoryObjectStore);
    Outbound::at('2026-12-12 10:00');
    $this->company = Companies::create('Hájek');
    $this->tradesman = Outbound::tradesman($this->company);
    $this->customer = People::create($this->company, 'Jana Nováková', '+420602555111');
    $this->job = Jobs::create($this->company, $this->customer, 'Koupelna Nováková');
    // Zákazník podepíše protokol prstem; konzumenti logu jedno kolo (render jde do fronty, zpráva čeká na PDF).
    $this->signed = function (): string {
        $content = new HandoverContent('Obklad koupelny a nová baterie.', null, []);
        $id = CompanyActions::string(CompanyActions::run($this->company, new DraftHandoverProtocol($this->job, $content), actor: $this->tradesman)->data['protocol_id'] ?? null, 'Protokol nevznikl.');
        $signature = app(Files::class)->storeTrusted(Actor::system($this->company->id), FileFixtures::stream(FileFixtures::png('podpis')), 'job', $this->job, HandoverSignatureRetention::NAME);
        expect(CompanyActions::run($this->company, new SignHandoverProtocol($id, 1, $signature), actor: $this->tradesman)->ok())->toBeTrue();
        test()->artisan('events:work', ['--once' => true])->assertSuccessful();

        return $id;
    };
    // PDF protokolu vznikne a konzumenti logu jedno kolo.
    $this->rendered = function (string $id): void {
        app()->call([new RenderHandoverPdf($this->company->id, $id), 'handle']);
        test()->artisan('events:work', ['--once' => true])->assertSuccessful();
    };
    $this->outcome = fn (string $id) => app(PortalMessages::class)->outcome($this->company->id, SendSignedHandoverProtocols::key($id));
    $this->customerRoom = fn (): ?string => CompanyContext::run($this->company->id, fn () => RoomCustomer::roomIdOfPerson($this->customer));
    // Zprávy řemeslníkovi (`notice`): nad čím a s jakým textem.
    $this->notices = fn (): array => array_values(array_map(
        fn (Proposal $notice): array => [$notice->subject_type, $notice->subject_id, $notice->payload['text'] ?? null],
        array_filter(Outbound::proposals($this->company), fn (Proposal $proposal): bool => $proposal->type === NoticeType::NAME),
    ));
    // Dohoda „nikdy nezahajuj“ pro zákazníka na téma ostatních zpráv.
    $this->neverInitiate = fn () => Rules::id(Rules::agree($this->company, 'never_initiate', 'person', $this->customer, Rules::COMPOSED, ['forbids' => true, 'topic' => 'messages']));
});

it('protokol podepsán a PDF hotové: zpráva s odkazem do portálu odejde SMS na zapsané číslo a odkaz ukáže protokol', function () {
    $id = ($this->signed)();
    expect(InvoiceMessages::sent($this->company))->toBe([]);

    ($this->rendered)($id);
    [$message] = InvoiceMessages::sent($this->company);
    $room = ($this->customerRoom)();
    $url = (string) app(PortalLinks::class)->messageUrl($this->company->id, (string) $message->link_ref, (string) $room);

    expect([$message->room_id, $message->channel, $message->reply_to_id, $message->initiated_by, $message->template, $message->status, $message->link_kind])
        ->toBe([$room, 'sms', null, InitiatedBy::Assistant, HandoverSignedTemplate::NAME, OutboundStatus::Queued, 'portal'])
        ->and($message->body)->toBe('Posílám vám podepsaný předávací protokol. Protokol i PDF najdete tady: [odkaz do portálu]')
        ->and(InvoiceMessages::portalLinks($this->company))->toBe(1)
        ->and(($this->outcome)($id)?->channel)->toBe('sms')
        ->and(($this->notices)())->toBe([]);
    $this->get('/p/'.Str::afterLast($url, '/p/'))->assertOk()->assertSeeInOrder(['Zakázka: Koupelna Nováková', 'Předávací protokol', 'Obklad koupelny a nová baterie.', 'Stáhnout PDF']);
});

it('render selže a pokusy dojdou: zpráva bez PDF čeká a odejde, až PDF po opakování vznikne', function () {
    $id = ($this->signed)();
    $render = new RenderHandoverPdf($this->company->id, $id);

    $render->failed(new RenderFailed('Render PDF selhal (fake).'));
    test()->artisan('events:work', ['--once' => true])->assertSuccessful();
    $waiting = [InvoiceMessages::sent($this->company), InvoiceMessages::portalLinks($this->company), ($this->outcome)($id)];
    ($this->rendered)($id);

    expect($waiting)->toBe([[], 0, null])
        ->and(array_map(fn ($message) => $message->template, InvoiceMessages::sent($this->company)))->toBe([HandoverSignedTemplate::NAME]);
});

it('přehraná událost pošle jednu zprávu s jedním odkazem', function () {
    $id = ($this->signed)();
    ($this->rendered)($id);

    CompanyContext::run($this->company->id, fn () => app(SendSignedHandoverProtocols::class)->handle(app(EventLog::class)->latest(HandoverProtocolPdfRendered::class, $id) ?? throw new LogicException('Událost PDF chybí.')));

    expect(InvoiceMessages::sent($this->company))->toHaveCount(1)->and(InvoiceMessages::portalLinks($this->company))->toBe(1);
});

it('zákazník bez kontaktu nebo se zákazem kontaktu nic nedostane: odkaz ani místnost nevznikne, stopa s důvodem', function (Closure $unreachable, string $code, string $notice) {
    $unreachable->call($this);
    $id = ($this->signed)();

    ($this->rendered)($id);

    expect([InvoiceMessages::sent($this->company), InvoiceMessages::portalLinks($this->company), ($this->customerRoom)()])->toBe([[], 0, null])
        ->and([($this->outcome)($id)?->channel, ($this->outcome)($id)?->code])->toBe([null, $code])
        ->and(($this->notices)())->toBe([['job', $this->job, $notice]]);
})->with([
    'řekl „nepište mi“' => [fn () => expect(CompanyActions::run($this->company, new SetContactRefusal($this->customer, true))->ok())->toBeTrue(), 'customer_refused', 'Podepsaný předávací protokol zákazníkovi neodešel: řekl, ať mu nepíšeme.'],
    'nemá kontakt' => [fn () => CompanyActions::run($this->company, new RunStatement('delete from person_identifiers where person_id = ?', [$this->customer])), 'no_contact', 'Podepsaný předávací protokol zákazníkovi neodešel: nemá kontakt, kudy mu ho poslat.'],
    // Kontakt, který o sobě zákazník uvedl sám: zapsaný je, ale nic na něj nechodí (#2035).
    'kontakt má, ale nejde na něj psát' => [function () {
        CompanyActions::run($this->company, new RunStatement('delete from person_identifiers where person_id = ?', [$this->customer]));
        CompanyActions::run($this->company, new RunStatement('update persons set unverified_contacts = ? where id = ?', ['{"phone":"+420777000111"}', $this->customer]));
    }, 'unreachable', 'Podepsaný předávací protokol zákazníkovi neodešel: kontakt má, ale teď na něj poslat nejde.'],
]);

it('podpis ve všední den v noci: zpráva počká na ráno', function () {
    Outbound::at('2026-12-10 22:30');
    $id = ($this->signed)();

    ($this->rendered)($id);
    [$message] = InvoiceMessages::sent($this->company);

    expect($message->status)->toBe(OutboundStatus::Queued)
        ->and(($this->outcome)($id)?->heldUntil?->setTimezone('Europe/Prague')->format('Y-m-d'))->toBe('2026-12-11');
});

it('dohoda „nikdy nezahajuj“ ani režim „mluvím jen já“ protokol nepustí: nic neodejde a řemeslník se dozví proč', function (Closure $stop, string $code, string $notice) {
    $stop->call($this);
    $id = ($this->signed)();

    ($this->rendered)($id);

    expect([InvoiceMessages::sent($this->company), InvoiceMessages::portalLinks($this->company), ($this->outcome)($id)?->code])->toBe([[], 0, $code])
        ->and(($this->notices)())->toBe([['job', $this->job, $notice]]);
})->with([
    'dohoda „nikdy nezahajuj“' => [fn () => ($this->neverInitiate)(), ClaimMessage::AGREEMENT_FORBIDS, 'Podepsaný předávací protokol zákazníkovi neodešel: podle dohody mu z vlastní iniciativy nepíšu.'],
    'dohoda „nikdy nezahajuj“ na zakázce (#137)' => [fn () => Rules::id(Rules::agree($this->company, 'never_initiate', 'job', $this->job, Rules::COMPOSED, ['forbids' => true])), ClaimMessage::AGREEMENT_FORBIDS, 'Podepsaný předávací protokol zákazníkovi neodešel: podle dohody mu z vlastní iniciativy nepíšu.'],
    'mluvím jen já' => [fn () => expect(CompanyActions::run($this->company, new SetReplyMode($this->customer, ReplyMode::Silent), actor: $this->tradesman)->ok())->toBeTrue(), ClaimMessage::SILENT_MODE, 'Podepsaný předávací protokol zákazníkovi neodešel: je v režimu „mluvím jen já“.'],
]);

it('zákaz pro zákazníka a povolení na zakázce protokolu: zpráva odejde a zakázku nese (#137)', function () {
    ($this->neverInitiate)();
    Rules::id(Rules::agree($this->company, 'never_initiate', 'job', $this->job, Rules::COMPOSED, ['forbids' => false]));

    ($this->rendered)(($this->signed)());

    expect(array_map(fn ($message) => $message->job_id, InvoiceMessages::sent($this->company)))->toBe([$this->job]);
});

it('podpis v noci a do rána dohoda „nikdy nezahajuj“: zpráva se ráno stáhne a řemeslník se dozví proč', function () {
    Outbound::at('2026-12-10 22:30');
    $id = ($this->signed)();
    ($this->rendered)($id);
    ($this->neverInitiate)();

    Outbound::dispatch('2026-12-11 12:00');
    $this->artisan('events:work', ['--once' => true])->assertSuccessful();

    expect(array_map(fn ($message) => [$message->status, $message->status_reason], InvoiceMessages::sent($this->company)))->toBe([[OutboundStatus::Withdrawn, ClaimMessage::AGREEMENT_FORBIDS]])
        ->and(($this->notices)())->toBe([['job', $this->job, 'Podepsaný předávací protokol zákazníkovi neodešel: podle dohody mu z vlastní iniciativy nepíšu.']]);
});

it('podpis v noci a do rána „mluvím jen já“: stažení se řemeslníka zeptá samo, zvláštní zpráva o protokolu nevznikne', function () {
    Outbound::at('2026-12-10 22:30');
    $id = ($this->signed)();
    ($this->rendered)($id);
    expect(CompanyActions::run($this->company, new SetReplyMode($this->customer, ReplyMode::Silent), actor: $this->tradesman)->ok())->toBeTrue();

    Outbound::dispatch('2026-12-11 12:00');
    $this->artisan('events:work', ['--once' => true])->assertSuccessful();

    expect(array_map(fn ($message) => [$message->status, $message->status_reason], InvoiceMessages::sent($this->company)))->toBe([[OutboundStatus::Withdrawn, ClaimMessage::SILENT_MODE]])
        ->and(($this->notices)())->toBe([]);
});

it('zákazník s místností ve výloze dostane protokol kanálem místnosti', function () {
    ['room' => $room, 'person' => $this->customer] = Outbound::customer($this->company, 'storefront');
    $this->job = Jobs::create($this->company, $this->customer, 'Podlaha Novák');
    $id = ($this->signed)();

    ($this->rendered)($id);

    expect(array_map(fn ($message) => [$message->room_id, $message->channel, $message->template], InvoiceMessages::sent($this->company)))->toBe([[$room, 'storefront', HandoverSignedTemplate::NAME]]);
});

// Protokol podepsal zákazník, zprávu tedy nikdo z firmy neschválil: „zeptej se“ ji drží (#2537).
it('dohoda „na zprávy se ptej“: protokol sám neodejde a řemeslník se dozví proč', function () {
    Rules::id(Rules::agree($this->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'ask', 'area' => 'messages']));

    $id = ($this->signed)();
    ($this->rendered)($id);

    expect(InvoiceMessages::sent($this->company))->toBe([])
        ->and(($this->notices)())->toBe([['job', $this->job, 'Podepsaný předávací protokol zákazníkovi neodešel: podle dohody se tě mám nejdřív zeptat.']]);
});
