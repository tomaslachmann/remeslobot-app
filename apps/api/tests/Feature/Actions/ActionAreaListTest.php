<?php

use App\Domain\Actions\Risk\ActionArea;
use App\Domain\Actions\Risk\ActionAreas;
use App\Domain\Appointments\Actions\AcceptOfferedTime;
use App\Domain\Appointments\Actions\CancelForTradesman;
use App\Domain\Appointments\Actions\HoldAppointment;
use App\Domain\Appointments\Actions\ProposeAppointmentTime;
use App\Domain\Appointments\Actions\ReleaseAppointment;
use App\Domain\Documents\Actions\IssueCreditNote;
use App\Domain\Documents\Actions\IssueDocument;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Exports\Actions\SharePack;
use App\Domain\Files\Internal\Actions\DeleteFile;
use App\Domain\Papers\Actions\ReleasePaper;
use App\Domain\PriceList\Actions\ChangePriceListItemPrice;
use App\Domain\Rooms\Outbound\TemplateAreas\AccountantPack\AccountantPackArea;
use App\Domain\Rooms\Outbound\TemplateAreas\Appointments\AppointmentsArea;
use App\Domain\Rooms\Outbound\TemplateAreas\InvoiceFacts\InvoiceFactsArea;
use App\Domain\Rooms\Outbound\TemplateAreas\MessageReceipts\MessageReceiptsArea;
use App\Domain\Rooms\Outbound\TemplateAreas\Messages\MessagesArea;
use App\Domain\Rooms\Outbound\TemplateAreas\Money\MoneyArea;
use App\Domain\Rooms\Outbound\TemplateAreas\Papers\PapersArea;
use App\Domain\Rooms\Outbound\TemplateAreas\QuoteFollowUps\QuoteFollowUpsArea;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateAreas;
use Tests\Support\Arch\ActionTypes;
use Tests\Support\Risk\UndeclaredCommit;

/*
 * Zařazení typů akcí do oblastí samostatnosti (#1613, zúžení 5. 12. 2026), zapsané nezávisle na značkách: každé
 * zařazení je vidět v diffu a v review. Typ, který tu není, oblast nemá a povolení oblasti nedostane; akce na povolení
 * to deklaruje výslovně (`WithoutArea`, hlídá `tests/Arch/ActionAreasTest.php`). Tabulku zařazení schvaluje zakladatel
 * (#1613).
 */

/**
 * Schválené zařazení: typ akce → oblast.
 *
 * @return array<class-string, string>
 */
function approvedActionAreas(): array
{
    return [
        // Potvrzení nabídnutého času na „ano“ zákazníka: výklad orchestrátora podle zakladatele 5. 12. 2026 „bara ma podrzet
        // termin a potvrdit sama“ a „kazda akce je i autoriazce dohoda“; potvrdí zakladatel v PR #1969 (#1615).
        AcceptOfferedTime::class => 'appointments',
        // Zrušení termínu z pokynu řemeslníka: zakladatel 8. 12. 2026 „Vše do termínů (Doporučeno)“ (#1613 část C).
        CancelForTradesman::class => 'appointments',
        // Zakladatel 5. 12. 2026: „bara ma podrzet termin a potvrdit sama a remeslnik az pozdeji to kdyztak zrusit“ (#1791).
        HoldAppointment::class => 'appointments',
        // Přesun termínu z pokynu řemeslníka: zakladatel 8. 12. 2026 „Vše do termínů (Doporučeno)“ (#1601).
        ProposeAppointmentTime::class => 'appointments',
        // Uvolnění termínu, který zákazník do lhůty nepotvrdil: zakladatel 23. 12. 2026 „Bára sama podle dohody (Doporučeno)“ (#231).
        ReleaseAppointment::class => 'appointments',
        // Vystavení faktury: #1613 „vystavení dokladu → peníze“, #1617; povolí ho jen podepsaná dohoda.
        IssueDocument::class => 'money',
        // Podklady pro účetní (#1626): vlastní oblast bez výchozí dohody, zakladatel 25. 11. 2026 „Pokaždé se zeptá (Doporučeno)“ (#72).
        SharePack::class => 'accountant_pack',
        // Poslání dokumentu zákazníkovi (#2288): zakladatel 23. 12. 2026 „Napřed karta, dohodou lze povolit (Doporučeno)“.
        ReleasePaper::class => 'papers',
    ];
}

test('každý typ akce má oblast podle schválené tabulky, ostatní žádnou', function () {
    $areas = app(ActionAreas::class);
    $actual = [];
    foreach (ActionTypes::all() as $type) {
        $area = $areas->of($type);
        if ($area !== null) {
            $actual[$type] = $area->name();
        }
    }

    expect($actual)->toBe(approvedActionAreas());
});

test('typ bez deklarace nebo výslovně bez oblasti oblast nemá, ani akce s penězi nebo závazkem', function (string $type) {
    expect(app(ActionAreas::class)->of($type))->toBeNull();
})->with([
    // Zakladatel 25. 11. 2026 (#1613): ceník a mazání „Vždy kartou s Face ID“, i po povolení peněz.
    'změna ceny v ceníku' => ChangePriceListItemPrice::class,
    'smazání souboru' => DeleteFile::class,
    'dobropis' => IssueCreditNote::class,
    // Zakladatel 8. 12. 2026: ruční platba „Vždy kartou (Doporučeno)“, i po dohodě o penězích.
    'ruční platba' => RecordManualPayment::class,
    'testovací závazek bez deklarace' => UndeclaredCommit::class,
    // Brána rozhoduje o šabloně z myšlení třídou její oblasti (`MessageTemplate::area()`): modul těchto oblastí značku
    // nenese, takže šablona povolení oblasti nedostane a jde dál na kartu.
    'šablona o penězích' => MoneyArea::class,
    'šablona o částce a splatnosti faktury' => InvoiceFactsArea::class,
    'šablona zpráv' => MessagesArea::class,
    'šablona podkladů pro účetní' => AccountantPackArea::class,
    'šablona dokumentů' => PapersArea::class,
]);

test('šablona povolení své oblasti dostane jen v oblastech, kde to zakladatel rozhodl', function (string $area, string $name) {
    expect(app(ActionAreas::class)->of($area)?->name())->toBe($name);
})->with([
    // Zakladatel 17. 12. 2026 (#56): „Obojí řídí dohoda (Doporučeno)“.
    'připomenutí nabídky' => [QuoteFollowUpsArea::class, 'quote_follow_ups'],
    // Zakladatel 25. 12. 2026 (#56): „i neutralni sablony ma ridit dohoda“, „vsechny akce jsou rizene dohodou“.
    'termíny' => [AppointmentsArea::class, 'appointments'],
    'potvrzení přijetí' => [MessageReceiptsArea::class, 'message_receipts'],
]);

test('klíče oblastí akcí jsou jména oblastí šablon (jeden seznam)', function () {
    expect(app(ActionAreas::class)->names())->toEqualCanonicalizing(app(TemplateAreas::class)->names());
});

/** Testovací oblast `$name`, jejíž značkou je `$marker`. */
function actionAreaWithMarker(string $name, string $marker): ActionArea
{
    return new class($name, $marker) implements ActionArea
    {
        public function __construct(private string $areaName, private string $marker) {}

        public function name(): string
        {
            return $this->areaName;
        }

        public function markers(): array
        {
            return [$this->marker];
        }
    };
}

// Mutace #1795: registr sám odmítne typ ve dvou oblastech, ne jen arch test nad deklaracemi v kódu.
test('typ se značkou dvou oblastí registr odmítne, typ s jednou oblast dostane', function () {
    $areas = new ActionAreas([actionAreaWithMarker('first', UndeclaredCommit::class), actionAreaWithMarker('second', UndeclaredCommit::class), actionAreaWithMarker('third', IssueDocument::class)]);

    expect(fn () => $areas->of(UndeclaredCommit::class))->toThrow(LogicException::class, 'deklaruje víc oblastí')
        ->and($areas->of(IssueDocument::class)?->name())->toBe('third');
});
