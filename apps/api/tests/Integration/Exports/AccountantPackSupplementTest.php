<?php

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Costs\Actions\CancelCost;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\CostOrigin;
use App\Domain\Documents\Rendering\RenderDocumentPdf;
use App\Domain\Exports\Actions\SharePack;
use App\Domain\Exports\BuildExport;
use App\Domain\Exports\CompanyExport;
use App\Domain\Exports\Kinds\ExportKinds;
use App\Domain\Exports\Messages\UnsentMonths;
use App\Domain\Files\Files;
use App\Domain\Files\Internal\Jobs\ScanFileObject;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\Proposals\Commands\SendAccountantPack\SendAccountantPackCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\Export\ExportSubject;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\GoldenDocuments;
use Tests\Support\Exports\AccountantPacks;
use Tests\Support\Files\FileFixtures;
use Tests\Support\Outbound;
use Tests\Support\Proposals;

/*
 * Doplněk podle toho, co účetní opravdu dostala (#2473; zakladatel 26. 12. 2026: „Ano, jako doplněk (Doporučeno)“).
 * Listopadový balík vznikne 20. 11., náklad z 22. 11. přibyde až po něm, 1. 12. může vzniknout nový listopadový.
 *
 * | Listopad z 20. 11. | Přibyl náklad | Nový listopad | Prosincový balík nese z listopadu |
 * |---|---|---|---|
 * | odeslaný | ano | není | náklad jako doplněk |
 * | odeslaný | ano | neposlaný | náklad jako doplněk |
 * | odeslaný | ano | poslání vrácené | náklad jako doplněk |
 * | odeslaný | ano | odeslaný (i ve frontě) | nic |
 * | odeslaný | ne | není, neposlaný, odeslaný | nic |
 * | neposlaný | ano, ne | není, neposlaný | nic: listopad se pošle zvlášť a oznámení i karta prosince ho připomenou |
 * | neposlaný | ano | odeslaný | nic |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    config(['files.root' => sys_get_temp_dir().'/pack-supplement-'.Str::uuid7()]);
    Queue::fake([BuildExport::class, RenderDocumentPdf::class, ScanFileObject::class]);
    Outbound::at('2026-11-20 10:00');
    $this->company = GoldenDocuments::company(false);
    $this->accountant = AccountantPacks::accountant($this->company);
    $this->send = fn (string $export) => AccountantPacks::send($this->company, $this->accountant, $export);
    /** Listopad odešel 20. 11., náklad přibyl 22. 11. a 1. 12. vznikl nový listopadový balík; vrátí ho. */
    $this->rebuilt = function (): string {
        ($this->send)(AccountantPacks::ready($this->company, '2026-11-01'));
        Outbound::at('2026-11-22 10:00');
        AccountantPacks::cost($this->company, '2026-11-22');
        Outbound::at('2026-12-01 07:00');

        return AccountantPacks::pack($this->company, '2026-11-01');
    };
});

afterEach(function () {
    File::deleteDirectory(config('files.root'));
    Outbound::resetClock();
});

/** @return list<string> dny nákupu nákladů, které balík nese */
function supplementDays(Company $company, string $export): array
{
    return CompanyContext::run($company->id, fn () => DB::table('company_export_items')->join('costs', 'costs.id', '=', 'company_export_items.item_id')
        ->where('export_id', $export)->orderBy('purchased_on')->pluck('purchased_on')->all());
}

it('prosincový balík nese z listopadu to, co účetní nedostala, a nic podruhé', function (bool $sent, bool $added, ?string $newer, array $expected) {
    $november = AccountantPacks::ready($this->company, '2026-11-01');
    $sent && ($this->send)($november);
    Outbound::at('2026-11-22 10:00');
    $added && AccountantPacks::cost($this->company, '2026-11-22');
    Outbound::at('2026-12-01 07:00');
    if ($newer !== null) {
        $again = AccountantPacks::pack($this->company, '2026-11-01');
        $newer === 'neposlaný' || ($this->send)($again);
        if ($newer === 'vrácený') {
            $message = CompanyContext::run($this->company->id, fn () => SharePack::messageWith($again));
            expect(Outbound::undo($this->company, $message->id)->ok())->toBeTrue();
        }
    }
    Outbound::at('2027-01-01 07:00');

    expect(supplementDays($this->company, AccountantPacks::ready($this->company, '2026-12-01')))->toBe([...$expected, '2026-12-02']);
})->with([
    'odeslaný, přibylo, nový není' => [true, true, null, ['2026-11-22']],
    'odeslaný, přibylo, nový neposlaný' => [true, true, 'neposlaný', ['2026-11-22']],
    'odeslaný, přibylo, poslání nového vrácené' => [true, true, 'vrácený', ['2026-11-22']],
    'odeslaný, přibylo, nový odeslaný' => [true, true, 'odeslaný', []],
    'odeslaný, nepřibylo, nový není' => [true, false, null, []],
    'odeslaný, nepřibylo, nový neposlaný' => [true, false, 'neposlaný', []],
    'odeslaný, nepřibylo, nový odeslaný' => [true, false, 'odeslaný', []],
    'neposlaný, nepřibylo, nový není' => [false, false, null, []],
    'neposlaný, přibylo, nový není' => [false, true, null, []],
    'neposlaný, přibylo, nový neposlaný' => [false, true, 'neposlaný', []],
    'neposlaný, přibylo, nový odeslaný' => [false, true, 'odeslaný', []],
]);

it('nový listopad odejde až po přípravě prosince: prosinec s doplňkem už neodejde a sestaví se bez něj', function () {
    $november = ($this->rebuilt)();
    Outbound::at('2026-12-10 10:00');
    $december = AccountantPacks::ready($this->company, '2026-12-01');
    expect(supplementDays($this->company, $december))->toBe(['2026-11-22', '2026-12-02']);
    $card = Proposals::raise($this->company, ApprovalType::NAME, [
        'command' => ['type' => SendAccountantPackCommand::NAME, 'input' => ['export_id' => $december, 'person_id' => $this->accountant, 'email' => 'jana@ucto.cz']],
    ], $december, subjectType: ExportSubject::NAME);

    Outbound::at('2026-12-11 10:00');
    ($this->send)($november);
    CreditNotes::approveCard($this->company, Proposals::id($card), null);

    $new = CompanyContext::run($this->company->id, fn () => CompanyExport::newest(ExportKinds::ACCOUNTANT, '2026-12-01'));
    expect(CompanyContext::run($this->company->id, fn () => SharePack::messageWith($december)))->toBeNull()
        ->and($new?->id)->not->toBe($december);
    AccountantPacks::build($this->company, $new->id);
    ($this->send)($new->id);
    expect(supplementDays($this->company, $new->id))->toBe(['2026-12-02']);
});

it('doplněk z odeslaného prosince lednový balík neopakuje; z neposlaného ho převezme', function (bool $sent, array $expected) {
    ($this->rebuilt)();
    Outbound::at('2027-01-01 07:00');
    $december = AccountantPacks::ready($this->company, '2026-12-01');
    $sent && ($this->send)($december);
    Outbound::at('2027-02-01 07:00');

    expect(supplementDays($this->company, AccountantPacks::ready($this->company, '2027-01-01')))->toBe([...$expected, '2027-01-02'])
        // Znovu složený prosinec svůj doplněk neztratí.
        ->and(supplementDays($this->company, AccountantPacks::pack($this->company, '2026-12-01')))->toBe(['2026-11-22', '2026-12-02']);
})->with(['odeslaný' => [true, []], 'neposlaný' => [false, ['2026-11-22']]]);

it('nový listopad odejde až po prosinci: znovu složený prosinec náklad z něj už neopakuje', function () {
    $november = ($this->rebuilt)();
    Outbound::at('2026-12-10 10:00');
    $december = AccountantPacks::ready($this->company, '2026-12-01');
    ($this->send)($december);
    ($this->send)($november);
    Outbound::at('2027-01-01 07:00');

    expect(supplementDays($this->company, $december))->toBe(['2026-11-22', '2026-12-02'])
        ->and(supplementDays($this->company, AccountantPacks::pack($this->company, '2026-12-01')))->toBe(['2026-12-02']);
});

it('tři měsíce po sobě: prosinec s doplňkem neodešel a převzal ho leden, znovu složený prosinec ho neopakuje', function () {
    ($this->rebuilt)();
    Outbound::at('2027-01-01 07:00');
    $december = AccountantPacks::ready($this->company, '2026-12-01');
    Outbound::at('2027-02-01 07:00');
    $january = AccountantPacks::ready($this->company, '2027-01-01');
    ($this->send)($january);

    expect([supplementDays($this->company, $december), supplementDays($this->company, $january)])->toBe([['2026-11-22', '2026-12-02'], ['2026-11-22', '2027-01-02']])
        ->and(CompanyContext::run($this->company->id, fn () => SharePack::outdated(CompanyExport::query()->findOrFail($december))))->toBeTrue()
        ->and(supplementDays($this->company, AccountantPacks::pack($this->company, '2026-12-01')))->toBe(['2026-12-02']);
});

it('nový listopad se vrátil až po odeslání prosince: náklad převezme leden', function () {
    $november = ($this->rebuilt)();
    Outbound::at('2026-12-10 10:00');
    ($this->send)($november);
    $december = AccountantPacks::ready($this->company, '2026-12-01');
    ($this->send)($december);
    $message = CompanyContext::run($this->company->id, fn () => SharePack::messageWith($november));
    expect(Outbound::undo($this->company, $message->id)->ok())->toBeTrue();
    Outbound::at('2027-02-01 07:00');

    expect(supplementDays($this->company, $december))->toBe(['2026-12-02'])
        ->and(supplementDays($this->company, AccountantPacks::ready($this->company, '2027-01-01')))->toBe(['2026-11-22', '2027-01-02']);
});

it('starší měsíc, který účetní neodešel, připomene oznámení i karta, dokud neodejde', function () {
    AccountantPacks::cost($this->company, '2026-09-15');
    $november = AccountantPacks::ready($this->company, '2026-11-01');
    Outbound::at('2027-01-01 07:00');
    // Budoucí ani vlastní měsíc se nepřipomíná.
    AccountantPacks::cost($this->company, '2027-01-01');
    $december = AccountantPacks::ready($this->company, '2026-12-01');
    $card = fn (string $export): Proposal => Proposals::load($this->company, Proposals::id(Proposals::raise($this->company, ApprovalType::NAME, [
        'command' => ['type' => SendAccountantPackCommand::NAME, 'input' => ['export_id' => $export, 'person_id' => $this->accountant, 'email' => 'jana@ucto.cz']],
    ], $export, subjectType: ExportSubject::NAME)));
    $notice = fn (string $export): string => CompanyContext::run($this->company->id, fn () => app(ExportKinds::class)->get(ExportKinds::ACCOUNTANT)->readyText(CompanyExport::query()->findOrFail($export)));
    $both = ' Podklady za září 2026 a listopad 2026 jsem účetní ještě neposlala. Když mi řekneš, nachystám je k odeslání.';
    $september = ' Podklady za září 2026 jsem účetní ještě neposlala. Když mi řekneš, nachystám je k odeslání.';

    $waiting = $card($december);
    expect($notice($december))->toBe('Balík pro účetní za prosinec 2026 je připravený. Když mi řekneš, pošlu ho účetní.'.$both)
        ->and($waiting->payload['text'])->toBe('Poslat balík pro účetní za prosinec 2026 na jana@ucto.cz (Jana Účetní)? Odkaz v e-mailu bude platit 14 dní.'.$both)
        ->and($notice($november))->toEndWith($september);

    ($this->send)(AccountantPacks::pack($this->company, '2026-11-01'));
    expect($notice($december))->toEndWith('pošlu ho účetní.'.$september);

    // Karta z doby, kdy listopad ještě chyběl, jde schválit dál.
    CreditNotes::approveCard($this->company, $waiting->id, null);
    ($this->send)(AccountantPacks::pack($this->company, '2026-09-01'));
    expect(CompanyContext::run($this->company->id, fn () => SharePack::messageWith($december)))->not->toBeNull()
        ->and($notice($december))->toEndWith('pošlu ho účetní.');
});

it('starší měsíc jen s fakturou se připomene, se zrušeným nákladem ne', function () {
    GoldenDocuments::issue($this->company, DocumentDrafts::create($this->company), [...CreditNotes::INVOICE, 'taxable_date' => '2026-10-30'], now()->toIso8601String());
    AccountantPacks::cost($this->company, '2026-09-15');
    $cost = (string) CompanyContext::run($this->company->id, fn () => DB::table('costs')->value('id'));
    expect(CompanyActions::run($this->company, new CancelCost($cost), actor: Actor::tradesman($this->company->id, Proposals::tradesman($this->company)))->ok())->toBeTrue();
    $november = AccountantPacks::ready($this->company, '2026-11-01');

    expect(CompanyContext::run($this->company->id, fn () => UnsentMonths::before(CompanyExport::query()->findOrFail($november))))
        ->toBe('Podklady za říjen 2026 jsem účetní ještě neposlala. Když mi řekneš, nachystám je k odeslání.');
});

it('starší měsíce se připomenou od nejstaršího a každý jednou, i měsíc jen s nákladem bez data nákupu', function () {
    Outbound::at('2026-08-15 10:00');
    FileFixtures::bindRetention();
    $photo = app(Files::class)->storeTrusted(Actor::system($this->company->id), FileFixtures::stream(FileFixtures::png('bez-data')), 'company', $this->company->id, 'communication');
    $undated = CompanyActions::run($this->company, new RecordCost(CostOrigin::ReceiptPhoto, $photo, null, 'Hornbach Brno', null, 20005, 'CZK', null, ['purchased_on']), actor: Actor::tradesman($this->company->id, Proposals::tradesman($this->company)));
    expect($undated->ok())->toBeTrue((string) $undated->reason);
    Outbound::at('2026-11-20 10:00');
    GoldenDocuments::issue($this->company, DocumentDrafts::create($this->company), [...CreditNotes::INVOICE, 'taxable_date' => '2026-10-30'], now()->toIso8601String());
    AccountantPacks::cost($this->company, '2026-10-15');
    AccountantPacks::cost($this->company, '2026-09-15');
    $november = AccountantPacks::ready($this->company, '2026-11-01');

    expect(CompanyContext::run($this->company->id, fn () => UnsentMonths::before(CompanyExport::query()->findOrFail($november))))
        ->toBe('Podklady za srpen 2026, září 2026 a říjen 2026 jsem účetní ještě neposlala. Když mi řekneš, nachystám je k odeslání.');
});

it('připomene nejvýš tři poslední neodeslané měsíce, měsíc bez podkladů se nepočítá', function (array $days, string $months) {
    Outbound::at('2027-01-01 07:00');
    foreach ($days as $day) {
        AccountantPacks::cost($this->company, $day);
    }
    $december = AccountantPacks::ready($this->company, '2026-12-01');

    expect(CompanyContext::run($this->company->id, fn () => UnsentMonths::before(CompanyExport::query()->findOrFail($december))))
        ->toBe("Podklady za {$months} jsem účetní ještě neposlala. Když mi řekneš, nachystám je k odeslání.");
})->with([
    'jeden' => [['2026-11-05'], 'listopad 2026'],
    'tři s mezerou' => [['2026-05-05', '2026-08-05', '2026-11-05'], 'květen 2026, srpen 2026 a listopad 2026'],
    'čtyři' => [['2026-08-05', '2026-09-05', '2026-10-05', '2026-11-05'], 'září 2026, říjen 2026 a listopad 2026'],
    'pět s mezerami a dvěma náklady v měsíci' => [['2026-03-05', '2026-05-05', '2026-07-05', '2026-09-05', '2026-11-05', '2026-11-06'], 'červenec 2026, září 2026 a listopad 2026'],
]);

it('nachystané připomenuté měsíce nesou jen své podklady; starší se ozve, až ty novější odejdou', function () {
    Outbound::at('2027-01-01 07:00');
    foreach (['2026-08-05', '2026-09-05', '2026-10-05', '2026-11-05'] as $day) {
        AccountantPacks::cost($this->company, $day);
    }
    $december = AccountantPacks::ready($this->company, '2026-12-01');
    $reminder = fn (): ?string => CompanyContext::run($this->company->id, fn () => UnsentMonths::before(CompanyExport::query()->findOrFail($december)));
    expect($reminder())->toStartWith('Podklady za září 2026, říjen 2026 a listopad 2026 ');

    foreach (['2026-09', '2026-10', '2026-11'] as $month) {
        $pack = AccountantPacks::pack($this->company, "{$month}-01");
        expect(supplementDays($this->company, $pack))->toBe(["{$month}-05"]);
        ($this->send)($pack);
    }

    expect($reminder())->toStartWith('Podklady za srpen 2026 jsem');
});

it('výmaz účetní: listopad nová nemá, takže se místo doplňku připomene celý', function () {
    ($this->send)(AccountantPacks::ready($this->company, '2026-11-01'));
    Outbound::at('2026-11-22 10:00');
    AccountantPacks::cost($this->company, '2026-11-22');
    expect(CompanyActions::run($this->company, new ErasePerson($this->accountant), actor: Actor::tradesman($this->company->id, Proposals::tradesman($this->company)))->ok())->toBeTrue();
    Outbound::at('2027-01-01 07:00');
    $december = AccountantPacks::ready($this->company, '2026-12-01');

    expect(supplementDays($this->company, $december))->toBe(['2026-12-02'])
        ->and(CompanyContext::run($this->company->id, fn () => UnsentMonths::before(CompanyExport::query()->findOrFail($december))))->toContain('za listopad 2026 ')
        ->and(supplementDays($this->company, AccountantPacks::pack($this->company, '2026-11-01')))->toBe(['2026-11-02', '2026-11-22']);
});
