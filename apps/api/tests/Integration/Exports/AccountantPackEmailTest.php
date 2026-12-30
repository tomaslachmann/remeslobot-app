<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Costs\Actions\CancelCost;
use App\Domain\Costs\Actions\CorrectCost;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\CostOrigin;
use App\Domain\Documents\Rendering\RenderDocumentPdf;
use App\Domain\Email\Drivers\Fake\FakeEmailSender;
use App\Domain\Exports\Actions\StartExport;
use App\Domain\Exports\Archive\ArchiveStore;
use App\Domain\Exports\BuildExport;
use App\Domain\Exports\CompanyExport;
use App\Domain\Exports\Kinds\AccountantPack\PackCostsPart;
use App\Domain\Exports\Kinds\CompanyData\CompanyDataExport;
use App\Domain\Exports\Kinds\ExportKinds;
use App\Domain\People\Actions\AddPersonIdentifier;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\People\Actions\RemovePersonIdentifier;
use App\Domain\People\Actions\RemovePersonRole;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\People\Roles\PersonRole;
use App\Domain\Proposals\Commands\SendAccountantPack\SendAccountantPackCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\Export\ExportSubject;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Rooms\Outbound\Dispatch\Addressee;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Receipts\DeliveryReceipt;
use App\Domain\Rooms\Outbound\Receipts\DeliveryReceipts;
use App\Domain\Rooms\Outbound\Receipts\ReceiptOutcome;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\GoldenDocuments;
use Tests\Support\Documents\InvoiceMessages;
use Tests\Support\Exports\AccountantPacks;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;

/*
 * Balík pro účetní e-mailem (#1626, UC-3 story #72): od karty přes exekutor, odchozí frontu a falešný ovladač e-mailu po
 * stažení z odkazu bez přihlášení. Skutečný commit: exekutor je konzument logu a dispečer odesílá mimo transakci testu.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | souhlas na kartě | jeden e-mail účetní s odkazem; balík z něj jde stáhnout bez přihlášení |
 * | balík, ve kterém něco chybí | karta i e-mail to řeknou |
 * | nad odeslaným balíkem nová karta, i pro jinou účetní | karta nevznikne, důvod má kód |
 * | adresa účetní se mezi kartou a souhlasem změní | nic neodejde, odkaz nevznikne |
 * | druhá karta na týž balík, nebo exekutor po pádu znovu | druhý e-mail neodejde, věta souhlasu to řekne |
 * | první e-mail řemeslník vrátil, nebo ho poštovní server odmítl | nová karta pošle znovu |
 * | účetní bez e-mailu, bez role, s „nepište mi“ | karta nevznikne, důvod má kód |
 * | export všech dat, prošlý balík, balík cizí firmy | karta nevznikne |
 * | souhlas těsně před koncem 14 dní od přípravy, po úklidu exportů | e-mail odejde a balík jde stáhnout |
 * | balík vyprší mezi kartou a souhlasem | nic neodejde, odkaz nevznikne |
 * | mezi kartou a souhlasem doklad nebo náklad přibyde, opraví se, nebo zruší | nic neodejde, sestaví se nový balík a ten odejít jde |
 * | karta nad balíkem z doby před koncem měsíce schválená po něm | nic neodejde: nový se sestaví; už připravený se řekne, další nevznikne; už odeslaný také |
 * | karta nad balíkem, od kterého vznikl novější hotový téhož měsíce, i když se nic nezměnilo; i prošlá karta | nic neodejde, řekne, že nový už je připravený |
 * | mezi kartou a souhlasem přibyde náklad nebo balík jiného měsíce; část balíku se nesložila; novější se nepodařil | není změna, e-mail odejde |
 * | výmaz zákazníka: neodeslaný, odeslaný, právě připravovaný balík | zahodí se i s archivem; zůstane; skončí jako nepřipravený a řekne to |
 * | účetní přijde mezi kartou a souhlasem o kontakt (nepište mi) | nic neodejde, platnost balíku se nezmění |
 * | role účetní zmizí před odesláním | e-mail neodejde |
 * | odkaz po 14 dnech, neznámý token | 410, 404; odkaz jedné firmy nedá balík druhé |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    config(['files.root' => sys_get_temp_dir().'/pack-email-'.Str::uuid7()]);
    Queue::fake([BuildExport::class, RenderDocumentPdf::class]);
    Outbound::at('2026-11-03 10:00');
    $this->company = GoldenDocuments::company(false);
    $this->accountant = AccountantPacks::accountant($this->company);
    $this->export = AccountantPacks::ready($this->company);
});

afterEach(function () {
    File::deleteDirectory(config('files.root'));
    Outbound::resetClock();
});

/** Karta „Poslat balík pro účetní?“ nad balíkem, jak ji založí nástroj. */
function packEmailRaise(Company $company, string $export, string $person, string $email = 'jana@ucto.cz'): Result
{
    return Proposals::raise($company, ApprovalType::NAME, [
        'command' => ['type' => SendAccountantPackCommand::NAME, 'input' => ['export_id' => $export, 'person_id' => $person, 'email' => $email]],
    ], $export, subjectType: ExportSubject::NAME);
}

function packEmailApprove(Company $company, string $export, string $person, string $email = 'jana@ucto.cz'): string
{
    $raised = packEmailRaise($company, $export, $person, $email);
    expect($raised->ok())->toBeTrue((string) $raised->reason);
    $proposal = Proposals::id($raised);
    CreditNotes::approveCard($company, $proposal, null);

    return $proposal;
}

function packEmailSpoken(Company $company, string $proposal): ?string
{
    return CompanyContext::run($company->id, fn () => app(ProposalTypes::class)->get(ApprovalType::NAME)->spokenAnswer(Proposal::query()->findOrFail($proposal)));
}

function packEmailRow(Company $company, string $export): object
{
    return CompanyContext::run($company->id, fn () => DB::table('company_exports')->where('id', $export)->first()) ?? throw new LogicException('Export neexistuje.');
}

/** Akce řemeslníka firmy, která musí projít. */
function packEmailDone(Company $company, Action $action): Result
{
    $result = CompanyActions::run($company, $action, actor: Actor::tradesman($company->id, Proposals::tradesman($company)));
    expect($result->ok())->toBeTrue((string) $result->reason);

    return $result;
}

/** Tabulka nákladů z archivu balíku. */
function packEmailCosts(Company $company, string $export): string
{
    $zip = new ZipArchive;
    expect($zip->open((string) app(ArchiveStore::class)->find($company->id, $export)))->toBeTrue();

    return (string) $zip->getFromName(PackCostsPart::TABLE);
}

/** Cesta odkazu z posledního odeslaného e-mailu. */
function packEmailLink(): string
{
    $sent = app(FakeEmailSender::class)->sent();
    $text = $sent === [] ? '' : $sent[count($sent) - 1]->text;
    $start = strpos($text, '/b/');
    expect($start)->not->toBeFalse($text);

    return Str::before(substr($text, (int) $start), ' ');
}

it('souhlas pošle účetní jeden e-mail a balík z odkazu jde stáhnout bez přihlášení', function () {
    $raised = packEmailRaise($this->company, $this->export, $this->accountant);
    $card = Proposals::id($raised);

    expect(Proposals::load($this->company, $card)->payload['text'])->toBe('Poslat balík pro účetní za říjen 2026 na jana@ucto.cz (Jana Účetní)? Odkaz v e-mailu bude platit 14 dní.')
        ->and(InvoiceMessages::sent($this->company))->toBe([])
        ->and(packEmailRow($this->company, $this->export)->link_token_hash)->toBeNull();

    CreditNotes::approveCard($this->company, $card, null);
    Outbound::dispatch('2026-11-03 10:05');
    $emails = app(FakeEmailSender::class)->sent();
    [$message] = InvoiceMessages::sent($this->company);
    $token = Str::afterLast(packEmailLink(), '/');

    expect($emails)->toHaveCount(1)
        ->and([$emails[0]->to, $emails[0]->subject])->toBe(['jana@ucto.cz', 'Podklady pro účetnictví za říjen 2026 – Hájek podlahy'])
        ->and($emails[0]->text)->toContain('Posílám vám podklady pro účetnictví řemeslníka za říjen 2026. Stáhnete si je tady: http')
        ->and($emails[0]->text)->toEndWith(' Odkaz platí 14 dní.')
        // Token je jen v odeslaném e-mailu: v databázi je zástupné místo a otisk.
        ->and($message->body)->toContain('[odkaz na balík]')->not->toContain($token)
        ->and(packEmailRow($this->company, $this->export)->link_token_hash)->toBe(hash('sha256', $token))
        ->and(packEmailSpoken($this->company, $card))->toBe('Schváleno, je to hotové. Balík odchází účetní e-mailem.');

    $response = $this->get(packEmailLink());
    $response->assertOk()->assertDownload('balik-pro-ucetni-2026-10.zip')->assertHeader('Content-Type', 'application/zip')->assertHeader('Referrer-Policy', 'no-referrer');
    expect((string) file_get_contents($response->baseResponse->getFile()->getPathname()))->toStartWith('PK');
});

it('balík, ve kterém něco chybí: karta i e-mail to řeknou', function () {
    CompanyContext::run($this->company->id, fn () => app(Actions::class)->run(Actor::system($this->company->id), new RunStatement('update company_exports set missing = 2 where id = ?', [$this->export])));

    $card = packEmailApprove($this->company, $this->export, $this->accountant);
    Outbound::dispatch('2026-11-03 10:05');

    expect(Proposals::load($this->company, $card)->payload['text'])->toEndWith(' Něco v balíku chybí, seznam je v něm přiložený.')
        ->and(app(FakeEmailSender::class)->sent()[0]->text)->toEndWith(' Odkaz platí 14 dní. Něco v nich chybí, seznam najdete uvnitř.');
});

it('druhá karta ani opakované zpracování nepošle týž balík podruhé', function () {
    // Obě další karty vznikly, než první e-mail odešel: jedna se schválí, dokud čeká ve frontě, druhá až po odeslání.
    $waiting = Proposals::id(packEmailRaise($this->company, $this->export, $this->accountant));
    $sent = Proposals::id(packEmailRaise($this->company, $this->export, $this->accountant));
    packEmailApprove($this->company, $this->export, $this->accountant);
    InvoiceMessages::reexecute($this->company);
    CreditNotes::approveCard($this->company, $waiting, null);
    Outbound::dispatch('2026-11-03 10:05');
    CreditNotes::approveCard($this->company, $sent, null);
    Outbound::dispatch('2026-11-03 10:10');

    expect(app(FakeEmailSender::class)->sent())->toHaveCount(1)
        ->and(InvoiceMessages::sent($this->company))->toHaveCount(1)
        ->and([packEmailSpoken($this->company, $waiting), packEmailSpoken($this->company, $sent)])
        ->toBe(array_fill(0, 2, 'Schváleno, je to hotové. Tenhle balík už účetní odešel dřív, podruhé ho neposílám.'));
});

it('balík, který už odešel, další kartu nemá, ani pro jinou účetní', function () {
    packEmailApprove($this->company, $this->export, $this->accountant);
    $second = AccountantPacks::accountant($this->company, 'eva@ucto.cz', 'Eva Druhá', '+420602555444');
    $raised = [packEmailRaise($this->company, $this->export, $this->accountant), packEmailRaise($this->company, $this->export, $second, 'eva@ucto.cz')];

    expect(array_map(fn (Result $result) => [$result->ok(), $result->data['code'] ?? null], $raised))->toBe(array_fill(0, 2, [false, 'pack_already_sent']));
});

it('účetní změní e-mail mezi kartou a souhlasem: na adresu, kterou karta neříkala, nic neodejde', function () {
    $card = Proposals::id(packEmailRaise($this->company, $this->export, $this->accountant));
    expect(People::run($this->company, new RemovePersonIdentifier($this->accountant, 'email', 'jana@ucto.cz'))->ok())->toBeTrue()
        ->and(People::run($this->company, new AddPersonIdentifier($this->accountant, 'email', 'nova@ucto.cz'))->ok())->toBeTrue();
    CreditNotes::approveCard($this->company, $card, null);

    expect(InvoiceMessages::sent($this->company))->toBe([])
        ->and(packEmailRow($this->company, $this->export)->link_token_hash)->toBeNull()
        ->and(packEmailSpoken($this->company, $card))->toBe('Schváleno, ale nešlo to: E-mail účetní se mezitím změnil, tak podklady neodešly.')
        ->and(packEmailRaise($this->company, $this->export, $this->accountant)->data['code'] ?? null)->toBe('accountant_address_changed');
});

it('e-mail se vrátí jako nedoručený: nová karta pošle balík znovu', function () {
    packEmailApprove($this->company, $this->export, $this->accountant);
    Outbound::dispatch('2026-11-03 10:05');
    [$first] = InvoiceMessages::sent($this->company);
    $receipt = new DeliveryReceipt('email', Addressee::reference($first->id, $first->attempt), OutboundStatus::Failed, 'ses', (string) Str::uuid7(), 'email_bounced');
    expect(app(DeliveryReceipts::class)->record($this->company->id, $receipt))->toBe(ReceiptOutcome::Matched);

    packEmailApprove($this->company, $this->export, $this->accountant);
    Outbound::dispatch('2026-11-03 10:10');

    expect(app(FakeEmailSender::class)->sent())->toHaveCount(2)
        ->and(array_map(fn ($message) => $message->status, InvoiceMessages::sent($this->company)))->toBe([OutboundStatus::Failed, OutboundStatus::Sent]);
});

it('e-mail, který řemeslník vrátil, novému odeslání nebrání', function () {
    packEmailApprove($this->company, $this->export, $this->accountant);
    [$first] = InvoiceMessages::sent($this->company);
    expect(Outbound::undo($this->company, $first->id)->ok())->toBeTrue();

    packEmailApprove($this->company, $this->export, $this->accountant);
    Outbound::dispatch('2026-11-03 10:05');

    expect(app(FakeEmailSender::class)->sent())->toHaveCount(1)
        ->and(array_map(fn ($message) => $message->status, InvoiceMessages::sent($this->company)))->toBe([OutboundStatus::Undone, OutboundStatus::Sent]);
});

it('komu balík poslat nejde, tomu karta nevznikne a důvod má kód', function (Closure $person, string $code) {
    $cards = fn (): int => CompanyContext::run($this->company->id, fn () => DB::table('proposals')->where('type', ApprovalType::NAME)->count());
    $before = $cards();

    $raised = packEmailRaise($this->company, $this->export, $person($this->company, $this->accountant));

    expect([$raised->ok(), $raised->data['code'] ?? null])->toBe([false, $code])
        ->and($cards())->toBe($before);
})->with([
    'účetní bez e-mailu' => [fn (Company $company) => People::create($company, 'Petr Účetní', '+420602555222', [PersonRole::Accountant]), 'accountant_without_email'],
    'zákazník, ne účetní' => [function (Company $company) {
        $customer = People::create($company, 'Karel Zákazník', '+420602555333');
        People::run($company, new AddPersonIdentifier($customer, 'email', 'karel@example.cz'));

        return $customer;
    }, 'not_accountant'],
    'účetní, která řekla „nepište mi“' => [function (Company $company, string $accountant) {
        People::run($company, new SetContactRefusal($accountant, true));

        return $accountant;
    }, 'accountant_refused'],
    'neznámý člověk' => [fn () => (string) Str::uuid7(), 'invalid_payload'],
]);

it('jen hotový platný balík pro účetní: export všech dat ani prošlý balík kartu nemá', function () {
    $everything = packEmailRaise($this->company, AccountantPacks::ready($this->company, null, CompanyDataExport::NAME), $this->accountant);
    Outbound::at('2026-11-17 10:00');
    $expired = packEmailRaise($this->company, $this->export, $this->accountant);

    expect([$everything->data['code'] ?? null, $expired->data['code'] ?? null])->toBe(['pack_unavailable', 'pack_unavailable']);
});

it('připravený neposlaný balík přežije úklid a jde poslat ještě těsně před koncem 14 dní', function () {
    $card = Proposals::id(packEmailRaise($this->company, $this->export, $this->accountant));
    Outbound::at('2026-11-17 09:59');
    $this->artisan('exports:clean')->assertSuccessful();
    CreditNotes::approveCard($this->company, $card, null);
    Outbound::dispatch('2026-11-17 10:04');

    expect(app(FakeEmailSender::class)->sent())->toHaveCount(1);
    $this->get(packEmailLink())->assertOk();
});

it('balík vyprší mezi kartou a souhlasem: nic neodejde a odkaz nevznikne', function () {
    $card = Proposals::id(packEmailRaise($this->company, $this->export, $this->accountant));
    Outbound::at('2026-11-17 10:00');
    CreditNotes::approveCard($this->company, $card, null);

    expect(InvoiceMessages::sent($this->company))->toBe([])
        ->and(packEmailRow($this->company, $this->export)->link_token_hash)->toBeNull()
        ->and(packEmailSpoken($this->company, $card))->toBe('Schváleno, ale nešlo to: Balík pro účetní už není ke stažení, je potřeba ho připravit znovu.');
});

it('podklady se mezi kartou a souhlasem změnily: starý balík neodejde, sestaví se nový a ten odejít jde', function (Closure $change) {
    $export = AccountantPacks::ready($this->company);
    $card = Proposals::id(packEmailRaise($this->company, $export, $this->accountant));
    Outbound::at('2026-11-05 10:00');
    $cost = CompanyContext::run($this->company->id, fn () => DB::table('costs')->orderBy('id')->first());
    $change($this->company, $cost);
    CreditNotes::approveCard($this->company, $card, null);

    expect(InvoiceMessages::sent($this->company))->toBe([])
        ->and(packEmailRow($this->company, $export)->link_token_hash)->toBeNull()
        ->and(packEmailSpoken($this->company, $card))->toBe('Schváleno, ale nešlo to: Balík mezitím zastaral, tak ho připravuju znovu. Až bude hotový, dám ti vědět.');

    $new = CompanyContext::run($this->company->id, fn () => CompanyExport::newest(ExportKinds::ACCOUNTANT, '2026-10-01'));
    expect($new->id)->not->toBe($export)->and($new->state)->toBe(CompanyExport::PREPARING);
    AccountantPacks::build($this->company, $new->id);
    packEmailApprove($this->company, $new->id, $this->accountant);
    Outbound::dispatch('2026-11-05 10:05');

    expect(app(FakeEmailSender::class)->sent())->toHaveCount(1);
})->with([
    'náklad přibyl' => [fn (Company $company) => AccountantPacks::cost($company)],
    'náklad se opravil' => [fn (Company $company, object $cost) => packEmailDone($company, new CorrectCost($cost->id, $cost->version, total: 30000))],
    'náklad se zrušil' => [fn (Company $company, object $cost) => packEmailDone($company, new CancelCost($cost->id))],
    'faktura přibyla' => [fn (Company $company) => GoldenDocuments::issue($company, DocumentDrafts::create($company), [...CreditNotes::INVOICE, 'taxable_date' => '2026-10-30'], now()->toIso8601String())],
]);

it('karta nad balíkem z doby před koncem měsíce po něm schválit nejde, i když se nic nezměnilo', function (Closure $newer, string $spoken, int $exports, int $emails) {
    Outbound::at('2026-11-30 20:00');
    $early = AccountantPacks::ready($this->company, '2026-11-01');
    $card = Proposals::id(packEmailRaise($this->company, $early, $this->accountant));
    Outbound::at('2026-12-01 08:00');
    $newer($this->company, $this->accountant);
    CreditNotes::approveCard($this->company, $card, null);
    Outbound::dispatch('2026-12-01 08:05');

    expect(packEmailRow($this->company, $early)->link_token_hash)->toBeNull()
        ->and(packEmailSpoken($this->company, $card))->toBe('Schváleno, ale nešlo to: '.$spoken)
        ->and(CompanyContext::run($this->company->id, fn () => CompanyExport::query()->where('month', '2026-11-01')->count()))->toBe($exports)
        ->and(app(FakeEmailSender::class)->sent())->toHaveCount($emails);
})->with([
    'nový ještě není' => [fn () => null, 'Balík mezitím zastaral, tak ho připravuju znovu. Až bude hotový, dám ti vědět.', 2, 0],
    'nový je připravený' => [fn (Company $company) => AccountantPacks::ready($company, '2026-11-01'), 'Balík mezitím zastaral a nový už je připravený. Když mi řekneš, pošlu ho účetní.', 2, 0],
    'nový už odešel' => [fn (Company $company, string $accountant) => packEmailApprove($company, AccountantPacks::ready($company, '2026-11-01'), $accountant), 'Tyhle podklady už účetní odešly.', 2, 1],
    'nový také zastaral' => [function (Company $company) {
        AccountantPacks::ready($company, '2026-11-01');
        Outbound::at('2026-12-01 08:01');
        AccountantPacks::cost($company, '2026-11-29');
    }, 'Balík mezitím zastaral, tak ho připravuju znovu. Až bude hotový, dám ti vědět.', 3, 0],
    'nový vypršel' => [function (Company $company) {
        $newer = AccountantPacks::ready($company, '2026-11-01');
        DB::connection(Connections::OWNER)->table('company_exports')->where('id', $newer)->update(['expires_at' => '2026-12-01 07:00Z']);
    }, 'Balík mezitím zastaral, tak ho připravuju znovu. Až bude hotový, dám ti vědět.', 3, 0],
]);

it('karta nad balíkem, od kterého vznikl novější, neodejde, i když se nic nezměnilo; prošlá taky řekne, že nový čeká', function (string $made, string $approved) {
    $card = Proposals::id(packEmailRaise($this->company, $this->export, $this->accountant));
    Outbound::at($made);
    $newer = AccountantPacks::pack($this->company, '2026-10-01');
    Outbound::at($approved);
    CreditNotes::approveCard($this->company, $card, null);

    expect(InvoiceMessages::sent($this->company))->toBe([])
        ->and(packEmailSpoken($this->company, $card))->toBe('Schváleno, ale nešlo to: Balík mezitím zastaral a nový už je připravený. Když mi řekneš, pošlu ho účetní.')
        ->and(CompanyContext::run($this->company->id, fn () => CompanyExport::query()->count()))->toBe(2);

    AccountantPacks::send($this->company, $this->accountant, $newer);
})->with([
    'starší ještě platí' => ['2026-11-10 10:00', '2026-11-12 10:00'],
    'oba vznikly ve stejnou vteřinu' => ['2026-11-03 10:00', '2026-11-03 10:05'],
    'starší už vypršel' => ['2026-11-10 10:00', '2026-11-18 10:00'],
]);

it('jediný náklad měsíce se mezi kartou a souhlasem zrušil: nic neodejde a řekne, že není co poslat', function () {
    $card = Proposals::id(packEmailRaise($this->company, $this->export, $this->accountant));
    Outbound::at('2026-11-05 10:00');
    packEmailDone($this->company, new CancelCost((string) CompanyContext::run($this->company->id, fn () => DB::table('costs')->value('id'))));
    CreditNotes::approveCard($this->company, $card, null);

    expect(InvoiceMessages::sent($this->company))->toBe([])
        ->and(packEmailSpoken($this->company, $card))->toBe('Schváleno, ale nešlo to: Za říjen 2026 nejsou žádné vystavené doklady ani náklady, balík pro účetní by byl prázdný.');
});

it('co balík nemění, poslání nebrání: náklad nebo balík jiného měsíce, neúspěšný novější, část balíku, která se nesložila', function (Closure $given) {
    $card = Proposals::id(packEmailRaise($this->company, $this->export, $this->accountant));
    Outbound::at('2026-11-05 10:00');
    $given($this->company, $this->export);
    CreditNotes::approveCard($this->company, $card, null);
    Outbound::dispatch('2026-11-05 10:05');

    expect(app(FakeEmailSender::class)->sent())->toHaveCount(1);
})->with([
    'náklad jiného měsíce' => [fn (Company $company) => AccountantPacks::cost($company, '2026-11-04')],
    'hotový balík jiného měsíce' => [fn (Company $company) => AccountantPacks::ready($company, '2026-09-01')],
    'novější balík se nepodařil' => [fn (Company $company) => new BuildExport($company->id, (string) packEmailDone($company, new StartExport(ExportKinds::ACCOUNTANT, LocalDate::fromString('2026-10-01')))->data['export_id'])->failed(new RuntimeException('disk'))],
    'část, která se nesložila' => [fn (Company $company, string $export) => DB::connection(Connections::OWNER)->table('company_export_items')->where('export_id', $export)->delete()],
]);

it('výmaz zákazníka zahodí neodeslaný balík i s archivem a nový jeho zakázku ani popis nákladu nenese', function () {
    $customer = People::create($this->company, 'Karel Zákazník', '+420602555333');
    $job = Jobs::create($this->company, $customer, 'Koupelna u Karla');
    packEmailDone($this->company, new RecordCost(CostOrigin::Spoken, null, $job, null, '2026-10-05', 9900, 'CZK', null, [], 'Dlažba pro Karla'));
    $export = AccountantPacks::ready($this->company);
    $card = Proposals::id(packEmailRaise($this->company, $export, $this->accountant));
    expect(packEmailCosts($this->company, $export))->toContain('Koupelna u Karla')->toContain('Dlažba pro Karla');

    Outbound::at('2026-11-05 10:00');
    packEmailDone($this->company, new ErasePerson($customer));
    CreditNotes::approveCard($this->company, $card, null);

    expect(app(ArchiveStore::class)->find($this->company->id, $export))->toBeNull()
        ->and(InvoiceMessages::sent($this->company))->toBe([])
        ->and(packEmailSpoken($this->company, $card))->toBe('Schváleno, ale nešlo to: Balík pro účetní už není ke stažení, je potřeba ho připravit znovu.')
        ->and(packEmailCosts($this->company, AccountantPacks::ready($this->company)))->toContain('99,00')->not->toContain('Karla');
});

it('výmaz zákazníka nechá balík, který účetní odešel', function () {
    $customer = People::create($this->company, 'Karel Zákazník', '+420602555333');
    packEmailApprove($this->company, $this->export, $this->accountant);
    Outbound::dispatch('2026-11-03 10:05');
    packEmailDone($this->company, new ErasePerson($customer));

    $this->get(packEmailLink())->assertOk();
});

it('výmaz zákazníka ukončí balík, který se právě připravuje, a řemeslník se to dozví', function () {
    $customer = People::create($this->company, 'Karel Zákazník', '+420602555333');
    $export = (string) packEmailDone($this->company, new StartExport(ExportKinds::ACCOUNTANT, LocalDate::fromString('2026-10-01')))->data['export_id'];
    packEmailDone($this->company, new ErasePerson($customer));
    AccountantPacks::build($this->company, $export);

    expect(packEmailRow($this->company, $export)->state)->toBe(CompanyExport::FAILED)
        ->and(app(ArchiveStore::class)->find($this->company->id, $export))->toBeNull()
        ->and(CompanyContext::run($this->company->id, fn () => Proposal::query()->where('subject_id', $export)->get()->map(fn (Proposal $notice) => $notice->payload['text'])->all()))
        ->toBe(['Balík pro účetní za říjen 2026 se nepodařilo připravit. Zkus to prosím znovu.']);
});

it('účetní řekne „nepište mi“ mezi kartou a souhlasem: nic neodejde a platnost balíku se nezmění', function () {
    $card = Proposals::id(packEmailRaise($this->company, $this->export, $this->accountant));
    $before = packEmailRow($this->company, $this->export);
    People::run($this->company, new SetContactRefusal($this->accountant, true));
    CreditNotes::approveCard($this->company, $card, null);
    $path = (string) app(ArchiveStore::class)->find($this->company->id, $this->export);

    expect(InvoiceMessages::sent($this->company))->toBe([])
        ->and(packEmailRow($this->company, $this->export))->toEqual($before)
        ->and(filemtime($path))->toBe(CarbonImmutable::parse($before->expires_at)->getTimestamp())
        ->and(packEmailSpoken($this->company, $card))->toBe('Schváleno, ale nešlo to: Účetní si nepřeje dostávat zprávy.');
});

it('archiv mezitím zmizel z disku: nic neodejde a prázdný nevznikne', function () {
    $card = Proposals::id(packEmailRaise($this->company, $this->export, $this->accountant));
    app(ArchiveStore::class)->discard($this->company->id, $this->export);
    CreditNotes::approveCard($this->company, $card, null);

    expect(InvoiceMessages::sent($this->company))->toBe([])
        ->and(packEmailRow($this->company, $this->export)->link_token_hash)->toBeNull()
        ->and(app(ArchiveStore::class)->find($this->company->id, $this->export))->toBeNull();
});

it('člověk před odesláním přijde o roli účetní: e-mail s odkazem neodejde', function () {
    packEmailApprove($this->company, $this->export, $this->accountant);
    expect(People::run($this->company, new RemovePersonRole($this->accountant, PersonRole::Accountant))->ok())->toBeTrue();
    Outbound::dispatch('2026-11-03 10:05');

    expect(app(FakeEmailSender::class)->sent())->toBe([]);
});

it('odkaz platí 14 dní a přežije úklid exportů, potom je 410; neznámý token je 404', function () {
    packEmailApprove($this->company, $this->export, $this->accountant);
    Outbound::dispatch('2026-11-03 10:05');
    $link = packEmailLink();

    Outbound::at('2026-11-17 09:59');
    app(ArchiveStore::class)->clean(CarbonImmutable::now());
    $this->get($link)->assertOk();
    Outbound::at('2026-11-17 10:00');
    $this->get($link)->assertStatus(410)->assertSee('Tento odkaz už neplatí')->assertHeader('Referrer-Policy', 'no-referrer');
    app(ArchiveStore::class)->clean(CarbonImmutable::now());

    expect(app(ArchiveStore::class)->find($this->company->id, $this->export))->toBeNull();
    $this->get('/b/'.Str::random(43))->assertNotFound()->assertSee('Tento odkaz už neplatí');
    $this->get('/b/'.str_repeat('a', 65))->assertNotFound();
});

it('odkaz dá jen balík své firmy a cizí balík firma poslat nejde', function () {
    $other = Companies::create('Novák střechy');
    $foreign = AccountantPacks::ready($other);
    $person = AccountantPacks::accountant($other, 'eva@ucto.cz');
    packEmailApprove($this->company, $this->export, $this->accountant);
    packEmailApprove($other, $foreign, $person, 'eva@ucto.cz');
    Outbound::dispatch('2026-11-03 10:05');
    $served = [];
    foreach (app(FakeEmailSender::class)->sent() as $email) {
        $path = $this->get(Str::before(substr($email->text, (int) strpos($email->text, '/b/')), ' '))->assertOk()->baseResponse->getFile()->getPathname();
        $served[$email->to] = [basename(dirname($path)), basename($path, '.zip')];
    }

    expect($served)->toEqualCanonicalizing(['jana@ucto.cz' => [$this->company->id, $this->export], 'eva@ucto.cz' => [$other->id, $foreign]])
        ->and(Proposals::raise($this->company, ApprovalType::NAME, [
            'command' => ['type' => SendAccountantPackCommand::NAME, 'input' => ['export_id' => $foreign, 'person_id' => $this->accountant, 'email' => 'jana@ucto.cz']],
        ], $this->export, subjectType: ExportSubject::NAME)->data['code'] ?? null)->toBe('invalid_payload');
});

it('funkce pro token vrátí jen ID firmy a jen aplikaci', function () {
    $function = DB::selectOne("select pg_get_function_result(p.oid) as result, p.prosecdef, p.proconfig::text as config from pg_proc p where proname = 'find_company_id_by_export_token'");

    expect($function->result)->toBe('uuid')->and($function->prosecdef)->toBeTrue()->and($function->config)->toBe('{"search_path=pg_catalog, pg_temp"}')
        ->and(DB::scalar("select has_function_privilege('public', 'public.find_company_id_by_export_token(text)', 'EXECUTE')"))->toBeFalse();
});
