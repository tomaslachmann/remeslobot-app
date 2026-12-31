<?php

use App\Domain\Actions\SignatureVerifier;
use App\Domain\Assistant\Subjects\Conversation\WaitingProposals;
use App\Domain\Assistant\Tools\ProposeInvoice\SaidInvoiceLines;
use App\Domain\Dictation\Preview\CompanyPrices;
use App\Domain\Documents\Drafts\DraftLines;
use App\Domain\Documents\Totals\PaymentMethod;
use App\Domain\Proposals\Commands\IssueInvoice\IssueInvoiceCommand;
use App\Domain\Proposals\ProposalStatus;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\DraftRevisions;
use Tests\Support\Documents\InvoiceMessages;
use Tests\Support\Documents\Issuing;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\Proposals;
use Tests\Support\Proposals\AcceptSignatures;

/*
 * Úprava položek konceptu faktury přímo na kartě (#1490; zakladatel 25. 11. 2026: „Větou i přímo na kartě“). Koncept:
 * neplátce, 2 ks baterie po 1 400 Kč, karta „Vystavit a poslat“ v hotovosti v místnosti zákazníka.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | řemeslník přepíše cenu řádku na kartě | 200; položka upravená, verze +1, stará karta stažená, nová karta s přepočtenou částkou na stejném subjektu s podpisem nahradí starou (`supersedes_id`, stopa nahrazení v aplikaci) |
 * | stejný požadavek znovu (stejný klíč) | tentýž výsledek, žádná třetí karta |
 * | položky beze změny | 200 s toutéž kartou a verzí, nic se nezapíše |
 * | mezitím položky změnila Bára (zastaralá verze) | 409 `conflict`, karta i položky Báry zůstanou |
 * | Bára mezitím položku přidala (zastaralá verze, jiný počet položek) | 409 `conflict`, ne `lines_count_changed` |
 * | dvě úpravy nad stejnou verzí s různými klíči | druhá 409, druhá nová karta nevznikne |
 * | stejný klíč, jiné položky | 422 `idempotency_key_reused`, platí první úprava |
 * | plátce DPH: přepsaná cena a sazba u položky s odhadem sazby | 200; částka s DPH, odhad sazby odpadne |
 * | podpis staré karty na nové kartě | 422 `payload_changed`; odpověď na starou kartu `already_decided` |
 * | založení nové karty selže | odmítnutí, zápis položek i stažení staré karty se vrátí |
 * | sazba, kterou firma nesmí použít (neplátce se sazbou) | 422 `vat_code_not_applicable`, nic se nezmění |
 * | kód sazby, který tabulka nezná (plátce) | 422 `vat_rate_not_found` z domény, ne chyba validace |
 * | vystavená faktura | 422 `document_already_issued` |
 * | přidaná položka | 422 `lines_count_changed` |
 * | karta mezitím odmítnutá (i s položkami beze změny) | 422 `already_decided`, zápis položek se vrátí |
 * | karta bez položek (otázka) | 422 `lines_not_editable` |
 * | koncept teď vystavit nejde (převodem bez účtu) | 200 bez nové karty s důvodem v `blockers`, stará karta stažená |
 * | karta cizí firmy (přes cizí firmu i přes vlastní firmu) | 404, nic se nezmění |
 *
 * Další tah Báry vidí čekající kartu s aktuálními položkami a částkou (`open_proposals`).
 */

const CARD_LINES_PATH = '/companies/{company}/proposals/{proposal}/lines';

beforeEach(function () {
    app()->bind(SignatureVerifier::class, AcceptSignatures::class);
    ['token' => $this->token, 'company' => $id, 'user' => $user] = CompanyDetailsApi::owner($this);
    $this->userId = $user->id;
    $this->company = Companies::find($id);
    $this->draft = Issuing::draft($this->company, [Issuing::freeRow()]);
    $this->room = CreditNotes::room($this->company, $this->draft);
    $this->card = fn (PaymentMethod $method = PaymentMethod::Cash): string => Proposals::approval($this->company, $this->room, ['type' => IssueInvoiceCommand::NAME, 'input' => InvoiceMessages::cardInput($this->company, $this->draft, $method)], text: null);
    $this->lines = fn (int $price = 150000, ?string $vat = null): array => [['name' => 'baterie', 'quantity' => '2.000', 'unit' => 'piece', 'unit_price' => $price, 'vat_code' => $vat]];
});

/**
 * Úprava položek karty tak, jak ji posílá telefon.
 *
 * @param  list<array<string, mixed>>  $lines
 */
function cardLinesRequest(mixed $test, string $proposal, int $version, array $lines, ?string $key = null, ?string $token = null, ?string $company = null): TestResponse
{
    return $test->withToken($token ?? $test->token)->putJson('/api/companies/'.($company ?? $test->company->id)."/proposals/{$proposal}/lines", ['expected_version' => $version, 'lines' => $lines], IdempotencyKey::header($key));
}

/** @return list<array{int, string}> cena a původ položek konceptu */
function cardLinesStored(mixed $test): array
{
    return CompanyContext::run($test->company->id, fn () => array_map(fn ($line) => [$line->unitPrice, $line->origin], DraftLines::of(DocumentDrafts::load($test->company, $test->draft))));
}

it('přepsaná cena: položka upravená, verze posunutá, nová karta s přepočtenou částkou nahradí starou', function () {
    $old = ($this->card)();
    $version = DocumentDrafts::load($this->company, $this->draft)->version;

    $response = cardLinesRequest($this, $old, $version, ($this->lines)())->assertOk();
    $new = (string) $response->json('proposal_id');
    $card = Proposals::load($this->company, $new);

    ApiContract::matches($response, 'PUT', CARD_LINES_PATH);
    expect($response->json())->toBe(['version' => $version + 1, 'proposal_id' => $new, 'blockers' => []])
        ->and($new)->not->toBe($old)
        ->and(Proposals::load($this->company, $old)->status)->toBe(ProposalStatus::Withdrawn)
        ->and([$card->status, $card->requires_signature, $card->subject_id, $card->supersedes_id])->toBe([ProposalStatus::Pending, true, $this->room, $old])
        ->and([$card->payload['command']['input']['payable'], $card->payload['command']['input']['expected_version']])->toBe([300000, $version + 1])
        ->and($card->payload['text'])->toBe('Vystavit fakturu na 3 000 Kč (Jan Novák) a poslat ji zákazníkovi SMS?')
        ->and(cardLinesStored($this))->toBe([[150000, 'said']]);
    $open = CompanyContext::run($this->company->id, fn () => app(WaitingProposals::class)->of($this->userId, 'Europe/Prague'))['open_proposals'] ?? [];
    expect(array_column($open, 'id'))->toBe([$new])
        ->and([$open[0]['payload']['command']['input']['payable'], $open[0]['payload']['command']['input']['preview']['lines'][0]['unit_price']])->toBe(['3 000 Kč', '1 500 Kč']);
});

it('táž položka z karty v haléřích (API mobilu) a od modelu jako číslo, jak zní, dá stejný koncept i částku', function () {
    $old = ($this->card)();
    cardLinesRequest($this, $old, DocumentDrafts::load($this->company, $this->draft)->version, ($this->lines)(150050))->assertOk();

    [$fromCard, $fromModel] = CompanyContext::run($this->company->id, function (): array {
        $prices = CompanyPrices::current([]);
        $said = SaidInvoiceLines::from([['name' => 'baterie', 'quantity' => '2.000', 'unit' => 'piece', 'unit_price' => 1500.5, 'price_list_item_id' => null, 'vat_code' => null]]);

        return array_map(fn (array $lines) => DraftLines::priced($lines, $prices, $prices->taxableDate, PaymentMethod::Cash), [DraftLines::of(DocumentDrafts::load($this->company, $this->draft)), $said]);
    });

    expect($fromModel->lines)->toEqual($fromCard->lines)
        ->and($fromModel->content())->toEqual($fromCard->content())
        ->and($fromModel->totals->toArray())->toBe($fromCard->totals->toArray())
        ->and($fromCard->totals->toArray()['payable'])->toBe(300100);
});

it('opakovaný požadavek se stejným klíčem vrátí tentýž výsledek a třetí kartu nezaloží', function () {
    $old = ($this->card)();
    $version = DocumentDrafts::load($this->company, $this->draft)->version;

    $key = (string) Str::uuid7();
    $first = cardLinesRequest($this, $old, $version, ($this->lines)(), $key)->assertOk()->json();
    $again = cardLinesRequest($this, $old, $version, ($this->lines)(), $key)->assertOk()->json();

    expect($again)->toBe($first)
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('proposals')->count()))->toBe(2);
});

it('položky beze změny: táž karta a verze, nic se nezapíše', function () {
    $old = ($this->card)();
    $version = DocumentDrafts::load($this->company, $this->draft)->version;

    $response = cardLinesRequest($this, $old, $version, ($this->lines)(140000))->assertOk();

    expect($response->json())->toBe(['version' => $version, 'proposal_id' => $old, 'blockers' => []])
        ->and(Proposals::load($this->company, $old)->status)->toBe(ProposalStatus::Pending);
});

it('položky mezitím změnila Bára: 409 a karta i její položky zůstanou', function () {
    $old = ($this->card)();
    $version = DocumentDrafts::load($this->company, $this->draft)->version;
    Issuing::draft($this->company, [Issuing::freeRow(120000)], $this->draft);

    $response = cardLinesRequest($this, $old, $version, ($this->lines)())->assertStatus(409)->assertJsonPath('code', 'conflict');

    ApiContract::matches($response, 'PUT', CARD_LINES_PATH);
    expect(cardLinesStored($this))->toBe([[120000, 'said']])
        ->and(Proposals::load($this->company, $old)->status)->toBe(ProposalStatus::Pending);
});

it('odmítnutí nechá položky i kartu beze změny', function (Closure $arrange, Closure $lines, string $code) {
    $old = ($this->card)();
    $version = DocumentDrafts::load($this->company, $this->draft)->version;
    $arrange($this, $old);

    $response = cardLinesRequest($this, $old, $version, $lines($this))->assertUnprocessable()->assertJsonPath('code', $code);

    ApiContract::matches($response, 'PUT', CARD_LINES_PATH);
    expect(cardLinesStored($this))->toBe([[140000, 'said']]);
})->with([
    'sazba, kterou neplátce nesmí použít' => [fn () => null, fn ($test) => ($test->lines)(150000, 'standard'), 'vat_code_not_applicable'],
    'přidaná položka' => [fn () => null, fn ($test) => [...($test->lines)(), ...($test->lines)()], 'lines_count_changed'],
    'karta mezitím odmítnutá' => [fn ($test, string $card) => Proposals::answer($test->company, $test->userId, $card, ['decision' => 'decline']), fn ($test) => ($test->lines)(), 'already_decided'],
    'karta mezitím odmítnutá, položky beze změny' => [fn ($test, string $card) => Proposals::answer($test->company, $test->userId, $card, ['decision' => 'decline']), fn ($test) => ($test->lines)(140000), 'already_decided'],
]);

it('kód sazby mimo tabulku odmítne doména, ne validace požadavku: výčet v kontraktu je jen popis', function () {
    DraftRevisions::payer($this->company);
    Issuing::draft($this->company, [Issuing::freeRow(vatCode: 'standard')], $this->draft);
    $old = ($this->card)();
    $version = DocumentDrafts::load($this->company, $this->draft)->version;

    cardLinesRequest($this, $old, $version, ($this->lines)(150000, 'unknown_rate'))
        ->assertUnprocessable()->assertJsonPath('code', 'vat_rate_not_found');

    expect(cardLinesStored($this)[0][0])->toBe(140000)
        ->and(Proposals::load($this->company, $old)->status)->toBe(ProposalStatus::Pending);
});

it('vystavená faktura: 422 document_already_issued', function () {
    $old = ($this->card)();
    $version = DocumentDrafts::load($this->company, $this->draft)->version;
    expect(Issuing::run($this->company, Issuing::action($this->company, $this->draft))->ok())->toBeTrue();

    cardLinesRequest($this, $old, $version, ($this->lines)())->assertUnprocessable()->assertJsonPath('code', 'document_already_issued');
});

it('na kartě bez položek (otázka) upravit nejde', function () {
    $question = Proposals::question($this->company, $this->room);

    $response = cardLinesRequest($this, $question, 1, ($this->lines)())->assertUnprocessable()->assertJsonPath('code', 'lines_not_editable');

    ApiContract::matches($response, 'PUT', CARD_LINES_PATH);
});

it('koncept teď vystavit nejde: nová karta nevznikne, výsledek nese důvod a stará karta je stažená', function () {
    $old = ($this->card)(PaymentMethod::Cashless);
    $version = DocumentDrafts::load($this->company, $this->draft)->version;

    $response = cardLinesRequest($this, $old, $version, ($this->lines)())->assertOk();

    ApiContract::matches($response, 'PUT', CARD_LINES_PATH);
    expect([$response->json('version'), $response->json('proposal_id'), array_column($response->json('blockers'), 'code')])->toBe([$version + 1, null, ['bank_account_required']])
        ->and(Proposals::load($this->company, $old)->status)->toBe(ProposalStatus::Withdrawn);
});

it('karta cizí firmy: 404 a nic se nezmění', function () {
    $old = ($this->card)();
    $version = DocumentDrafts::load($this->company, $this->draft)->version;
    ['token' => $token, 'company' => $other] = CompanyDetailsApi::owner($this);

    cardLinesRequest($this, $old, $version, ($this->lines)(), token: $token, company: $other)->assertNotFound();

    expect(cardLinesStored($this))->toBe([[140000, 'said']])
        ->and(Proposals::load($this->company, $old)->status)->toBe(ProposalStatus::Pending);
});

it('Bára mezitím položku přidala: zastaralá verze je 409, ne lines_count_changed', function () {
    $old = ($this->card)();
    $version = DocumentDrafts::load($this->company, $this->draft)->version;
    Issuing::draft($this->company, [Issuing::freeRow(), Issuing::freeRow(120000)], $this->draft);

    cardLinesRequest($this, $old, $version, ($this->lines)())->assertStatus(409)->assertJsonPath('code', 'conflict');

    expect(cardLinesStored($this))->toBe([[140000, 'said'], [120000, 'said']])
        ->and(Proposals::load($this->company, $old)->status)->toBe(ProposalStatus::Pending);
});

it('dvě úpravy nad stejnou verzí: druhá je 409 a druhá nová karta nevznikne', function () {
    $old = ($this->card)();
    $version = DocumentDrafts::load($this->company, $this->draft)->version;

    cardLinesRequest($this, $old, $version, ($this->lines)())->assertOk();
    cardLinesRequest($this, $old, $version, ($this->lines)(160000))->assertStatus(409)->assertJsonPath('code', 'conflict');

    expect(cardLinesStored($this))->toBe([[150000, 'said']])
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('proposals')->count()))->toBe(2);
});

it('stejný klíč s jinými položkami: 422 idempotency_key_reused a platí první úprava', function () {
    $old = ($this->card)();
    $version = DocumentDrafts::load($this->company, $this->draft)->version;
    $key = (string) Str::uuid7();
    $first = (string) cardLinesRequest($this, $old, $version, ($this->lines)(), $key)->assertOk()->json('proposal_id');

    cardLinesRequest($this, $old, $version, ($this->lines)(160000), $key)->assertUnprocessable()->assertJsonPath('code', 'idempotency_key_reused');

    expect(cardLinesStored($this))->toBe([[150000, 'said']])
        ->and(Proposals::load($this->company, $first)->status)->toBe(ProposalStatus::Pending);
});

it('plátce DPH: částka nové karty s DPH a odhad sazby po přepsání sazby odpadne', function () {
    DraftRevisions::payer($this->company);
    Issuing::draft($this->company, [Issuing::freeRow(vatCode: 'standard', estimated: true)], $this->draft);
    $old = ($this->card)();
    $version = DocumentDrafts::load($this->company, $this->draft)->version;

    $response = cardLinesRequest($this, $old, $version, ($this->lines)(150000, 'reduced'))->assertOk();
    $input = Proposals::load($this->company, (string) $response->json('proposal_id'))->payload['command']['input'];
    $line = $input['preview']['lines'][0];

    expect($response->json('blockers'))->toBe([])
        ->and([$input['payable'], $line['vat_code'], $line['vat_rate_bp'], $line['vat_estimated']])->toBe([336000, 'reduced', 1200, false]);
});

it('podpis staré karty na nové kartě neprojde a odpověď na starou kartu je already_decided', function () {
    $old = ($this->card)();
    $version = DocumentDrafts::load($this->company, $this->draft)->version;
    $oldHash = Proposals::load($this->company, $old)->payload_hash;
    $new = (string) cardLinesRequest($this, $old, $version, ($this->lines)())->assertOk()->json('proposal_id');
    $answer = fn (string $card) => $this->withToken($this->token)->postJson("/api/companies/{$this->company->id}/proposals/{$card}/answer", ['answer' => ['decision' => 'approve', 'send_at' => 'now'], 'payload_hash' => $oldHash, 'signature' => 'valid'], IdempotencyKey::header((string) Str::uuid7()));

    $answer($new)->assertUnprocessable()->assertJsonPath('code', 'payload_changed');
    $answer($old)->assertUnprocessable()->assertJsonPath('code', 'already_decided');

    expect(Proposals::load($this->company, $new)->status)->toBe(ProposalStatus::Pending);
});

it('založení nové karty selže: zápis položek i stažení staré karty se vrátí', function () {
    $old = ($this->card)();
    $version = DocumentDrafts::load($this->company, $this->draft)->version;
    $key = (string) Str::uuid7();
    // Klíč založení karty už patří jinému návrhu, takže založení po zápisu a stažení selže.
    Proposals::raise($this->company, 'question', ['kind' => 'text', 'text' => 'Kdy můžeš k Novákům?', 'options' => ['zítra', 'v pátek']], $this->room, "{$key}:card");

    cardLinesRequest($this, $old, $version, ($this->lines)(), $key)->assertUnprocessable()->assertJsonPath('code', 'idempotency_key_reused');

    expect(cardLinesStored($this))->toBe([[140000, 'said']])
        ->and(DocumentDrafts::load($this->company, $this->draft)->version)->toBe($version)
        ->and(Proposals::load($this->company, $old)->status)->toBe(ProposalStatus::Pending);
});

it('karta cizí firmy přes vlastní firmu: 404 a nic se nezmění', function () {
    ['company' => $otherId] = CompanyDetailsApi::owner($this);
    $other = Companies::find($otherId);
    $draft = Issuing::draft($other, [Issuing::freeRow()]);
    $card = Proposals::approval($other, CreditNotes::room($other, $draft), ['type' => IssueInvoiceCommand::NAME, 'input' => InvoiceMessages::cardInput($other, $draft)], text: null);

    cardLinesRequest($this, $card, DocumentDrafts::load($other, $draft)->version, ($this->lines)())->assertNotFound();

    expect(Proposals::load($other, $card)->status)->toBe(ProposalStatus::Pending);
});
