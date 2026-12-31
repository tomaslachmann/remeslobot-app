<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Invoice\InvoiceClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\InvoiceLines\InvoiceLinesClaim;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Documents\Messages\Issued\IssuedMessageKey;
use App\Domain\Proposals\Commands\Outcome\IssuedDocumentMessage;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\SendWhen;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\GoldenDocuments;
use Tests\Support\Documents\GoldenTotals;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Tvrzení `invoice_lines` přes šev tahu se slepým fake modelem (#635, zakladatel 17. 12. 2026: „Doplnit položky do
 * tohoto PR (Doporučeno)“): zákazník se zeptá, co je na faktuře, a Bára mu řekne položky. Model dá jen id faktury;
 * název, množství s jednotkou a cenu položky skládá kód z řádků dokladu v databázi. Faktura `CreditNotes::INVOICE`
 * (neplátce, pokládka paušálem 9 930 Kč a 8 h práce po 650 Kč, 15 130 Kč, splatná 19. 11. 2026); „dnes“ je 9. 11. 2026.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „co je na faktuře?“, bez dohod | karta; po schválení věta s položkami z dokladu, opora kontroly nese položky bez jednotkové ceny |
 * | plátce s cenou bez DPH v hotovosti | ceny položek s DPH a zaokrouhlení: dají dohromady částku z `invoice`; jednotková cena v opoře není |
 * | název položky s koncem řádku | jeden odstavec jako na tištěném dokladu |
 * | položky i částka v jedné odpovědi (`invoice_lines` + `invoice`) | obě fráze z dokladu |
 * | víc než 8 položek | prvních 8 a „, další položky najdete na faktuře“, bez zaokrouhlení hotovosti |
 * | faktura, kterou zákazník dostal, i po části úhrady | známý údaj: odejde rovnou (položky se platbami nemění) |
 * | karta s `invoice` (i s položkami) u faktury nezaplacené, po části úhrady, uhrazené | po schválení odejde text karty |
 * | cizí doklad (jiný zákazník, jiná firma), dobropis, koncept | nic: rada zjistit doklady nástrojem |
 */

uses(CleanDatabase::class);

// Fráze je celá věta z kódu i s číslem dokladu; model kolem ní píše jen pozdrav (živá zkouška #2099, rozhodl orchestrátor).
const INVOICE_LINES_PHRASE = 'Na faktuře 2026000001 je: Pokládka podlahy (1 paušál, 9 930 Kč), Práce (8 h, 5 200 Kč).';

const INVOICE_LINES_TOTAL = 'Faktura 2026000001 je na 15 130 Kč, splatná 19. listopadu';

beforeEach(function () {
    Turns::registerTestModules();
    Proposals::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene();

    // Vystavená faktura s obsahem `$input` u zakázky `$job` (výchozí zakázka scény `$scene`).
    $this->invoice = function (array $input = CreditNotes::INVOICE, ?string $job = null, ?Appointments $scene = null): string {
        $scene ??= $this->scene;
        $id = DocumentDrafts::create($scene->company, job: $job ?? $scene->jobId);
        GoldenDocuments::billedBuyer($scene->company, $id);
        GoldenDocuments::issue($scene->company, $id, $input);
        BlindFake::knows($id, 'doklad z přípravy testu; v rozhovoru je z get_job_details');

        return $id;
    };
    // Zákazník napíše a Bára odpoví větou `$text` s tvrzeními `$claims`; vrátí [model, místnost].
    $this->ask = function (string $text, array $claims, Reply ...$after): array {
        $room = (string) Rooms::sms($this->scene->company, '777123456', 'Co všechno je na té faktuře?')->roomId;
        $model = FakeModel::swap([ReplyTurns::call($text, $claims), ...($after === [] ? [ReplyTurns::checkPasses()] : $after)]);
        Turns::run($this->scene->company, $room);

        return [$model, $room];
    };
    $this->bodies = fn (string $room): array => array_column(Turns::outbound($this->scene->company, $room), 'body');
    // Řemeslník schválí kartu s odpovědí.
    $this->approve = function (): void {
        $card = CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->where('type', 'approval')->orderBy('created_at')->value('id'));
        Proposals::answer($this->scene->company, Proposals::tradesman($this->scene->company), $card, ['decision' => 'approve']);
        Turns::drainEvents();
    };
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

it('položky faktury skládá kód z dokladu: opora kontroly nese položky, po schválení karty odejdou', function () {
    $id = ($this->invoice)();

    [$model, $room] = ($this->ask)('Dobrý den. {claim:1}', [['kind' => InvoiceLinesClaim::NAME, 'id' => $id]]);
    ($this->approve)();
    $bodies = ($this->bodies)($room);

    expect(ReplyTurns::checkedClaims(ReplyTurns::checkCalls($model)[0])[0])->toBe([
        'kind' => InvoiceLinesClaim::NAME, 'id' => $id, 'number' => '2026000001', 'lines' => [
            ['name' => 'Pokládka podlahy', 'quantity' => '1.000', 'unit' => 'lump_sum', 'total' => '9 930 Kč'],
            ['name' => 'Práce', 'quantity' => '8.000', 'unit' => 'hour', 'total' => '5 200 Kč'],
        ], 'phrase' => INVOICE_LINES_PHRASE,
    ])->and($bodies)->toHaveCount(2)
        ->and($bodies[0])->toEndWith(ReplyTurns::PENDING_TEXT)
        ->and($bodies[1])->toBe('Dobrý den. '.INVOICE_LINES_PHRASE);
});

it('položky i částka v jedné odpovědi: obě fráze z dokladu', function () {
    $id = ($this->invoice)();

    [, $room] = ($this->ask)('Dobrý den. {claim:1} {claim:2}', [['kind' => InvoiceClaim::NAME, 'id' => $id], ['kind' => InvoiceLinesClaim::NAME, 'id' => $id]]);
    ($this->approve)();

    expect(($this->bodies)($room)[1])->toBe('Dobrý den. '.INVOICE_LINES_TOTAL.'. '.INVOICE_LINES_PHRASE);
});

it('plátce s cenou bez DPH v hotovosti: položky s DPH a zaokrouhlení dají částku faktury, jednotková cena bez DPH v opoře není', function () {
    CompanyActions::run($this->scene->company, new RunStatement("update companies set dic = 'CZ12345678', vat_payer = true where id = ?", [$this->scene->company->id]));
    // Pět položek ve dvou sazbách (DPH rozdělené po položkách), celkem 8 423,45 Kč, v hotovosti k úhradě 8 423 Kč.
    $id = ($this->invoice)([...GoldenTotals::all()['payer-net-split']['input'], 'payment_method' => 'cash']);

    [$model, $room] = ($this->ask)('{claim:1} {claim:2}', [['kind' => InvoiceClaim::NAME, 'id' => $id], ['kind' => InvoiceLinesClaim::NAME, 'id' => $id]]);
    ($this->approve)();
    $support = ReplyTurns::checkedClaims(ReplyTurns::checkCalls($model)[0])[1];

    expect(($this->bodies)($room)[1])->toBe('Faktura 2026000001 je na 8 423 Kč, splatná 19. listopadu. Na faktuře 2026000001 je: Pokládka vinylu (12,5 m², 3 766,12 Kč), '
        .'Broušení parket (18 m², 3 026,01 Kč), Lišty (15 m, 767,75 Kč), Lak na parkety (8 l, 807,30 Kč), Doprava (2,5 km, 56,27 Kč), zaokrouhlení -0,45 Kč.')
        ->and($support['cash_rounding'])->toBe('-0,45 Kč')
        // „Pokládka je za 249 Kč za m²“ volným textem by kontrola neměla čím podepřít: jednotková cena bez DPH v opoře není.
        ->and(json_encode($support, JSON_UNESCAPED_UNICODE))->not->toContain('249 Kč')
        ->and(array_keys($support['lines'][0]))->toEqualCanonicalizing(['name', 'quantity', 'unit', 'total']);
});

it('název položky s koncem řádku je ve zprávě jeden odstavec jako na tištěném dokladu', function () {
    $id = ($this->invoice)([...CreditNotes::INVOICE, 'lines' => [[...CreditNotes::INVOICE['lines'][0], 'description' => "Pokládka podlahy\nvčetně lišt"]]]);

    [, $room] = ($this->ask)('Dobrý den. {claim:1}', [['kind' => InvoiceLinesClaim::NAME, 'id' => $id]]);
    ($this->approve)();

    expect(($this->bodies)($room)[1])->toBe('Dobrý den. Na faktuře 2026000001 je: Pokládka podlahy včetně lišt (1 paušál, 9 930 Kč).');
});

it('dvojtečka ve větě položek ani v názvu položky není hodina: text s „je:“ kolem místa odejde (review #2099 3. kola L1)', function () {
    $id = ($this->invoice)([...CreditNotes::INVOICE, 'lines' => [[...CreditNotes::INVOICE['lines'][0], 'description' => 'Etapa 2: dlažba']]]);

    [, $room] = ($this->ask)('Na faktuře je: {claim:1} Etapa 2: hotová.', [['kind' => InvoiceLinesClaim::NAME, 'id' => $id]]);
    ($this->approve)();

    expect(($this->bodies)($room)[1])->toBe('Na faktuře je: Na faktuře 2026000001 je: Etapa 2: dlažba (1 paušál, 9 930 Kč). Etapa 2: hotová.');
});

it('dlouhá faktura: ve zprávě prvních 8 položek a dovětek, že další jsou na faktuře, zaokrouhlení hotovosti už ne', function () {
    // Devět položek po 250,25 Kč v hotovosti: celkem 2 252,25 Kč, zaokrouhlení -0,25 Kč by bez všech položek nic nedoplnilo.
    $lines = array_map(fn (int $n) => ['description' => "Položka {$n}", 'quantity' => '2.500', 'unit' => 'square_metre', 'unit_price' => 10010, 'vat_mode' => 'non_payer', 'vat_code' => null], range(1, 9));
    $id = ($this->invoice)([...CreditNotes::INVOICE, 'payment_method' => 'cash', 'lines' => $lines]);

    [, $room] = ($this->ask)('Dobrý den. {claim:1}', [['kind' => InvoiceLinesClaim::NAME, 'id' => $id]]);
    ($this->approve)();
    $spoken = implode(', ', array_map(fn (int $n) => "Položka {$n} (2,5 m², 250,25 Kč)", range(1, 8)));

    expect(($this->bodies)($room)[1])->toBe("Dobrý den. Na faktuře 2026000001 je: {$spoken}, další položky najdete na faktuře.");
});

it('faktura, kterou zákazník dostal, je známá i po části úhrady: položky odejdou rovnou', function () {
    Outbound::at('2026-11-09 10:00');
    $id = ($this->invoice)();
    $document = DocumentDrafts::load($this->scene->company, $id);
    app(IssuedDocumentMessage::class)->resend(Outbound::tradesman($this->scene->company), $document, 'sms', IssuedMessageKey::of($document), SendWhen::ByRules);
    Outbound::dispatch('2026-11-09 10:05');
    expect(CompanyActions::run($this->scene->company, new RecordManualPayment($id, 500000), actor: $this->scene->tradesman())->ok())->toBeTrue();

    [, $room] = ($this->ask)('Dobrý den. {claim:1}', [['kind' => InvoiceLinesClaim::NAME, 'id' => $id]]);

    expect(Turns::steps($this->scene->company))->not->toContain('gate_decision:propose')
        ->and(($this->bodies)($room))->toContain('Dobrý den. '.INVOICE_LINES_PHRASE);
});

it('karta s fakturou po schválení odejde: nezaplacená, po části úhrady i uhrazená, samotné invoice i s položkami', function (?int $paid, array $claims, string $draft, string $sent) {
    // Živá zkouška PR #2099: karta s `invoice` u částečně zaplacené faktury se po schválení zahodila („Údaj ve schválené
    // odpovědi už neplatí.“); schválení znovu složí text z aktuálních frází a musí dát přesně text karty.
    // Nezaplacenou fakturu zákazník nedostal (jinak by byla známá a odešla bez karty); ostatní dostal a pak se platilo.
    Outbound::at('2026-11-09 10:00');
    $id = ($this->invoice)();
    if ($paid !== 0) {
        $document = DocumentDrafts::load($this->scene->company, $id);
        app(IssuedDocumentMessage::class)->resend(Outbound::tradesman($this->scene->company), $document, 'sms', IssuedMessageKey::of($document), SendWhen::ByRules);
        Outbound::dispatch('2026-11-09 10:05');
        expect(CompanyActions::run($this->scene->company, new RecordManualPayment($id, $paid), actor: $this->scene->tradesman())->ok())->toBeTrue();
    }

    [, $room] = ($this->ask)($draft, array_map(fn (string $kind) => ['kind' => $kind, 'id' => $id], $claims));
    ($this->approve)();
    $bodies = ($this->bodies)($room);

    expect(end($bodies))->toBe($sent)
        ->and(Turns::steps($this->scene->company))->toContain('gate_decision:propose');
})->with([
    'nezaplacená, invoice i položky' => [0, [InvoiceLinesClaim::NAME, InvoiceClaim::NAME], 'Dobrý den. {claim:1} {claim:2}', 'Dobrý den. '.INVOICE_LINES_PHRASE.' '.INVOICE_LINES_TOTAL.'.'],
    // Text živé zkoušky: dřív „k faktuře … vám ještě zbývá doplatit 16 860 Kč, splatná 28. prosince; zbývá doplatit 12 860 Kč.“
    'po části úhrady, invoice' => [400000, [InvoiceClaim::NAME], 'Dobrý den. {claim:1}', 'Dobrý den. '.INVOICE_LINES_TOTAL.'; zbývá doplatit 11 130 Kč.'],
    'po části úhrady, invoice s tečkou za místem' => [400000, [InvoiceClaim::NAME], 'Dobrý den. {claim:1}. Děkuji.', 'Dobrý den. '.INVOICE_LINES_TOTAL.'; zbývá doplatit 11 130 Kč. Děkuji.'],
    'po části úhrady, položky i invoice' => [400000, [InvoiceLinesClaim::NAME, InvoiceClaim::NAME], 'Dobrý den. {claim:1} {claim:2}', 'Dobrý den. '.INVOICE_LINES_PHRASE.' '.INVOICE_LINES_TOTAL.'; zbývá doplatit 11 130 Kč.'],
    'uhrazená, invoice' => [null, [InvoiceClaim::NAME], 'Dobrý den. {claim:1}', 'Dobrý den. '.INVOICE_LINES_TOTAL.'; doplatit už nic nezbývá.'],
]);

it('cizí doklad, dobropis ani koncept oporu nedají: rada zjistit doklady, o položkách nic neodejde', function (string $id) {
    [$model, $room] = ($this->ask)('Dobrý den. {claim:1}', [['kind' => InvoiceLinesClaim::NAME, 'id' => $id]], ReplyTurns::call('Kterou fakturu myslíte?', [], 'call_second'), ReplyTurns::checkPasses());

    expect(ReplyTurns::results($model)[0][0])->toContain(InvoiceClaim::UNKNOWN)
        ->and(($this->bodies)($room))->toHaveCount(1)
        ->and(($this->bodies)($room)[0])->toEndWith('Kterou fakturu myslíte?');
})->with([
    'faktura jiného zákazníka' => [fn () => ($this->invoice)(job: DocumentDrafts::job($this->scene->company))],
    'faktura jiné firmy' => [fn () => ($this->invoice)(scene: Appointments::scene(Companies::create('Malíři')))],
    'dobropis zákazníka' => [function () {
        $credit = CreditNotes::issue($this->scene->company, ($this->invoice)(), [CreditNotes::quantity(2, '1')], -65000);
        expect($credit->ok())->toBeTrue((string) $credit->reason);
        BlindFake::knows($credit->data['document_id'], 'dobropis z přípravy testu');

        return $credit->data['document_id'];
    }],
    'koncept faktury zákazníka' => [function () {
        $draft = DocumentDrafts::create($this->scene->company, job: $this->scene->jobId);
        BlindFake::knows($draft, 'koncept z přípravy testu');

        return $draft;
    }],
]);
