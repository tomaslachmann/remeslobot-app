<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\GrantReplacesSignature;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\RequiresSignature;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Actions\Risk\Verdict;
use App\Domain\Company\Company;
use App\Domain\Documents\Actions\CreateDocumentDraft;
use App\Domain\Documents\Actions\IssueCreditNote;
use App\Domain\Documents\Document;
use App\Domain\Documents\Issuance\DocumentContent;
use App\Domain\Documents\Seal\SealChain;
use App\Domain\Documents\Types\CreditNote\CreditNoteType;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\GoldenDocuments;
use Tests\Support\Documents\GoldenTotals;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Signatures\DeviceKey;

/*
 * Oprava faktury dobropisem (#54, tabulka testů schválená zakladatelem 5. 11. 2026), část A: akce a doklad.
 * Faktura z tabulky: neplátce, pokládka paušálem 9 930 Kč a 8 h práce po 650 Kč, převodem, celkem 15 130 Kč.
 * Návrh ke schválení na kartě a zpráva zákazníkovi jsou část B.
 */

/** @return list<array{name: string, quantity: string, unit: string, unit_price: int, vat_mode: string, vat_rate_bp: int}> */
function creditLines(Company $company, string $id): array
{
    return CompanyContext::run($company->id, fn () => DB::table('document_lines')->where('document_id', $id)->orderBy('position')
        ->get(['name', 'quantity', 'unit', 'unit_price', 'vat_mode', 'vat_rate_bp'])->map(fn (object $line) => (array) $line)->all());
}

/** Každá částka ve struktuře s opačným znaménkem; sazba a jednotková cena se nemění (záporné je množství). */
function negated(mixed $value, int|string $key = ''): mixed
{
    if (is_array($value)) {
        return array_combine(array_keys($value), array_map(negated(...), $value, array_keys($value)));
    }

    return is_int($value) && ! in_array($key, ['vat_rate_bp', 'unit_price_net', 'unit_price_gross'], true) ? -$value : $value;
}

it('faktura odeslaná, o 1 h víc: dobropis −650 Kč, k úhradě 14 480 Kč, faktura se nemění', function () {
    $company = Companies::create('Hájek');
    $invoice = CreditNotes::invoice($company);
    $before = DocumentDrafts::load($company, $invoice)->getAttributes();
    $credit = CreditNotes::draft($company, $invoice);

    $result = CreditNotes::run($company, IssueCreditNote::direct($credit, 1, [CreditNotes::quantity(2, '1')], -65000, CreditNotes::REASON));
    $document = DocumentDrafts::load($company, $credit);

    expect($result->ok())->toBeTrue()
        ->and($result->data['invoice_outstanding'])->toBe(1448000)
        ->and([$document->state, $document->doc_type, $document->original_document_id, $document->number])->toBe([Document::ISSUED, CreditNoteType::NAME, $invoice, 1])
        ->and($document->totals['payable'] ?? null)->toBe(-65000)
        ->and($document->correction_reason)->toBe(CreditNotes::REASON)
        ->and(creditLines($company, $credit))->toBe([['name' => 'Práce', 'quantity' => '-1.000', 'unit' => 'hour', 'unit_price' => 65000, 'vat_mode' => 'non_payer', 'vat_rate_bp' => 0]])
        ->and(CompanyContext::run($company->id, fn () => DB::table('document_lines')->where('document_id', $credit)->value('corrected_line_id')))
        ->toBe(CompanyContext::run($company->id, fn () => DB::table('document_lines')->where('document_id', $invoice)->where('position', 2)->value('id')))
        ->and(DocumentDrafts::load($company, $invoice)->getAttributes())->toBe($before)
        ->and(CompanyContext::run($company->id, fn () => SealChain::firstBreak()))->toBeNull();
});

it('faktura ještě koncept: dobropis k ní nevznikne, opravuje se koncept', function () {
    $company = Companies::create('Hájek');
    $draft = DocumentDrafts::create($company);
    $result = CompanyActions::run($company, new CreateDocumentDraft(DocumentDrafts::load($company, $draft)->job_id, CreditNoteType::NAME, $draft));

    expect($result->rejectionCode('none'))->toBe('invalid_original')
        ->and(DocumentDrafts::count($company))->toBe(1);
});

it('dobropis by překročil fakturu: odmítnuto dřív, než se vezme číslo', function (array $earlier, array $corrections, int $payable, string $code) {
    $company = Companies::create('Hájek');
    $invoice = CreditNotes::invoice($company);
    foreach ($earlier as [$correction, $earlierPayable]) {
        expect(CreditNotes::issue($company, $invoice, [$correction], $earlierPayable)->ok())->toBeTrue();
    }
    $credit = CreditNotes::draft($company, $invoice);

    $result = CreditNotes::run($company, IssueCreditNote::direct($credit, 1, $corrections, $payable, CreditNotes::REASON));

    expect($result->rejectionCode('none'))->toBe($code)
        ->and(DocumentDrafts::load($company, $credit)->state)->toBe(Document::DRAFT)
        ->and(CompanyContext::run($company->id, fn () => DB::table('documents')->where('doc_type', CreditNoteType::NAME)->whereNotNull('number')->count()))->toBe(count($earlier));
})->with([
    'víc hodin, než faktura účtovala' => [[], [CreditNotes::quantity(2, '8.001')], -520065, 'credit_exceeds_invoice'],
    'víc než částka položky' => [[], [CreditNotes::amount(1, 993001)], -993001, 'credit_exceeds_invoice'],
    'po dobropisu na celou práci ještě hodina téže položky' => [[[CreditNotes::quantity(2, '8'), -520000]], [CreditNotes::quantity(2, '1')], -65000, 'credit_exceeds_invoice'],
    'po slevě z práce celá práce množstvím' => [[[CreditNotes::amount(2, 100000), -100000]], [CreditNotes::quantity(2, '8')], -520000, 'credit_exceeds_invoice'],
    'po dřívějších dobropisech na celou fakturu ještě hodina' => [[[CreditNotes::amount(1, 993000), -993000], [CreditNotes::quantity(2, '8'), -520000]], [CreditNotes::quantity(2, '1')], -65000, 'credit_exceeds_invoice'],
    'po dřívějších dobropisech na celou fakturu ještě haléř' => [[[CreditNotes::amount(1, 993000), -993000], [CreditNotes::quantity(2, '8'), -520000]], [CreditNotes::amount(1, 1)], -1, 'credit_exceeds_invoice'],
]);

it('dobropis na zbytek faktury projde a k úhradě zbývá nula', function () {
    $company = Companies::create('Hájek');
    $invoice = CreditNotes::invoice($company);

    expect(CreditNotes::issue($company, $invoice, [CreditNotes::quantity(2, '7')], -455000)->data['invoice_outstanding'] ?? null)->toBe(1058000)
        ->and(CreditNotes::issue($company, $invoice, [CreditNotes::quantity(2, '1'), CreditNotes::amount(1, 993000)], -1058000)->data['invoice_outstanding'] ?? null)->toBe(0);
});

it('schválení bez podpisu: odmítnuto a dobropis zůstane konceptem', function () {
    $company = Companies::create('Hájek');
    $credit = CreditNotes::draft($company, CreditNotes::invoice($company));

    expect(CreditNotes::run($company, IssueCreditNote::direct($credit, 1, [CreditNotes::quantity(2, '1')], -65000, CreditNotes::REASON), signature: null)->outcome)->toBe(Outcome::RejectedSignature)
        ->and(DocumentDrafts::load($company, $credit)->state)->toBe(Document::DRAFT);
});

it('dobropis je vždy na potvrzení s podpisem: parťák ho jen navrhne a povolení oblasti podpis nenahradí', function (bool $granted) {
    GrantedAreas::install($granted);
    $company = Companies::create('Hájek');
    $owner = Proposals::tradesman($company);
    $policy = app(RiskPolicy::class);
    $credit = CreditNotes::draft($company, CreditNotes::invoice($company));
    $action = IssueCreditNote::direct($credit, 1, [CreditNotes::quantity(2, '1')], -65000, CreditNotes::REASON);

    expect($action)->toBeInstanceOf(AlwaysConfirm::class)->toBeInstanceOf(RequiresSignature::class)->not->toBeInstanceOf(GrantReplacesSignature::class)
        ->and($policy->decideFor(Actor::assistantFor($company->id, $owner), IssueCreditNote::class, [])->verdict)->toBe(Verdict::Propose)
        ->and($policy->decideFor(Actor::tradesman($company->id, $owner), IssueCreditNote::class, [])->verdict)->toBe(Verdict::Execute)
        ->and($policy->decideFor(Actor::customerLink($company->id, $owner), IssueCreditNote::class, [])->verdict)->toBe(Verdict::Reject)
        ->and(app(Actions::class)->run(Actor::assistantFor($company->id, $owner), $action)->ok())->toBeFalse()
        ->and(DocumentDrafts::load($company, $credit)->state)->toBe(Document::DRAFT);
})->with(['bez povolení oblasti' => false, 's povolením oblasti' => true]);

it('podpis váže opravy, lhůtu, částku, verzi, doklad i firmu', function (Closure $instead) {
    $company = Companies::create('Hájek');
    $owner = Proposals::tradesman($company);
    $actor = Actor::tradesman($company->id, $owner);
    $key = DeviceKey::registeredFor($owner);
    $credit = CreditNotes::draft($company, CreditNotes::invoice($company));
    $action = IssueCreditNote::direct($credit, 1, [CreditNotes::quantity(2, '1')], -65000, CreditNotes::REASON);
    /** @var array{IssueCreditNote, Actor} $signed */
    $signed = $instead($action, $actor);

    expect(app(Actions::class)->run($actor, $action, signature: $key->sign($signed[0]->signedMessage($signed[1])))->outcome)->toBe(Outcome::RejectedSignature)
        ->and(app(Actions::class)->run($actor, $action, signature: $key->sign($action->signedMessage($actor)))->ok())->toBeTrue();
})->with([
    'jiné množství' => [fn (IssueCreditNote $a, Actor $actor) => [IssueCreditNote::direct($a->documentId, 1, [CreditNotes::quantity(2, '2')], -65000, CreditNotes::REASON), $actor]],
    'jiná položka' => [fn (IssueCreditNote $a, Actor $actor) => [IssueCreditNote::direct($a->documentId, 1, [CreditNotes::quantity(1, '1')], -65000, CreditNotes::REASON), $actor]],
    'částka místo množství' => [fn (IssueCreditNote $a, Actor $actor) => [IssueCreditNote::direct($a->documentId, 1, [CreditNotes::amount(2, 1)], -65000, CreditNotes::REASON), $actor]],
    'jiná částka k úhradě' => [fn (IssueCreditNote $a, Actor $actor) => [IssueCreditNote::direct($a->documentId, 1, $a->corrections, -65100, CreditNotes::REASON), $actor]],
    'jiná lhůta' => [fn (IssueCreditNote $a, Actor $actor) => [IssueCreditNote::direct($a->documentId, 1, $a->corrections, -65000, CreditNotes::REASON, 30), $actor]],
    'jiný důvod opravy' => [fn (IssueCreditNote $a, Actor $actor) => [IssueCreditNote::direct($a->documentId, 1, $a->corrections, -65000, 'Reklamace dlažby.'), $actor]],
    'jiná verze' => [fn (IssueCreditNote $a, Actor $actor) => [IssueCreditNote::direct($a->documentId, 2, $a->corrections, -65000, CreditNotes::REASON), $actor]],
    'jiný doklad' => [fn (IssueCreditNote $a, Actor $actor) => [IssueCreditNote::direct((string) Str::uuid7(), 1, $a->corrections, -65000, CreditNotes::REASON), $actor]],
    'jiná firma' => [fn (IssueCreditNote $a, Actor $actor) => [$a, Actor::tradesman((string) Str::uuid7(), (string) $actor->id)]],
]);

it('podpis váže i to, jestli je řečená částka bez DPH', function () {
    $company = Companies::create('Hájek');
    $actor = Actor::tradesman($company->id, Proposals::tradesman($company));
    $message = fn (array $correction): string => IssueCreditNote::direct((string) $company->id, 1, [$correction], -100, CreditNotes::REASON)->signedMessage($actor);

    expect($message(CreditNotes::amount(1, 100)))->not->toBe($message(CreditNotes::amountWithoutVat(1, 100)));
});

it('plátce: dobropis celé faktury je přesné zrcadlo jejích součtů včetně DPH po položkách', function () {
    $company = Companies::create('Hájek');
    $input = GoldenTotals::all()['payer-net-split']['input'];
    $invoice = CreditNotes::invoice($company, $input);
    $all = array_map(fn (int $line) => CreditNotes::quantity($line + 1, $input['lines'][$line]['quantity']), array_keys($input['lines']));

    $result = CreditNotes::issue($company, $invoice, $all, -842345);

    expect($result->ok())->toBeTrue()
        ->and(DocumentDrafts::load($company, (string) $result->data['document_id'])->totals)->toBe(negated(DocumentDrafts::load($company, $invoice)->totals))
        ->and($result->data['invoice_outstanding'])->toBe(0);
});

it('sazba je ze dne plnění faktury, ne z dneška: snížená 15 % z roku 2023', function () {
    $company = Companies::create('Hájek');
    $invoice = CreditNotes::invoice($company, GoldenTotals::all()['rate-change-before']['input']);

    $result = CreditNotes::issue($company, $invoice, [CreditNotes::quantity(1, '2')], -23000);
    $credit = DocumentDrafts::load($company, (string) $result->data['document_id']);

    expect($result->ok())->toBeTrue()
        ->and(creditLines($company, $credit->id)[0]['vat_rate_bp'])->toBe(1500)
        ->and(array_map(fn (array $row) => [$row['vat_rate_bp'], $row['base'], $row['vat']], $credit->totals['recap'] ?? []))->toBe([[1500, -20000, -3000]])
        ->and($credit->taxable_date)->toBe((string) $company->today());
});

it('oprava částkou je paušál −1 s názvem a sazbou položky, i u položky v hodinách', function () {
    $company = Companies::create('Hájek');
    $invoice = CreditNotes::invoice($company);

    $result = CreditNotes::issue($company, $invoice, [CreditNotes::amount(2, 30000)], -30000);

    expect(creditLines($company, (string) $result->data['document_id']))->toBe([['name' => 'Práce', 'quantity' => '-1.000', 'unit' => 'lump_sum', 'unit_price' => 30000, 'vat_mode' => 'non_payer', 'vat_rate_bp' => 0]]);
});

it('sazba je zapečetěná na faktuře: pozdější změna tabulky sazeb dobropis nezmění', function () {
    $company = Companies::create('Hájek');
    $invoice = CreditNotes::invoice($company, GoldenTotals::all()['rate-change-before']['input']);
    $rates = DB::connection(Connections::OWNER)->table('vat_rates')->where('code', 'reduced')->where('valid_during', '[2013-01-01,2024-01-01)');
    $rates->update(['rate_bp' => 1400]);
    try {
        $result = CreditNotes::issue($company, $invoice, [CreditNotes::quantity(1, '1')], -11500);
    } finally {
        $rates->update(['rate_bp' => 1500]);
    }

    expect($result->ok())->toBeTrue()
        ->and(creditLines($company, (string) $result->data['document_id'])[0]['vat_rate_bp'])->toBe(1500);
});

it('platba dobropisu: způsob platby a účet faktury, splatnost ze lhůty dobropisu', function (string $method, ?array $account, int $payable) {
    $company = Companies::create('Hájek');
    $id = DocumentDrafts::create($company);
    GoldenDocuments::issue($company, $id, [...CreditNotes::INVOICE, 'payment_method' => $method, 'lines' => [[...CreditNotes::INVOICE['lines'][0], 'unit_price' => 993040]]], account: $account);
    $credit = CreditNotes::draft($company, $id);

    $result = CreditNotes::run($company, IssueCreditNote::direct($credit, 1, [CreditNotes::amount(1, 10040)], $payable, CreditNotes::REASON, 30));
    $document = DocumentDrafts::load($company, $credit);

    expect($result->ok())->toBeTrue()
        ->and([$document->payment_method, $document->supplier_snapshot['bank_account'] ?? null, $document->totals['payable'] ?? null])->toEqual([$method, $account, $payable])
        ->and($document->due_date)->toBe((string) $company->today()->plusDays(30));
})->with([
    'převodem s účtem faktury' => ['cashless', GoldenDocuments::ACCOUNT, -10040],
    'v hotovosti, zaokrouhleno na koruny' => ['cash', null, -10000],
]);

it('chybná oprava je odmítnutá', function (array $corrections) {
    $company = Companies::create('Hájek');
    $free = [...CreditNotes::INVOICE['lines'][1], 'description' => 'Odvoz zdarma', 'unit_price' => 0];
    $credit = CreditNotes::draft($company, CreditNotes::invoice($company, [...CreditNotes::INVOICE, 'lines' => [...CreditNotes::INVOICE['lines'], $free]]));

    expect(CreditNotes::run($company, IssueCreditNote::direct($credit, 1, $corrections, -65000, CreditNotes::REASON))->rejectionCode('none'))->toBe('invalid_correction');
})->with([
    'bez oprav' => [[]],
    'položka, která na faktuře není' => [[CreditNotes::quantity(4, '1')]],
    'táž položka dvakrát' => [[CreditNotes::quantity(2, '1'), CreditNotes::amount(2, 1)]],
    'množství i částka' => [[['line' => 2, 'quantity' => '1', 'amount' => 65000, 'amount_vat' => null]]],
    'ani množství, ani částka' => [[['line' => 2, 'quantity' => null, 'amount' => null, 'amount_vat' => null]]],
    'nulové množství' => [[CreditNotes::quantity(2, '0')]],
    'záporné množství' => [[CreditNotes::quantity(2, '-1')]],
    'množství s jinými znaky' => [[CreditNotes::quantity(2, '1,5')]],
    'nulová částka' => [[CreditNotes::amount(2, 0)]],
    'položka s nulovou cenou (dobropis by nebyl záporný)' => [[CreditNotes::quantity(3, '1')]],
    'záporná částka' => [[CreditNotes::amount(2, -65000)]],
]);

it('jiná částka, než řemeslník viděl, je total_changed a nic nevznikne', function () {
    $company = Companies::create('Hájek');
    $credit = CreditNotes::draft($company, CreditNotes::invoice($company));

    $result = CreditNotes::run($company, IssueCreditNote::direct($credit, 1, [CreditNotes::quantity(2, '1')], -64999, CreditNotes::REASON));

    expect($result->rejectionCode('none'))->toBe('total_changed')
        ->and($result->data['payable'] ?? null)->toBe(-65000)
        ->and(DocumentDrafts::load($company, $credit)->state)->toBe(Document::DRAFT);
});

it('důvod opravy (§ 45 ZDPH) je povinný a omezený; odmítnutí přijde dřív, než se vezme číslo', function (string $reason, string $code) {
    $company = Companies::create('Hájek');
    $credit = CreditNotes::draft($company, CreditNotes::invoice($company));

    expect(CreditNotes::run($company, IssueCreditNote::direct($credit, 1, [CreditNotes::quantity(2, '1')], -65000, $reason))->rejectionCode('none'))->toBe($code)
        ->and(DocumentDrafts::load($company, $credit)->state)->toBe(Document::DRAFT)
        ->and(CompanyContext::run($company->id, fn () => DB::table('documents')->where('doc_type', CreditNoteType::NAME)->whereNotNull('number')->count()))->toBe(0);
})->with([
    'bez důvodu' => ['', 'missing_correction_reason'],
    'jen mezery a konce řádků' => [" \n\t ", 'missing_correction_reason'],
    'jen nezlomitelná mezera' => ["\u{00A0}", 'missing_correction_reason'],
    'delší než 1000 znaků' => [str_repeat('ř', 1001), 'correction_reason_too_long'],
]);

it('důvod opravy se uloží bez bílých znaků na okrajích, jinak tak, jak ho řemeslník zadal, a zapečetí se', function (string $reason, string $stored) {
    $company = Companies::create('Hájek');
    $credit = CreditNotes::draft($company, CreditNotes::invoice($company));

    expect(CreditNotes::run($company, IssueCreditNote::direct($credit, 1, [CreditNotes::quantity(2, '1')], -65000, $reason))->ok())->toBeTrue()
        ->and(DocumentDrafts::load($company, $credit)->correction_reason)->toBe($stored)
        ->and(CompanyContext::run($company->id, fn () => SealChain::firstBreak()))->toBeNull();
})->with([
    'mezery a nezlomitelná mezera na okrajích' => ["\u{00A0} Účtováno o hodinu víc. \n", 'Účtováno o hodinu víc.'],
    'mezery uvnitř zůstanou' => ['Reklamace  dlažby', 'Reklamace  dlažby'],
    'přesně 1000 znaků s diakritikou' => [str_repeat('ř', 1000), str_repeat('ř', 1000)],
]);

it('akce vystaví jen koncept dokladu, který opravuje jiný, a jen jednou', function () {
    $company = Companies::create('Hájek');
    $invoice = CreditNotes::invoice($company);
    $credit = CreditNotes::draft($company, $invoice);
    $action = IssueCreditNote::direct($credit, 1, [CreditNotes::quantity(2, '1')], -65000, CreditNotes::REASON);

    expect(CreditNotes::run($company, IssueCreditNote::direct(DocumentDrafts::create($company), 1, [CreditNotes::quantity(2, '1')], -65000, CreditNotes::REASON))->rejectionCode('none'))->toBe('not_corrective_document')
        ->and(CreditNotes::run($company, $action)->ok())->toBeTrue()
        ->and(CreditNotes::run($company, IssueCreditNote::direct($credit, 2, [CreditNotes::quantity(2, '1')], -65000, CreditNotes::REASON))->rejectionCode('none'))->toBe('document_already_issued');
});

/** Plátce: dvě položky po `$price` haléřích za kus se sazbou 21 %, základ ceny `$basis`, způsob platby `$method`. */
function twoHalves(string $basis, int $price, string $method = 'cashless'): array
{
    $line = ['description' => 'Pokládka', 'quantity' => '1.000', 'unit' => 'piece', 'unit_price' => $price, 'vat_mode' => 'standard', 'vat_code' => 'standard'];

    return [...GoldenTotals::all()['payer-net']['input'], 'price_basis' => $basis, 'payment_method' => $method, 'lines' => [$line, [...$line, 'description' => 'Lišty']]];
}

it('dobropis po částech: dvě poloviny dají přesně celou fakturu i s haléři DPH a hotovosti', function (array $input, array $first, array $second, array $payables) {
    $company = Companies::create('Hájek');
    $invoice = CreditNotes::invoice($company, $input);
    $totals = DocumentDrafts::load($company, $invoice)->totals ?? [];

    $one = CreditNotes::issue($company, $invoice, $first, $payables[0]);
    $two = CreditNotes::issue($company, $invoice, $second, $payables[1]);
    $credits = array_map(fn ($result) => DocumentDrafts::load($company, (string) $result->data['document_id'])->totals ?? [], [$one, $two]);

    expect([$one->rejectionCode('ok'), $two->rejectionCode('ok')])->toBe(['ok', 'ok'])
        ->and($two->data['invoice_outstanding'])->toBe(0)
        ->and(array_sum(array_column($credits, 'vat')))->toBe(-$totals['vat'])
        ->and(array_sum(array_column($credits, 'total')))->toBe(-$totals['total'])
        ->and(array_sum(array_column($credits, 'payable')))->toBe(-$totals['payable']);
})->with([
    // Faktura: DPH round(50 100 × 0,21) = 10 521 hal.; každá polovina samostatně by dala −5 261 a spolu −10 522.
    'ceny bez DPH, 2 × 250,50 Kč, 21 %' => [twoHalves('net', 25050), [CreditNotes::quantity(1, '1')], [CreditNotes::quantity(2, '1')], [-30310, -30311]],
    // Faktura: DPH round(20 002 × 21/121) = 3 471 hal.; každá polovina samostatně by dala −1 736 a spolu −3 472.
    'ceny s DPH, 2 × 100,01 Kč, 21 %' => [twoHalves('gross', 10001), [CreditNotes::quantity(1, '1')], [CreditNotes::quantity(2, '1')], [-10001, -10001]],
    // Faktura 100,50 Kč v hotovosti je k úhradě 101 Kč; poloviny −50,25 Kč dají −51 a −50 Kč.
    'hotovost, neplátce, 100,50 Kč po polovinách' => [[...CreditNotes::INVOICE, 'payment_method' => 'cash', 'lines' => [[...CreditNotes::INVOICE['lines'][0], 'unit_price' => 10050]]], [CreditNotes::amount(1, 5025)], [CreditNotes::amount(1, 5025)], [-5100, -5000]],
    // Položka 370,35 Kč: 1,5 h zvlášť by dala dvakrát round(−185,175) = −185,18 Kč a položka by skončila na −0,01 Kč.
    'položka 3 h × 123,45 Kč po 1,5 h' => [threeHours(), [CreditNotes::quantity(1, '1.5')], [CreditNotes::quantity(1, '1.5')], [-18517, -18518]],
    // Faktura 60,99 Kč je k úhradě 61 Kč; po 1,5 h zbude 30,50 Kč (k úhradě 31 Kč). Dřívější dobropis přehraný jako
    // množství × cena (−30,50) by druhému dal −30 Kč a na faktuře by zůstala koruna.
    'hotovost, 3 h × 20,33 Kč po 1,5 h' => [[...threeHours(2033), 'payment_method' => 'cash'], [CreditNotes::quantity(1, '1.5')], [CreditNotes::quantity(1, '1.5')], [-3000, -3100]],
    // Plátce: DPH faktury round(60,99 × 0,21) = 12,81 Kč, po 1,5 h round(30,50 × 0,21) = 6,41 Kč.
    'plátce, 3 h × 20,33 Kč bez DPH po 1,5 h' => [[...GoldenTotals::all()['payer-net']['input'], 'lines' => [[...threeHours(2033)['lines'][0], 'vat_mode' => 'standard', 'vat_code' => 'standard']]], [CreditNotes::quantity(1, '1.5')], [CreditNotes::quantity(1, '1.5')], [-3689, -3691]],
]);

/** Neplátce, převodem: jediná položka 3 h práce po `$price` haléřích (výchozí 123,45 Kč, celkem 370,35 Kč). */
function threeHours(int $price = 12345): array
{
    return [...CreditNotes::INVOICE, 'lines' => [[...CreditNotes::INVOICE['lines'][1], 'quantity' => '3.000', 'unit_price' => $price]]];
}

it('po plném dobropisu množstvím po částech nezůstane na položce haléř ani nic nepřeteče', function () {
    $company = Companies::create('Hájek');
    $invoice = CreditNotes::invoice($company, threeHours());

    expect(CreditNotes::issue($company, $invoice, [CreditNotes::quantity(1, '1')], -12345)->ok())->toBeTrue()
        // Zbývá 2 h (246,90 Kč), po 1,5 h zbude 0,5 h = round(61,725) = 61,73 Kč.
        ->and(CreditNotes::issue($company, $invoice, [CreditNotes::quantity(1, '1.5')], -18517)->ok())->toBeTrue()
        ->and(CreditNotes::issue($company, $invoice, [CreditNotes::quantity(1, '0.5')], -6173)->data['invoice_outstanding'] ?? null)->toBe(0)
        ->and(CreditNotes::issue($company, $invoice, [CreditNotes::amount(1, 1)], -1)->rejectionCode('none'))->toBe('credit_exceeds_invoice');
});

it('hotovostní dobropis s k úhradě 0 Kč při záporném součtu se vystaví: oprava základu je doklad i bez vrácení peněz', function () {
    $company = Companies::create('Hájek');
    // Faktura 100,40 Kč v hotovosti je k úhradě 100 Kč; po opravě o 0,30 Kč je 100,10 Kč, k úhradě dál 100 Kč.
    $invoice = CreditNotes::invoice($company, [...CreditNotes::INVOICE, 'payment_method' => 'cash', 'lines' => [[...CreditNotes::INVOICE['lines'][0], 'unit_price' => 10040]]]);

    $result = CreditNotes::issue($company, $invoice, [CreditNotes::amount(1, 30)], 0);
    $document = DocumentDrafts::load($company, (string) ($result->data['document_id'] ?? ''));

    expect($result->ok())->toBeTrue()
        ->and([$document->state, $document->totals['total'] ?? null, $document->totals['payable'] ?? null])->toBe([Document::ISSUED, -30, 0])
        ->and($result->data['invoice_outstanding'] ?? null)->toBe(10000);
});

it('odkaz položky dobropisu jen na položku opravované faktury: databáze jiný odmítne', function () {
    $company = Companies::create('Hájek');
    $invoice = CreditNotes::invoice($company);
    $other = CreditNotes::invoice($company);
    $lineOf = fn (string $document) => CompanyContext::run($company->id, fn () => DB::table('document_lines')->where('document_id', $document)->where('position', 2)->value('id'));
    $insert = fn (string $document, string $corrected) => CompanyContext::run($company->id, fn () => DB::table('document_lines')->insert([
        'id' => (string) Str::uuid7(), 'company_id' => $company->id, 'document_id' => $document, 'position' => 1, 'name' => 'Práce', 'quantity' => '-1.000',
        'unit' => 'hour', 'unit_price' => 65000, 'vat_mode' => 'non_payer', 'vat_rate_bp' => 0, 'origin' => 'said', 'currency' => 'CZK', 'corrected_line_id' => $corrected,
    ]));

    expect(fn () => $insert(CreditNotes::draft($company, $invoice), $lineOf($other)))->toThrow(QueryException::class, 'corrected_line_not_on_original_document')
        ->and(fn () => $insert(DocumentDrafts::create($company), $lineOf($invoice)))->toThrow(QueryException::class, 'corrected_line_not_on_original_document');
});

it('strop po položce napříč dobropisy: 20 m² dvakrát po 20 m² neprojde, i když ostatní položky fakturu drží', function () {
    $company = Companies::create('Hájek');
    $floor = ['description' => 'Pokládka', 'quantity' => '20.000', 'unit' => 'square_metre', 'unit_price' => 40000, 'vat_mode' => 'non_payer', 'vat_code' => null];
    // Spojka za 4 Kč: tisícina kusu je 0,4 haléře, takže částka položky by 1,001 ks po zaokrouhlení pustila; množství ne.
    $joint = ['description' => 'Spojka', 'quantity' => '1.000', 'unit' => 'piece', 'unit_price' => 400, 'vat_mode' => 'non_payer', 'vat_code' => null];
    $invoice = CreditNotes::invoice($company, [...CreditNotes::INVOICE, 'lines' => [$floor, CreditNotes::INVOICE['lines'][0], $joint]]);

    expect(CreditNotes::issue($company, $invoice, [CreditNotes::quantity(1, '20')], -800000)->ok())->toBeTrue()
        ->and(CreditNotes::issue($company, $invoice, [CreditNotes::quantity(1, '20')], -800000)->rejectionCode('none'))->toBe('credit_exceeds_invoice')
        ->and(CreditNotes::issue($company, $invoice, [CreditNotes::quantity(3, '1.001')], -400)->rejectionCode('none'))->toBe('credit_exceeds_invoice')
        ->and(CreditNotes::issue($company, $invoice, [CreditNotes::amount(2, 993000), CreditNotes::quantity(3, '1')], -993400)->data['invoice_outstanding'] ?? null)->toBe(0);
});

it('dobropisy jiné faktury strop ani zbytek nemění a pořadí oprav podpis nemění', function () {
    $company = Companies::create('Hájek');
    $first = CreditNotes::invoice($company);
    $second = CreditNotes::invoice($company);
    expect(CreditNotes::issue($company, $first, [CreditNotes::quantity(2, '8'), CreditNotes::amount(1, 993000)], -1513000)->ok())->toBeTrue();
    $owner = Proposals::tradesman($company);
    $actor = Actor::tradesman($company->id, $owner);
    $credit = CreditNotes::draft($company, $second);
    $ordered = IssueCreditNote::direct($credit, 1, [CreditNotes::amount(1, 993000), CreditNotes::quantity(2, '8')], -1513000, CreditNotes::REASON);
    $permuted = IssueCreditNote::direct($credit, 1, [CreditNotes::quantity(2, '8'), CreditNotes::amount(1, 993000)], -1513000, CreditNotes::REASON);

    expect($permuted->signedMessage($actor))->toBe($ordered->signedMessage($actor))
        ->and(CreditNotes::run($company, $permuted)->data['invoice_outstanding'] ?? null)->toBe(0);
});

it('databáze nepřijme vystavený opravný doklad bez důvodu opravy nebo s prázdným ani doklad, který nic neopravuje, s důvodem', function () {
    $company = Companies::create('Hájek');
    $credit = CreditNotes::draft($company, CreditNotes::invoice($company));
    $invoice = DocumentDrafts::create($company);
    $content = DocumentDrafts::content();
    $reasoned = new DocumentContent($content->lines, $content->totals, $content->priceBasis, $content->taxableDate, $content->payment, CreditNotes::REASON);

    expect(fn () => CompanyActions::run($company, new IssueDocumentContent($credit, reasoned: false)))->toThrow(QueryException::class, 'documents_correction_reason_required_check')
        ->and(fn () => CompanyActions::run($company, new IssueDocumentContent($invoice, content: $reasoned)))->toThrow(QueryException::class, 'documents_correction_reason_required_check')
        ->and(fn () => CompanyActions::run($company, new IssueDocumentContent($credit, content: new DocumentContent($content->lines, $content->totals, $content->priceBasis, $content->taxableDate, $content->payment, '   '))))
        ->toThrow(QueryException::class, 'documents_correction_reason_check')
        ->and([DocumentDrafts::load($company, $credit)->state, DocumentDrafts::load($company, $invoice)->state])->toBe([Document::DRAFT, Document::DRAFT]);
});
