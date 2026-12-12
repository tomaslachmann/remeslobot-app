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
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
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

/*
 * Podepsaný předávací protokol zákazníkovi zprávou s odkazem do portálu (tabulka chování #1579). Zprávu pošle konzument
 * události `handover_protocol.pdf_rendered` sdílenou cestou zpráv s odkazem (`PortalMessages`, #277); render PDF je
 * fake (phpunit.xml) a běží ručně jako v `HandoverProtocolPdfTest`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | protokol podepsán, PDF vzniklo | zpráva `handover_protocol_signed` s odkazem do portálu kanálem zákazníka (zapsané číslo = SMS, místnost založí odeslání), původ `tradesman`; odkaz otevře portál s protokolem |
 * | protokol podepsán, PDF ještě není | nic neodchází |
 * | render selže, pokusy došly | zpráva bez PDF čeká (nic neodejde), protokol je k ručnímu ověření; PDF po opakování zprávu pošle |
 * | přehraná událost | jedna zpráva, jeden odkaz |
 * | zákazník řekl „nepište mi“ / nemá kontakt | nic neodejde, odkaz ani místnost nevznikne, stopa `customer_refused` / `no_contact` |
 * | podpis v noci | zpráva počká na ráno |
 * | zákazník v režimu „mluvím jen já“ | zpráva odejde (protokol podepsal na telefonu řemeslníka) |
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
});

it('protokol podepsán a PDF hotové: zpráva s odkazem do portálu odejde SMS na zapsané číslo a odkaz ukáže protokol', function () {
    $id = ($this->signed)();
    expect(InvoiceMessages::sent($this->company))->toBe([]);

    ($this->rendered)($id);
    [$message] = InvoiceMessages::sent($this->company);
    $room = ($this->customerRoom)();
    $url = (string) app(PortalLinks::class)->messageUrl($this->company->id, (string) $message->link_ref, (string) $room);

    expect([$message->room_id, $message->channel, $message->reply_to_id, $message->initiated_by, $message->template, $message->status, $message->link_kind])
        ->toBe([$room, 'sms', null, InitiatedBy::Tradesman, HandoverSignedTemplate::NAME, OutboundStatus::Queued, 'portal'])
        ->and($message->body)->toBe('Posílám vám podepsaný předávací protokol. Protokol i PDF najdete tady: [odkaz do portálu]')
        ->and(InvoiceMessages::portalLinks($this->company))->toBe(1)
        ->and(($this->outcome)($id)?->channel)->toBe('sms');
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

it('zákazník bez kontaktu nebo se zákazem kontaktu nic nedostane: odkaz ani místnost nevznikne, stopa s důvodem', function (Closure $unreachable, string $code) {
    $unreachable->call($this);
    $id = ($this->signed)();

    ($this->rendered)($id);

    expect([InvoiceMessages::sent($this->company), InvoiceMessages::portalLinks($this->company), ($this->customerRoom)()])->toBe([[], 0, null])
        ->and([($this->outcome)($id)?->channel, ($this->outcome)($id)?->code])->toBe([null, $code]);
})->with([
    'řekl „nepište mi“' => [fn () => expect(CompanyActions::run($this->company, new SetContactRefusal($this->customer, true))->ok())->toBeTrue(), 'customer_refused'],
    'nemá kontakt' => [fn () => CompanyActions::run($this->company, new RunStatement('delete from person_identifiers where person_id = ?', [$this->customer])), 'no_contact'],
]);

it('podpis ve všední den v noci: zpráva počká na ráno', function () {
    Outbound::at('2026-12-10 22:30');
    $id = ($this->signed)();

    ($this->rendered)($id);
    [$message] = InvoiceMessages::sent($this->company);

    expect($message->status)->toBe(OutboundStatus::Queued)
        ->and(($this->outcome)($id)?->heldUntil?->setTimezone('Europe/Prague')->format('Y-m-d'))->toBe('2026-12-11');
});

it('zákazník v režimu „mluvím jen já“ protokol dostane', function () {
    expect(CompanyActions::run($this->company, new SetReplyMode($this->customer, ReplyMode::Silent), actor: $this->tradesman)->ok())->toBeTrue();
    $id = ($this->signed)();

    ($this->rendered)($id);

    expect(array_map(fn ($message) => [$message->template, $message->status], InvoiceMessages::sent($this->company)))->toBe([[HandoverSignedTemplate::NAME, OutboundStatus::Queued]])
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('handover_protocol_renders')->count()))->toBe(1);
});
