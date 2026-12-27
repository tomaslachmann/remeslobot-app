<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Tools\DraftQuote\DraftQuoteTool;
use App\Domain\Assistant\Tools\DraftQuote\QuoteJob;
use App\Domain\Assistant\Tools\DraftQuote\QuoteValidity;
use App\Domain\Assistant\Tools\PersonTargets;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Company\Company;
use App\Domain\Proposals\TurnKey;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Discount\AppliedDiscount;
use App\Domain\Quotes\Discount\Kinds\Percent\PercentDiscount;
use App\Domain\Quotes\Discount\Targets\Item\QuoteItem;
use App\Domain\Quotes\Quote;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Rules\Defaults\DefaultAgreements;
use App\Domain\Units\Money\MoneyInput;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Conversations;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\PriceList;
use Tests\Support\Quotes;
use Tests\Support\Rules;

/*
 * Koncept nabídky z věty řemeslníka (#1529) přes šev tahu s fake modelem: Bára zavolá `draft_quote` se zakázkou nebo
 * zákazníkem (nová nabídka), nebo s `quote_id` (úprava), s položkami a platností ve dnech; kód ověří zakázku, položky
 * ocení stejnou cestou jako koncept faktury a zapíše `CreateQuote` nebo `EditQuote`. Že model z věty pozná zákazníka,
 * položky a platnost, měří eval. Firma je neplátce, zákazník Jan Novák má jednu otevřenou zakázku; věta „dlažba 12 m²
 * po 1 400, práce 18 000“ je 34 800 Kč.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | podle jména, jedna otevřená zakázka, platnost 30 dní | koncept nabídky; Bára dostane quote_id, verzi, revision_no, platnost a součty z kódu |
 * | dvě otevřené zakázky | nic se nezapíše; výpis otevřených zakázek a otázka, kterou |
 * | víc než 10 otevřených zakázek | nic se nezapíše; výpis má 10 zakázek a `all_open_jobs` skutečný počet |
 * | zákazník bez zakázky / jen s hotovou | nic se nezapíše; Bára řekne, že zakázku je potřeba založit |
 * | úprava konceptu („dlažba je za 1 300“) | `EditQuote` přepíše koncept, verze nabídky se posune, platnost zůstane |
 * | další věta bez `quote_id` (paměť nástrojů prázdná), zakázka má rozpracovaný koncept | zapíše do něj, druhá nabídka nevznikne; Bára dostane jeho `quote_id`, že nová nevznikla, a výčet zmizelých položek |
 * | úprava odeslané nabídky s propadlou platností bez `valid_days` | nic se nezapíše, Bára se na platnost zeptá jako u nové |
 * | úprava odeslané nabídky | nová verze konceptu, odeslaná zůstane beze změny |
 * | úprava přijaté nabídky | odmítnuto, Bára dostane, že přijatou upravit nejde, a nabídne novou nabídku |
 * | věta bez `quote_id`, přijatá nabídka zakázky má i neodeslanou verzi | přijaté se nedotkne, vznikne nová nabídka |
 * | plátce, volná položka bez sazby | koncept s odhadem sazby; Bára dostane, u kterých položek se zeptat na sazbu |
 * | první nabídka, platnost neznámá, žádná dohoda | nic se nezapíše; Bára se zeptá a nabídne dohodu (`propose_rule`) |
 * | platnost neznámá, dohoda o platnosti platí | nic se nezapíše; Bára dostane dohodu a pošle platnost podle ní bez ptaní |
 * | platnost mimo 1 až 365 dní, volná položka bez jednotky | nic se nezapíše, Bára dostane důvod |
 * | cizí firma: zakázka, nabídka, zákazník | nic nevidí, nic nezmění |
 * | obnovený tah | druhá nabídka nevznikne, tatáž odpověď |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    $company = $this->scene->company;
    $this->job = DocumentDrafts::job($company);
    $this->customer = Jobs::load($company, $this->job)->customer_person_id;
    BlindFake::knows($this->job, 'zakázka z přípravy testu; v rozhovoru ji Bára má z hledání, test ten krok vynechává');
    BlindFake::knows($this->customer, 'zákazník zakázky z přípravy testu; Bára ho má z hledání, test ten krok vynechává');
    $this->lines = [
        ['name' => 'Dlažba', 'quantity' => '12', 'unit' => 'square_metre', 'unit_price' => 1400, 'price_list_item_id' => null, 'vat_code' => null],
        ['name' => 'Práce', 'quantity' => '1', 'unit' => 'lump_sum', 'unit_price' => 18000, 'price_list_item_id' => null, 'vat_code' => null],
    ];
    // Řemeslník napíše větu a Bára zavolá nástroj s každým vstupem; vrátí výsledky nástroje [text, chyba].
    $this->call = function (array ...$inputs): array {
        $calls = array_map(fn (array $input, int $i) => Reply::withToolCall(DraftQuoteTool::NAME, ['quote_id' => null, 'job_id' => null, 'name' => 'Jan Novák', 'person_id' => null, 'lines' => $this->lines, 'valid_days' => 30, ...$input], id: "call_quote_{$i}"), $inputs, array_keys($inputs));
        $model = FakeModel::swap([...$calls, Reply::withText('Hotovo.')]);
        Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'Novákovi nabídka: dlažba 12 m² po 1 400, práce 18 000.']);
        TradesmanTurns::run($this->scene);
        Turns::drainEvents();

        return array_map(fn (array $result) => [explode("\n\nV tomto tahu", $result[0])[0], $result[1]], ReplyTurns::results($model));
    };
    // Tělo výsledku (JSON před pokynem) a pokyn za ním.
    $this->body = fn (string $text): array => json_decode(explode("\n\n", $text)[0], true)['body'];
    // Nabídky firmy: zakázka, stav, verze a jejich verze obsahu (číslo, odeslaná, platnost, k úhradě).
    $this->quotes = fn (): array => CompanyContext::run($company->id, fn () => Quote::query()->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (Quote $quote) => ['job' => $quote->job_id, 'state' => $quote->state, 'version' => $quote->version, 'revisions' => QuoteRevision::query()->where('quote_id', $quote->id)->orderBy('revision_no')->get()
            ->map(fn (QuoteRevision $revision) => [$revision->revision_no, $revision->sent_at !== null, $revision->valid_until, $revision->totals['payable']])->all()])->all());
    $this->until = fn (int $days): string => (string) Companies::find($company->id)->today()->plusDays($days);
    // Nabídka z první věty; vrátí její ID, které Bára zná z výsledku.
    $this->drafted = function (): string {
        [[$text]] = ($this->call)([]);
        $quote = ($this->body)($text)['quote_id'];
        BlindFake::knows($quote, 'quote_id z výsledku draft_quote v dřívějším tahu');

        return $quote;
    };
    Turns::drainEvents();
});

afterEach(fn () => Turns::repairInserts());

it('podle jména s jednou otevřenou zakázkou vznikne koncept nabídky; Bára dostane nabídku, verzi a součty z kódu', function () {
    [[$text, $error]] = ($this->call)([]);
    $body = ($this->body)($text);

    expect($error)->toBeFalse()
        ->and($text)->toEndWith(DraftQuoteTool::DRAFTED)
        ->and([$body['version'], $body['revision_no'], $body['valid_until']])->toBe([1, 1, ($this->until)(30)])
        ->and($body['totals'])->toBe(['base' => '34 800 Kč', 'vat' => '0 Kč', 'total' => '34 800 Kč'])
        ->and($body['payable_said'])->toStartWith('34 800 Kč')
        ->and(($this->quotes)())->toBe([['job' => $this->job, 'state' => Quote::DRAFT, 'version' => 1, 'revisions' => [[1, false, ($this->until)(30), 3480000]]]])
        ->and($body['quote_id'])->toBe(CompanyContext::run($this->scene->company->id, fn () => Quote::query()->value('id')));
});

it('cena s haléři jako číslo, jak zní: verze nese haléře přesně; víc desetinných míst se odmítne', function () {
    $this->lines = [[...$this->lines[0], 'quantity' => '1', 'unit_price' => 1400.5]];
    [[$text, $error]] = ($this->call)([]);

    expect($error)->toBeFalse()
        ->and(($this->body)($text)['payable_said'])->toStartWith('1 400,50 Kč')
        ->and(($this->quotes)()[0]['revisions'][0][3])->toBe(140050);

    $this->lines = [[...$this->lines[0], 'unit_price' => 1400.505]];
    expect(($this->call)([])[0])->toBe([QuoteJob::NOT_DRAFTED.'Položka 1: '.MoneyInput::INVALID, true]);
});

it('zákazník se dvěma otevřenými zakázkami: nic se nezapíše, Bára dostane výpis a zeptá se', function () {
    Jobs::create($this->scene->company, $this->customer, 'Plot');

    [[$text, $error]] = ($this->call)([]);

    expect($error)->toBeFalse()
        ->and(array_column(($this->body)($text)['open_jobs'], 'title'))->toBe(['Koupelna Nováková', 'Plot'])
        ->and($text)->toEndWith(QuoteJob::WHICH)
        ->and(($this->quotes)())->toBe([]);
});

it('víc než 10 otevřených zakázek: nic se nezapíše, výpis má 10 zakázek a skutečný počet', function () {
    foreach (range(1, 10) as $number) {
        Jobs::create($this->scene->company, $this->customer, "Zakázka {$number}");
    }

    [[$text, $error]] = ($this->call)([]);
    $body = ($this->body)($text);

    expect($error)->toBeFalse()
        ->and(count($body['open_jobs']))->toBe(10)
        ->and($body['all_open_jobs'])->toBe(11)
        ->and(($this->quotes)())->toBe([]);
});

it('zákazník bez otevřené zakázky: nic se nezapíše, Bára řekne, že zakázku je potřeba založit', function (Closure $customer) {
    $name = $customer($this->scene->company, $this->job);

    [[$text, $error]] = ($this->call)(['name' => $name]);

    expect([$text, $error])->toBe([sprintf(QuoteJob::NO_OPEN_JOB, $name), true])
        ->and(($this->quotes)())->toBe([]);
})->with([
    'jediná zakázka je hotová' => [function (Company $company, string $job): string {
        CompanyActions::run($company, new RunStatement("update jobs set status = 'completed' where id = ?", [$job]));

        return 'Jan Novák';
    }],
    'žádná zakázka' => [function (Company $company): string {
        People::create($company, 'Petr Malý', '777555111');

        return 'Petr Malý';
    }],
]);

it('úprava konceptu přepíše koncept a posune verzi nabídky; bez valid_days platnost zůstane', function () {
    $quote = ($this->drafted)();

    [[$text, $error]] = ($this->call)(['quote_id' => $quote, 'name' => null, 'valid_days' => null, 'lines' => [[...$this->lines[0], 'unit_price' => 1300, 'line_key' => 1], [...$this->lines[1], 'line_key' => 2]]]);

    expect($error)->toBeFalse()
        ->and(($this->body)($text))->toMatchArray(['quote_id' => $quote, 'version' => 2, 'revision_no' => 1, 'valid_until' => ($this->until)(30)])
        ->and(($this->quotes)()[0]['revisions'])->toBe([[1, false, ($this->until)(30), 3360000]]);
});

it('další věta bez quote_id zapíše do rozpracovaného konceptu zakázky, druhá nabídka nevznikne', function () {
    $quote = ($this->drafted)();

    [[$text, $error]] = ($this->call)(['lines' => [[...$this->lines[0], 'unit_price' => 1300]]]);

    expect($error)->toBeFalse()
        ->and(($this->body)($text))->toMatchArray(['quote_id' => $quote, 'version' => 2, 'revision_no' => 1])
        ->and($text)->toContain(DraftQuoteTool::DRAFTED.DraftQuoteTool::INTO_DRAFT.' Koncept měl i položky')->toContain('Práce, 1 ')
        ->and(array_map(fn (array $quote) => [$quote['version'], $quote['revisions']], ($this->quotes)()))->toBe([[2, [[1, false, ($this->until)(30), 1560000]]]]);
});

it('úprava odeslané nabídky s propadlou platností bez valid_days se zeptá na platnost a nic nezapíše', function () {
    $company = $this->scene->company;
    $quote = ($this->drafted)();
    CompanyActions::run($company, new RunStatement('update quote_revisions set valid_until = ? where quote_id = ?', [(string) Companies::find($company->id)->today()->plusDays(-1), $quote]));
    expect(Quotes::run($company, SendQuote::direct($quote, 1))->ok())->toBeTrue();
    $before = ($this->quotes)();

    [[$text, $error]] = ($this->call)(['quote_id' => $quote, 'name' => null, 'valid_days' => null]);

    expect([$text, $error])->toBe([QuoteValidity::ASK, true])
        ->and(($this->quotes)())->toBe($before);
});

it('úprava odeslané nabídky je nová verze konceptu; odeslaná zůstane', function () {
    $quote = ($this->drafted)();
    expect(Quotes::run($this->scene->company, SendQuote::direct($quote, 1))->ok())->toBeTrue();

    [[$text, $error]] = ($this->call)(['quote_id' => $quote, 'name' => null, 'valid_days' => 14, 'lines' => [[...$this->lines[0], 'unit_price' => 1300, 'line_key' => 1], [...$this->lines[1], 'line_key' => 2]]]);

    expect($error)->toBeFalse()
        ->and(($this->body)($text)['revision_no'])->toBe(2)
        ->and(($this->quotes)()[0]['revisions'])->toBe([[1, true, ($this->until)(30), 3480000], [2, false, ($this->until)(14), 3360000]]);
});

it('úprava přijaté nabídky se odmítne a Bára nabídne novou nabídku', function () {
    $quote = ($this->drafted)();
    Quotes::run($this->scene->company, SendQuote::direct($quote, 1));
    Quotes::setState($this->scene->company, $quote, Quote::ACCEPTED);
    $before = ($this->quotes)();

    // Bez klíčů řádků: i tak Bára dostane, že přijatou nabídku upravit nejde, ne radu poslat klíče.
    [[$text, $error]] = ($this->call)(['quote_id' => $quote, 'name' => null, 'lines' => [[...$this->lines[0], 'unit_price' => 1300], $this->lines[1]]]);

    expect([$text, $error])->toBe([DraftQuoteTool::CLOSED, true])
        ->and(($this->quotes)())->toBe($before);
});

it('věta bez quote_id nesáhne na přijatou nabídku s neodeslanou verzí a založí novou', function () {
    $company = $this->scene->company;
    $quote = ($this->drafted)();
    expect(Quotes::run($company, SendQuote::direct($quote, 1))->ok())->toBeTrue();
    ($this->call)(['quote_id' => $quote, 'name' => null, 'lines' => [[...$this->lines[0], 'unit_price' => 1300, 'line_key' => 1], [...$this->lines[1], 'line_key' => 2]]]);
    // Dnes takový stav přijetím nevznikne (AcceptQuote čekající novější verzi odmítne), starší přijatá nabídka ho mít může.
    Quotes::setState($company, $quote, Quote::ACCEPTED);
    $accepted = ($this->quotes)()[0];

    [[$text, $error]] = ($this->call)([]);

    expect($error)->toBeFalse()
        ->and(($this->body)($text)['quote_id'])->not->toBe($quote)
        ->and($text)->not->toContain(DraftQuoteTool::INTO_DRAFT)
        ->and(($this->quotes)())->toHaveCount(2)
        ->and(($this->quotes)()[0])->toBe($accepted);
});

it('plátce: volná položka bez sazby má odhad a Bára dostane, u kterých položek se na sazbu zeptat', function () {
    PriceList::vatPayer($this->scene->company, true);

    [[$text, $error]] = ($this->call)(['lines' => [$this->lines[0], [...$this->lines[1], 'vat_code' => 'reduced']]]);

    expect($error)->toBeFalse()
        ->and($text)->toEndWith(DraftQuoteTool::DRAFTED.sprintf(DraftQuoteTool::ESTIMATED, '1'))
        ->and(CompanyContext::run($this->scene->company->id, fn () => array_column(QuoteRevision::query()->firstOrFail()->lines(), 'vat_estimated')))->toBe([true, false]);
});

it('výsledek nese klíče řádků a odhad sazby se hlásí pořadím položky, i když je před ní řádek slevy', function () {
    PriceList::vatPayer($this->scene->company, true);
    $company = $this->scene->company;
    [[$text]] = ($this->call)(['lines' => [[...$this->lines[0], 'vat_code' => 'reduced'], $this->lines[1]]]);
    $quote = ($this->body)($text)['quote_id'];
    BlindFake::knows($quote, 'quote_id z výsledku draft_quote v dřívějším tahu');
    // Sleva na první položku: její řádek je mezi dlažbou a prací.
    $content = CompanyContext::run($company->id, fn () => QuoteRevision::query()->firstOrFail()->content()->withDiscount(new AppliedDiscount(new PercentDiscount(1000), new QuoteItem(1))));
    expect(CompanyActions::run($company, new EditQuote($quote, 1, $content))->ok())->toBeTrue();

    [[$edited, $error]] = ($this->call)(['quote_id' => $quote, 'name' => null, 'valid_days' => null, 'lines' => [[...$this->lines[0], 'vat_code' => 'reduced', 'line_key' => 1], [...$this->lines[1], 'line_key' => 2]]]);

    expect($error)->toBeFalse()
        ->and(($this->body)($text)['lines'])->toBe([['line_key' => 1, 'name' => 'Dlažba'], ['line_key' => 2, 'name' => 'Práce']])
        ->and(($this->body)($edited)['lines'])->toBe([['line_key' => 1, 'name' => 'Dlažba'], ['line_key' => 2, 'name' => 'Práce']])
        ->and($edited)->toContain(sprintf(DraftQuoteTool::ESTIMATED, '2'))
        ->and(CompanyContext::run($company->id, fn () => array_column(QuoteRevision::query()->firstOrFail()->lines(), 'name')))->toBe(['Dlažba', 'Sleva 10 % – Dlažba', 'Práce']);
});

it('platnost neznámá a dohoda o ní není: nic se nezapíše, Bára se zeptá a nabídne dohodu', function (Closure $before) {
    $before($this->scene->company);

    [[$text, $error]] = ($this->call)(['valid_days' => null]);

    expect([$text, $error])->toBe([QuoteValidity::ASK, true])
        ->and(($this->quotes)())->toBe([]);
})->with([
    'žádné dohody' => [fn () => null],
    // Výchozí dohody nové firmy (autonomie) nejsou volné dohody, a tak se Bára zeptá (review #1877 S1).
    'jen výchozí dohody firmy' => [function ($company) {
        foreach (app(DefaultAgreements::class)->forNewCompany() as $agreement) {
            Rules::id(CompanyActions::run($company, $agreement, actor: Rules::tradesman($company)));
        }
    }],
]);

it('platnost neznámá a dohoda platí: Bára ji dostane, pošle platnost podle ní a nabídka vznikne bez otázky', function () {
    Rules::agree($this->scene->company, 'free', 'company', null, 'Nabídky platí 14 dní.');

    [[$asked, $askError], [$drafted, $draftError]] = ($this->call)(['valid_days' => null], ['valid_days' => 14]);

    expect($askError)->toBeTrue()
        ->and($asked)->toStartWith(QuoteValidity::FROM_AGREEMENTS)->toContain('Nabídky platí 14 dní.')
        ->and($draftError)->toBeFalse()
        ->and(($this->body)($drafted)['valid_until'])->toBe(($this->until)(14))
        ->and(count(($this->quotes)()))->toBe(1);
});

it('neplatná platnost nebo položka: nic se nezapíše, Bára dostane důvod', function (array $input, string $starts) {
    [[$text, $error]] = ($this->call)($input);

    expect($error)->toBeTrue()
        ->and($text)->toStartWith($starts)
        ->and(($this->quotes)())->toBe([]);
})->with([
    'nula dní' => [['valid_days' => 0], QuoteValidity::INVALID_DAYS],
    'přes rok' => [['valid_days' => 366], QuoteValidity::INVALID_DAYS],
    'volná položka bez jednotky' => [['lines' => [['name' => 'Dlažba', 'quantity' => '12', 'unit' => null, 'unit_price' => 1400, 'price_list_item_id' => null, 'vat_code' => null]]], QuoteJob::NOT_DRAFTED.'Položka 1: '],
    'žádná položka' => [['lines' => []], QuoteJob::NOT_DRAFTED.'Pošli aspoň jednu položku.'],
]);

it('cizí firma: zakázku, nabídku ani zákazníka nevidí a nic nezmění', function (Closure $input, array $said) {
    $other = Companies::create('Svoboda');
    $job = Jobs::create($other, People::create($other, 'Petr Dvořák', '777000222'));
    $quote = CompanyActions::string(CompanyActions::run($other, new CreateQuote($job, Quotes::content()))->data['quote_id'] ?? null, 'Nabídka nevznikla.');
    BlindFake::knows($job, 'test chyby: id jiné firmy; nástroj ho má odmítnout');
    BlindFake::knows($quote, 'test chyby: id jiné firmy; nástroj ho má odmítnout');

    [[$text, $error]] = ($this->call)($input($job, $quote));

    expect([$text, $error])->toBe($said)
        ->and(($this->quotes)())->toBe([])
        ->and(CompanyContext::run($other->id, fn () => Quote::query()->value('version')))->toBe(1);
})->with([
    'zakázka podle ID' => [fn (string $job) => ['job_id' => $job, 'name' => null], [QuoteJob::NO_JOB, true]],
    'nabídka podle ID' => [fn (string $job, string $quote) => ['quote_id' => $quote, 'name' => null], [DraftQuoteTool::NO_QUOTE, true]],
    'zákazník podle jména' => [fn () => ['name' => 'Petr Dvořák'], [PersonTargets::NOBODY, false]],
]);

it('obnovený tah nezaloží druhou nabídku a řekne totéž', function () {
    $company = $this->scene->company;
    $turn = new AssistantTurn((string) Str::uuid7(), $company->id, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $this->scene->workerId, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());
    $run = new ToolRun($turn, TurnKey::call($turn->id, 1, 0), Actor::assistantFor($company->id, $this->scene->workerId));
    $direct = function () use ($run): ToolOutcome {
        $outcome = app(DraftQuoteTool::class)->run(new ToolCall('call_restored', DraftQuoteTool::NAME, (string) json_encode(['quote_id' => null, 'job_id' => $this->job, 'name' => null, 'person_id' => null, 'lines' => $this->lines, 'valid_days' => 30])), $run);
        Turns::drainEvents();

        return $outcome;
    };

    $first = $direct();
    $again = $direct();

    expect([$again->text, $again->isError])->toBe([$first->text, false])
        ->and(count(($this->quotes)()))->toBe(1);
});
