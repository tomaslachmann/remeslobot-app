<?php

use App\Domain\Actions\SignatureVerifier;
use App\Domain\Proposals\Commands\SendQuote\Card\QuoteSentCardPreview;
use App\Domain\Proposals\Commands\SendQuote\SendQuoteCommand;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\Conversation\ConversationSubject;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Discount\AppliedDiscount;
use App\Domain\Quotes\Discount\Discount;
use App\Domain\Quotes\Discount\Kinds\Amount\AmountDiscount;
use App\Domain\Quotes\Discount\Kinds\Percent\PercentDiscount;
use App\Domain\Quotes\Discount\Targets\Item\QuoteItem;
use App\Domain\Quotes\Discount\Targets\Whole\WholeQuote;
use App\Domain\Quotes\Quote;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Actions\RunStatement;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\Proposals;
use Tests\Support\Proposals\AcceptSignatures;
use Tests\Support\Quotes;

/*
 * Úprava položek nabídky přímo na kartě „Poslat nabídku?“ (#1536, story #47; jako faktura #1490). Nabídka
 * z `Quotes::create()`: Jan Novák, 20 m² vinylu po 350 Kč u neplátce (7 000 Kč), platnost za 30 dní, karta v místnosti
 * zákazníka.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | řemeslník přepíše cenu řádku na kartě | 200; nová verze konceptu tou samou akcí jako úprava větou (`EditQuote`), částky přepočítané, stará karta stažená s důvodem `card_edit` (záznam pro Báru, #2055), nová karta „Poslat nabídku?“ s podpisem na stejném subjektu ji nahradí (`supersedes_id`) |
 * | karta „Poslat nabídku?“ ze slevy (v rozhovoru řemeslníka) | 200; nová karta v tomtéž rozhovoru |
 * | stejný požadavek znovu (stejný klíč) | tentýž výsledek, žádná třetí karta |
 * | položky beze změny | 200 s toutéž kartou a verzí, nic se nezapíše |
 * | mezitím nabídku upravila Bára (zastaralá verze) | 409 `conflict`, karta i verze Báry zůstanou |
 * | Bára mezitím položku přidala (zastaralá verze, jiný počet položek) | 409 `conflict`, ne `lines_count_changed` |
 * | přidaná položka | 422 `lines_count_changed` |
 * | sazba, kterou firma nesmí použít (neplátce se sazbou) | 422 `vat_code_not_applicable`, nic se nezmění |
 * | přijatá nabídka | 422 `quote_closed`, i když verzi přijetí posunulo |
 * | zastaralá verze nebo přijatá nabídka a k tomu neplatná sazba | 409, nebo `quote_closed`: konečný stav a konflikt mají přednost před odmítnutím položky |
 * | karta mezitím odmítnutá (i s položkami beze změny) | 422 `already_decided`, zápis položek se vrátí |
 * | platnost mezitím uplynula (nabídku by nešlo poslat) | 200 jako u faktury: položky zapsané, karta jen stažená s důvody, nová nevznikne, odpověď nese `blockers`; opakování se stejným klíčem tentýž výsledek |
 * | nabídka se slevou (#2444) | telefon posílá jen položky; slevy zůstanou, řádky slev se dopočítají znovu, sleva na položku drží klíč řádku, takže přejmenování přežije a řádek slevy má nový název; úprava, po které je sleva větší než cena, se nezapíše |
 * | karta cizí firmy | 404, nic se nezmění |
 */

const QUOTE_CARD_LINES_PATH = '/companies/{company}/proposals/{proposal}/lines';

beforeEach(function () {
    app()->bind(SignatureVerifier::class, AcceptSignatures::class);
    ['token' => $this->token, 'company' => $id, 'user' => $user] = CompanyDetailsApi::owner($this);
    $this->userId = $user->id;
    $this->company = Companies::find($id);
    $this->quote = Quotes::create($this->company);
    $this->until = $this->company->today()->plusDays(30);
    CompanyActions::run($this->company, new RunStatement('update quote_revisions set valid_until = ? where quote_id = ?', [(string) $this->until, $this->quote]));
    $this->room = Proposals::room($this->company);
    $this->card = function (?string $conversation = null): string {
        $preview = CompanyContext::run($this->company->id, fn (): array => app(QuoteSentCardPreview::class)->of(Quote::query()->findOrFail($this->quote), 'sms'));
        $command = ['command' => ['type' => SendQuoteCommand::NAME, 'input' => ['quote_id' => $this->quote, 'expected_version' => 1, 'channel' => 'sms', 'preview' => ['unsent' => null, ...$preview]]]];

        return $conversation === null
            ? Proposals::approval($this->company, $this->room, $command['command'], text: null)
            : Proposals::id(Proposals::raise($this->company, 'approval', $command, $conversation, subjectType: ConversationSubject::NAME));
    };
    $this->lines = fn (int $price = 40000, ?string $vat = null): array => [['name' => 'Pokládka vinylu', 'quantity' => '20.000', 'unit' => 'square_metre', 'unit_price' => $price, 'vat_code' => $vat]];
});

/**
 * Úprava položek karty nabídky tak, jak ji posílá telefon.
 *
 * @param  list<array<string, mixed>>  $lines
 */
function quoteCardLinesRequest(mixed $test, string $proposal, int $version, array $lines, ?string $key = null, ?string $token = null, ?string $company = null): TestResponse
{
    return $test->withToken($token ?? $test->token)->putJson('/api/companies/'.($company ?? $test->company->id)."/proposals/{$proposal}/lines", ['expected_version' => $version, 'lines' => $lines], IdempotencyKey::header($key));
}

/** @return list<array{int, string}> cena a původ položek poslední verze nabídky */
function quoteCardLinesStored(mixed $test): array
{
    return array_map(fn (array $line) => [$line['unit_price'], $line['origin']], Quotes::lines($test->company, $test->quote));
}

it('přepsaná cena: nová verze, přepočtená částka a nová karta k odeslání nahradí starou', function () {
    $old = ($this->card)();

    $response = quoteCardLinesRequest($this, $old, 1, ($this->lines)())->assertOk();
    $new = (string) $response->json('proposal_id');
    $card = Proposals::load($this->company, $new);
    $input = $card->payload['command']['input'];

    ApiContract::matches($response, 'PUT', QUOTE_CARD_LINES_PATH);
    expect($response->json())->toBe(['version' => 2, 'proposal_id' => $new, 'blockers' => []])
        ->and($new)->not->toBe($old)
        ->and(Proposals::load($this->company, $old)->status)->toBe(ProposalStatus::Withdrawn)
        ->and([Proposals::load($this->company, $old)->withdrawal['reason'] ?? null, Proposals::load($this->company, $old)->withdrawal['facts'] ?? null])->toBe(['card_edit', []])
        ->and([$card->status, $card->requires_signature, $card->subject_id, $card->supersedes_id])->toBe([ProposalStatus::Pending, true, $this->room, $old])
        ->and([$card->payload['command']['type'], $input['expected_version'], $input['channel'], $input['preview']['payable'], $input['preview']['lines'][0]['unit_price']])->toBe([SendQuoteCommand::NAME, 2, 'sms', 800000, 40000])
        ->and($card->payload['text'])->toStartWith('Poslat nabídku na 8 000 Kč (Jan Novák, +420 777 123 456)')
        ->and(quoteCardLinesStored($this))->toBe([[40000, 'said']])
        ->and(Quotes::revision($this->company, $this->quote)->valid_until)->toBe((string) $this->until)
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('action_invocations')->where('command_type', EditQuote::class)->where('outcome', 'ok')->count()))->toBe(1);
});

it('opakovaný požadavek se stejným klíčem vrátí tentýž výsledek a třetí kartu nezaloží', function () {
    $old = ($this->card)();
    $key = (string) Str::uuid7();

    $first = quoteCardLinesRequest($this, $old, 1, ($this->lines)(), $key)->assertOk()->json();
    $again = quoteCardLinesRequest($this, $old, 1, ($this->lines)(), $key)->assertOk()->json();

    expect($again)->toBe($first)
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('proposals')->count()))->toBe(2);
});

it('položky beze změny: táž karta a verze, nic se nezapíše', function () {
    $old = ($this->card)();

    expect(quoteCardLinesRequest($this, $old, 1, ($this->lines)(35000))->assertOk()->json())->toBe(['version' => 1, 'proposal_id' => $old, 'blockers' => []])
        ->and(Proposals::load($this->company, $old)->status)->toBe(ProposalStatus::Pending)
        ->and(Quotes::load($this->company, $this->quote)->version)->toBe(1);
});

it('mezitím nabídku upravila Bára: 409 a karta i její verze zůstanou', function () {
    $old = ($this->card)();
    CompanyActions::run($this->company, new EditQuote($this->quote, 1, Quotes::content('Pokládka dlažby')));

    quoteCardLinesRequest($this, $old, 1, ($this->lines)())->assertStatus(409)->assertJsonPath('code', 'conflict');

    expect(Quotes::lines($this->company, $this->quote)[0]['name'])->toBe('Pokládka dlažby')
        ->and(Proposals::load($this->company, $old)->status)->toBe(ProposalStatus::Pending);
});

it('Bára mezitím položku přidala: zastaralá verze je 409, ne lines_count_changed', function () {
    $old = ($this->card)();
    $content = Quotes::content();
    CompanyActions::run($this->company, new EditQuote($this->quote, 1, new QuoteContent([...$content->lines, ...$content->lines], $content->priceBasis, $content->taxableDate, $content->validUntil)));

    quoteCardLinesRequest($this, $old, 1, ($this->lines)())->assertStatus(409)->assertJsonPath('code', 'conflict');

    expect(quoteCardLinesStored($this))->toBe([[35000, 'said'], [35000, 'said']]);
});

it('přidaná položka: 422 lines_count_changed a nic se nezmění', function () {
    $old = ($this->card)();

    quoteCardLinesRequest($this, $old, 1, [...($this->lines)(), ...($this->lines)()])->assertUnprocessable()->assertJsonPath('code', 'lines_count_changed');

    expect(Quotes::load($this->company, $this->quote)->version)->toBe(1);
});

it('sazba, kterou neplátce nesmí použít: 422 a nic se nezmění', function () {
    $old = ($this->card)();

    quoteCardLinesRequest($this, $old, 1, ($this->lines)(40000, 'standard'))->assertUnprocessable()->assertJsonPath('code', 'vat_code_not_applicable');

    expect(quoteCardLinesStored($this))->toBe([[35000, 'said']])
        ->and(Proposals::load($this->company, $old)->status)->toBe(ProposalStatus::Pending);
});

it('přijatá nabídka: 422 quote_closed, i když přijetí posunulo verzi', function () {
    $old = ($this->card)();
    CompanyActions::run($this->company, new RunStatement('update quote_revisions set sent_at = now() where quote_id = ?', [$this->quote]));
    CompanyActions::run($this->company, new RunStatement('update quotes set version = version + 1 where id = ?', [$this->quote]));
    Quotes::setState($this->company, $this->quote, Quote::ACCEPTED);

    quoteCardLinesRequest($this, $old, 1, ($this->lines)())->assertUnprocessable()->assertJsonPath('code', 'quote_closed');

    expect(quoteCardLinesStored($this))->toBe([[35000, 'said']]);
});

it('karta ze slevy v rozhovoru řemeslníka: nová karta vznikne v tomtéž rozhovoru', function () {
    $old = ($this->card)($this->userId);

    $new = (string) quoteCardLinesRequest($this, $old, 1, ($this->lines)())->assertOk()->json('proposal_id');
    $card = Proposals::load($this->company, $new);

    expect([$card->subject_type, $card->subject_id, $card->supersedes_id])->toBe([ConversationSubject::NAME, $this->userId, $old])
        ->and(Proposals::load($this->company, $old)->status)->toBe(ProposalStatus::Withdrawn);
});

it('karta mezitím odmítnutá: 422 already_decided a zápis položek se vrátí', function (int $price) {
    $old = ($this->card)();
    Proposals::answer($this->company, $this->userId, $old, ['decision' => 'decline']);

    quoteCardLinesRequest($this, $old, 1, ($this->lines)($price))->assertUnprocessable()->assertJsonPath('code', 'already_decided');

    expect(quoteCardLinesStored($this))->toBe([[35000, 'said']])
        ->and(Quotes::load($this->company, $this->quote)->version)->toBe(1);
})->with([
    'změněné položky' => [40000],
    'položky beze změny' => [35000],
]);

it('neplatná sazba nepředběhne konflikt ani přijatou nabídku', function (Closure $arrange, int $status, string $code) {
    $old = ($this->card)();
    $arrange($this);

    quoteCardLinesRequest($this, $old, 1, ($this->lines)(40000, 'standard'))->assertStatus($status)->assertJsonPath('code', $code);
})->with([
    'zastaralá verze' => [fn ($test) => CompanyActions::run($test->company, new EditQuote($test->quote, 1, Quotes::content('Pokládka dlažby'))), 409, 'conflict'],
    'přijatá nabídka' => [function ($test) {
        // I uložená položka se sazbou, kterou neplátce nesmí použít: přijatá nabídka položky neoceňuje.
        CompanyActions::run($test->company, new RunStatement("update quote_lines set vat_code = 'standard' where revision_id in (select id from quote_revisions where quote_id = ?)", [$test->quote]));
        CompanyActions::run($test->company, new RunStatement('update quote_revisions set sent_at = now() where quote_id = ?', [$test->quote]));
        Quotes::setState($test->company, $test->quote, Quote::ACCEPTED);
    }, 422, 'quote_closed'],
]);

it('platnost mezitím uplynula: položky zapsané, karta jen stažená a odpověď nese důvod jako u faktury, opakování tentýž výsledek', function () {
    $old = ($this->card)();
    CompanyActions::run($this->company, new RunStatement('update quote_revisions set valid_until = ? where quote_id = ?', [(string) $this->company->today()->plusDays(-1), $this->quote]));

    $key = (string) Str::uuid7();

    $response = quoteCardLinesRequest($this, $old, 1, ($this->lines)(), $key)->assertOk();
    $again = quoteCardLinesRequest($this, $old, 1, ($this->lines)(), $key)->assertOk();
    $withdrawn = Proposals::load($this->company, $old);

    ApiContract::matches($response, 'PUT', QUOTE_CARD_LINES_PATH);
    expect([$response->json('version'), $response->json('proposal_id'), array_column($response->json('blockers'), 'code')])->toBe([2, null, ['quote_validity_lapsed']])
        ->and(quoteCardLinesStored($this))->toBe([[40000, 'said']])
        ->and($withdrawn->status)->toBe(ProposalStatus::Withdrawn)
        ->and([$withdrawn->withdrawal['reason'] ?? null, array_column($withdrawn->withdrawal['facts']['blockers'] ?? [], 'code')])->toBe(['card_edit', ['quote_validity_lapsed']])
        ->and($again->json())->toBe($response->json())
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('proposals')->count()))->toBe(1)
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('action_invocations')->where('command_type', EditQuote::class)->where('outcome', 'ok')->count()))->toBe(1);
});

it('nabídka se slevou: úprava položky slevu nechá, řádek slevy se dopočítá znovu a po přejmenování položky nese její nový název (#2444)', function () {
    $job = Quotes::load($this->company, $this->quote)->job_id;
    $content = Quotes::content()->continuing([1])->withDiscounts([new AppliedDiscount(new PercentDiscount(1000), new QuoteItem(1)), new AppliedDiscount(new AmountDiscount(50000), new WholeQuote)]);
    $this->quote = (string) CompanyActions::run($this->company, new CreateQuote($job, $content))->data['quote_id'];
    CompanyActions::run($this->company, new RunStatement('update quote_revisions set valid_until = ? where quote_id = ?', [(string) $this->until, $this->quote]));
    $old = ($this->card)();
    $shown = Proposals::load($this->company, $old)->payload['command']['input']['preview']['lines'];

    // Telefon posílá jen položky, řádky slev ne.
    $response = quoteCardLinesRequest($this, $old, 1, [['name' => 'Vinyl Premium', 'quantity' => '20.000', 'unit' => 'square_metre', 'unit_price' => 40000, 'vat_code' => null]])->assertOk();
    $preview = Proposals::load($this->company, (string) $response->json('proposal_id'))->payload['command']['input']['preview'];

    // 8 000 − 10 % (800) − 500 Kč.
    expect(array_map(fn (array $line) => [$line['name'], $line['discount'] ?? false], $shown))->toBe([['Pokládka vinylu', false], ['Sleva 10 % – Pokládka vinylu', true], ['Sleva 500 Kč', true]])
        ->and(array_map(fn (array $line) => [$line['name'], $line['unit_price'], $line['origin']], Quotes::lines($this->company, $this->quote)))->toBe([['Vinyl Premium', 40000, 'said'], ['Sleva 10 % – Vinyl Premium', -80000, 'discount'], ['Sleva 500 Kč', -50000, 'discount']])
        ->and($preview['payable'])->toBe(670000)
        ->and(array_map(fn (array $line) => [$line['name'], $line['total'], $line['discount'] ?? false], $preview['lines']))->toBe([['Vinyl Premium', 800000, false], ['Sleva 10 % – Vinyl Premium', -80000, true], ['Sleva 500 Kč', -50000, true]]);
});

it('nabídka se slevou: úprava, po které je sleva větší než cena, se nezapíše (#2444)', function () {
    $job = Quotes::load($this->company, $this->quote)->job_id;
    $this->quote = (string) CompanyActions::run($this->company, new CreateQuote($job, Quotes::content()->withDiscounts([new AppliedDiscount(new AmountDiscount(50000), new WholeQuote)])))->data['quote_id'];
    CompanyActions::run($this->company, new RunStatement('update quote_revisions set valid_until = ? where quote_id = ?', [(string) $this->until, $this->quote]));
    $old = ($this->card)();

    $response = quoteCardLinesRequest($this, $old, 1, ($this->lines)(2000))->assertStatus(422);

    expect($response->json('code'))->toBe(Discount::OVER_PRICE)
        ->and($response->json('message'))->toBe('Sleva 500 Kč je větší než cena 400 Kč, ze které se odečítá.')
        ->and(quoteCardLinesStored($this))->toBe([[35000, 'said'], [-50000, 'discount']])
        ->and(Proposals::load($this->company, $old)->status)->toBe(ProposalStatus::Pending);
});

it('karta cizí firmy: 404 a nic se nezmění', function () {
    $old = ($this->card)();
    ['token' => $token, 'company' => $other] = CompanyDetailsApi::owner($this);

    quoteCardLinesRequest($this, $old, 1, ($this->lines)(), token: $token, company: $other)->assertNotFound();

    expect(quoteCardLinesStored($this))->toBe([[35000, 'said']])
        ->and(Proposals::load($this->company, $old)->status)->toBe(ProposalStatus::Pending);
});
