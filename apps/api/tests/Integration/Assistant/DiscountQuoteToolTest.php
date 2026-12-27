<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\FollowUp\AnswerRelay;
use App\Domain\Assistant\FollowUp\RunFollowUpTurn;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Assistant\Tools\DiscountQuote\DiscountBases;
use App\Domain\Assistant\Tools\DiscountQuote\DiscountQuoteTool;
use App\Domain\Assistant\Tools\DiscountQuote\DiscountSentences;
use App\Domain\Assistant\Tools\DiscountQuote\SaidDiscount;
use App\Domain\Assistant\Tools\DraftQuote\DraftQuoteTool;
use App\Domain\Assistant\Tools\HisWords\HisWordsInTurn;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\WithdrawQuote\WithdrawQuoteTool;
use App\Domain\Proposals\Commands\SendQuote\SendQuoteCommand;
use App\Domain\Proposals\Commands\WithdrawQuote\WithdrawQuoteCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\TurnKey;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\EditQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Content\QuoteContent;
use App\Domain\Quotes\Content\QuoteLine;
use App\Domain\Quotes\Quote;
use App\Domain\Units\Unit;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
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
use Tests\Support\Proposals;
use Tests\Support\Quotes;
use Tests\Support\Rooms;

/*
 * Sleva z nabídky řečená větou (`discount_quote`, story #47, #1819; zakladatel 25. 12. 2026: „Připravit novou verzi
 * a nabídnout k odeslání (Doporučeno)“) přes šev tahu s fake modelem. Že model nástroj zavolá, měří eval. Slevu v korunách drží `DiscountQuoteAmountTest`. Nabídka
 * z `Quotes::content()`: 20 m² po 350 Kč, 7 000 Kč, odeslaná.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | zákazník se na slevu ptal (předání i otázka textem), řemeslník řekne procento, i jiné než volby na kartě | nová verze, karta „Poslat nabídku?“ s podpisem, otázka vyřízená; navazující tah nevznikne a tah zákazníka ví, že odpověď čeká |
 * | nikdo se neptal | nová verze a karta |
 * | otázka jiného zákazníka, na jinou věc, na jinou nabídku nebo mladší než jeho věta | zůstane čekat |
 * | jiná sleva dřív, než první odešla (i u nabídky, která ještě neodešla) | nahradí ji, nesčítá se; jediná čekající karta dál nese otázku zákazníka |
 * | zákazník slevu už dostal, nebo je nad odeslanou verzí úprava bez slevy | bez `from` se nezapíše nic a Bára dostane částky ze všech základů |
 * | zákazník slevu už dostal a řemeslník ťukl na další, která ještě neodešla | zase obě částky a výběr (zakladatel 26. 12. 2026: „Zeptat se znovu“) |
 * | neodeslaná úprava se slevou s jinou cenou, než má zákazník / za tutéž cenu | zase částky a výběr / neptá se, úprava zůstane |
 * | odeslaná se slevou, upravená větou a znovu odeslaná | sleva v ní zůstane poznat: obě částky a výběr |
 * | prošlá platnost doplněná přes `draft_quote` | sleva jde zapsat z kterékoli ceny, platí doplněná platnost |
 * | vybraná cena je z verze bez později přidané položky | zapíše se a Bára řekne, co zmizelo |
 * | nabídku mezitím změnil někdo jiný; nabídka cizí firmy | nezapíše se nic |
 * | řemeslník si základ rozmyslí dřív, než sleva odešla (`from`) | platí ten, který řekl naposled |
 * | druhá sleva u plátce s dvěma sazbami a haléři | na haléř totéž, jako kdyby byla první |
 * | na řemeslníka čeká karta ke stažení nabídky | stáhne se a Bára se to dozví |
 * | odmítnutá, stažená | nová verze a karta |
 * | přijatá, neznámá, nesmyslné procento, cizí slova, prošlá platnost | nezapíše se nic, otázka čeká dál, Bára dostane důvod |
 * | obnovený tah | totéž, jedna verze, jedna karta |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    Queue::fake();
    $this->scene = Appointments::scene();
    $this->company = $this->scene->company;
    $this->room = (string) Rooms::sms($this->company, '777123456', 'Dal byste mi slevu?')->roomId;
    // Koncept nabídky zákazníka místnosti s platností za 30 dní; `$sent` ho rovnou odešle.
    $this->newQuote = function (bool $sent = true, ?QuoteContent $content = null): string {
        $quote = (string) CompanyActions::run($this->company, new CreateQuote($this->scene->jobId, $content ?? Quotes::content()))->data['quote_id'];
        CompanyActions::run($this->company, new RunStatement('update quote_revisions set valid_until = ? where quote_id = ?', [(string) $this->company->today()->plusDays(30), $quote]));
        if ($sent) {
            expect(Quotes::run($this->company, SendQuote::direct($quote, 1))->ok())->toBeTrue();
        }
        BlindFake::knows($quote, 'quote_id z otázky zákazníka nebo z dřívějšího tahu');

        return $quote;
    };
    $this->quote = ($this->newQuote)();
    // Řemeslník řekne `$text` a Bára zavolá `discount_quote`; vrátí [výsledek pro model, chyba].
    $this->discount = function (int|float $percent, ?string $from = null, string $text = 'Dej mu slevu.', ?string $said = null, ?string $quote = null): array {
        $model = TradesmanTurns::ask($this->scene, $text, [Reply::withToolCall(DiscountQuoteTool::NAME, discountToolInput($quote ?? $this->quote, $percent, $said ?? $text, $from), id: 'call_discount'), Reply::withText('Hotovo.')]);
        Turns::drainEvents();

        return array_map(fn (array $result) => [explode("\n\nV tomto tahu", $result[0])[0], $result[1]], ReplyTurns::results($model))[0];
    };
    // Otázka zákazníka na slevu, jak ji položí tah zákazníka tvrzením `handoff`.
    $this->handoff = function (): string {
        FakeModel::swap([ReplyTurns::call('Zeptám se.', [['kind' => 'handoff', 'topic_kind' => 'discount', 'requested_discount_bp' => 1000, 'quote_id' => $this->quote]])]);
        Turns::run($this->company, $this->room);

        return CompanyContext::run($this->company->id, fn () => Proposal::query()->where('type', 'question')->sole()->id);
    };
    Turns::drainEvents();
});

afterEach(fn () => Turns::repairInserts());

/** @return array<string, mixed> */
function discountToolInput(string $quote, int|float $percent, string $said, ?string $from = null): array
{
    return ['quote_id' => $quote, 'discount_percent' => $percent, 'discount_amount' => null, 'amount_vat' => null, 'line_key' => null, 'remove' => false, 'said' => $said, 'from' => $from];
}

/** Otázka na slevu, kterou v tahu zákazníka položí `ask_tradesman`: odpověď slovy by jinak předal navazující tah. */
function discountToolAsked(object $test): string
{
    FakeModel::swap([Reply::withToolCall(AskTradesmanTool::NAME, ['question' => 'Zákazník chce slevu. Dáte mu ji?', 'topic_kind' => 'discount', 'requested_discount_bp' => 1000, 'quote_id' => $test->quote], id: 'call_ask'), Reply::withText('Zeptám se.'), ReplyTurns::forcedFails()]);
    Turns::run($test->company, $test->room);

    return CompanyContext::run($test->company->id, fn () => Proposal::query()->where('type', 'question')->sole()->id);
}

/** Textová otázka z tahu zákazníka v místnosti `$room`, bez údaje o nabídce. */
function discountToolQuestion(object $test, string $room, string $topic = 'discount'): string
{
    return Proposals::id(Proposals::send($test->company, Proposals::make('question', ['kind' => 'text', 'text' => 'Dáte slevu?', 'topic_kind' => $topic], $room, turnId: Turns::finished($test->company, AssistantMode::Customer, $room))));
}

/** @return Collection<int, Proposal> čekající karty k odeslání nabídky */
function discountToolCards(object $test): Collection
{
    return CompanyContext::run($test->company->id, fn () => Proposal::query()->where('payload->command->type', SendQuoteCommand::NAME)->where('status', ProposalStatus::Pending)->get()->toBase());
}

/** @return list<array{0: string, 1: string}> odpovědi, které na zákazníka čekají u řemeslníka: [otázka, karta] */
function discountToolWaiting(object $test): array
{
    return CompanyContext::run($test->company->id, fn () => array_map(fn (array $waiting) => [$waiting['answer']->id, $waiting['card']->id], app(AnswerRelay::class)->waiting($test->company->id, $test->room)));
}

/** @param  list<array{0: string, 1: string, 2: int}>  $lines  název, množství a cena; jako z `draft_quote`, tedy bez ceny před slevou */
function discountToolEdit(object $test, array $lines, int $days = 30): void
{
    $quote = Quotes::load($test->company, $test->quote);
    $content = new QuoteContent(array_map(fn (array $line) => new QuoteLine($line[0], $line[1], Unit::SquareMetre, $line[2], 'non_payer', null, 'said'), $lines), 'net', Quotes::content()->taxableDate, (string) $test->company->today()->plusDays($days));
    expect(CompanyActions::run($test->company, new EditQuote($quote->id, $quote->version, $content))->ok())->toBeTrue();
}

/** Odešle poslední verzi nabídky zákazníkovi. */
function discountToolSend(object $test): void
{
    expect(Quotes::run($test->company, SendQuote::direct($test->quote, Quotes::load($test->company, $test->quote)->version))->ok())->toBeTrue();
}

/** Poslední verze nabídky: [číslo, částka k úhradě v haléřích, odeslaná]. */
function discountToolRevision(object $test): array
{
    $revision = Quotes::revision($test->company, $test->quote);

    return [$revision->revision_no, $revision->totals['payable'], $revision->sent_at !== null];
}

it('sleva řečená větou na otázku zákazníka: nová verze, karta k odeslání a jediný odesílatel', function (Closure $ask) {
    $question = $ask($this);

    // Osm procent mezi volbami karty (10 % a 5 %) není.
    [$text, $error] = ($this->discount)(8, text: 'Dej mu osm procent.');

    $send = discountToolCards($this)->sole();
    $answered = Proposals::load($this->company, $question);
    expect($error)->toBeFalse()
        ->and($text)->toStartWith(sprintf(DiscountSentences::READY, '8 %', '7 000 Kč', '6 440 Kč').DiscountQuoteTool::ANSWERED)->toContain('„Poslat nabídku na 6 440 Kč')
        ->and(discountToolRevision($this))->toBe([2, 644000, false])
        ->and(array_column(Quotes::lines($this->company, $this->quote), 'unit_price'))->toBe([35000, -56000])
        ->and(array_column(Quotes::lines($this->company, $this->quote), 'name'))->toBe(['Pokládka vinylu', 'Sleva 8 %'])
        ->and($send->requires_signature)->toBeTrue()
        ->and($send->subject_id)->toBe($this->scene->workerId)
        ->and($send->turn_id)->not->toBeNull()
        ->and($send->follows_id)->toBe($question)
        ->and($answered->status)->not->toBe(ProposalStatus::Pending)
        ->and($answered->answerWords())->toBe('Dej mu osm procent.')
        // Zpráva z odpovědi čeká na řemeslníka: vidí to tah zákazníka i ostatní, kdo by mu chtěli psát.
        ->and(discountToolWaiting($this))->toBe([[$question, $send->id]]);
    Queue::assertNotPushed(RunFollowUpTurn::class);
})->with([
    'předání z odpovědi zákazníkovi' => [fn (object $test) => ($test->handoff)()],
    'otázka z ask_tradesman' => [fn (object $test) => discountToolAsked($test)],
]);

it('sleva řečená sama od sebe: nová verze a karta k odeslání', function (int|float $percent, int $payable) {
    [, $error] = ($this->discount)($percent, text: 'Dej Novákovi slevu.');

    expect($error)->toBeFalse()
        ->and(discountToolRevision($this))->toBe([2, $payable, false])
        ->and(discountToolCards($this)->sole()->follows_id)->toBeNull();
})->with(['sedm a půl procenta' => [7.5, 647500], 'celá cena' => [100, 0]]);

it('otázka, na kterou sleva neodpovídá, čeká dál', function (Closure $ask) {
    $question = $ask($this);

    [$text, $error] = ($this->discount)(10);

    expect($error)->toBeFalse()
        ->and($text)->not->toContain(DiscountQuoteTool::ANSWERED)
        ->and(Proposals::load($this->company, $question)->status)->toBe(ProposalStatus::Pending)
        ->and(discountToolCards($this)->sole()->follows_id)->toBeNull();
})->with([
    'jiný zákazník' => [fn (object $test) => discountToolQuestion($test, (string) Rooms::sms($test->company, '602111222', 'Dostanu slevu?')->roomId)],
    'jiná věc' => [fn (object $test) => discountToolQuestion($test, $test->room, 'work_date')],
    'jiná nabídka' => [function (object $test) {
        $question = ($test->handoff)();
        $test->quote = ($test->newQuote)();

        return $question;
    }],
    'otázka vznikla až po jeho větě' => [function (object $test) {
        $question = discountToolQuestion($test, $test->room);
        DB::connection('pgsql_owner')->table('proposals')->where('id', $question)->update(['created_at' => now()->addHour()]);

        return $question;
    }],
]);

it('nová sleva nahradí slevu, která ještě neodešla, a totéž podruhé nic nezdvojí', function (bool $sent, int $revision) {
    $this->quote = ($this->newQuote)($sent);
    $question = discountToolQuestion($this, $this->room);
    ($this->discount)(10);
    $first = discountToolCards($this)->sole()->id;

    [$text] = ($this->discount)(15, text: 'Ne, radši patnáct.');
    [$again] = ($this->discount)(15, text: 'Ne, radši patnáct.');

    $send = discountToolCards($this)->sole();
    expect($text)->toStartWith(sprintf(DiscountSentences::READY, '15 %', '7 000 Kč', '5 950 Kč').DiscountQuoteTool::ANSWERED)
        ->and($again)->toBe($text)
        ->and(discountToolRevision($this))->toBe([$revision, 595000, false])
        ->and($send->id)->not->toBe($first)
        ->and(Proposals::load($this->company, $first)->status)->toBe(ProposalStatus::Withdrawn)
        // Zákazník na odpověď čeká dál: nová karta převzala jeho otázku.
        ->and($send->follows_id)->toBe($question)
        ->and(discountToolWaiting($this))->toBe([[$question, $send->id]]);
})->with(['odeslaná nabídka' => [true, 2], 'nabídka, která ještě neodešla' => [false, 1]]);

it('sleva se nesčítá ani po úpravě konceptu: úprava ji nechá a nová ji nahradí', function () {
    $this->quote = ($this->newQuote)(false);
    ($this->discount)(10);
    $quote = Quotes::load($this->company, $this->quote);
    $extra = new QuoteLine('Doprava', '1.000', Unit::LumpSum, 50000, 'non_payer', null, 'said');
    // Úprava posílá jen položky; slevu si nabídka drží a přepočítá: 10 % ze 7 500 Kč.
    expect(CompanyActions::run($this->company, new EditQuote($quote->id, $quote->version, new QuoteContent([Quotes::content()->lines[0], $extra], 'net', Quotes::content()->taxableDate, (string) $this->company->today()->plusDays(30))))->ok())->toBeTrue();

    $kept = discountToolRevision($this);

    ($this->discount)(15);

    // 85 % ze 7 000 a z 500 Kč.
    expect($kept)->toBe([1, 675000, false])
        ->and(discountToolRevision($this))->toBe([1, 637500, false])
        ->and(array_column(Quotes::lines($this->company, $this->quote), 'name'))->toBe(['Pokládka vinylu', 'Doprava', 'Sleva 15 %']);
});

it('zákazník slevu už dostal: nic se nezapíše a vybere řemeslník', function (string $from, int $payable) {
    ($this->discount)(10);
    discountToolSend($this);

    $unclear = ($this->discount)(15, text: 'Dej mu patnáct.');
    $between = discountToolRevision($this);
    [, $error] = ($this->discount)(15, $from, 'Vyber tuhle.');

    expect($unclear)->toBe([sprintf(DiscountSentences::WHICH, sprintf(DiscountSentences::BASES['original'], '15 %', '7 000 Kč', '5 950 Kč').sprintf(DiscountSentences::BASES['sent'], '15 %', '6 300 Kč', '5 355 Kč')), true])
        ->and($between)->toBe([2, 630000, true])
        ->and($error)->toBeFalse()
        ->and(discountToolRevision($this))->toBe([3, $payable, false]);
})->with([
    'z ceny před slevou' => [DiscountBases::FROM_ORIGINAL, 595000],
    'z ceny, kterou má' => [DiscountBases::FROM_SENT, 535500],
]);

it('řemeslník si základ rozmyslí dřív, než sleva odešla: platí ten, který řekl naposled', function (string $first, string $then, int $payable) {
    ($this->discount)(10);
    discountToolSend($this);
    ($this->discount)(15, $first, 'Vyber tuhle.');

    [, $error] = ($this->discount)(15, $then, 'Ne, z té druhé.');

    expect($error)->toBeFalse()
        ->and(discountToolRevision($this))->toBe([3, $payable, false])
        ->and(discountToolCards($this))->toHaveCount(1);
})->with([
    'z ceny před slevou na dnešní' => [DiscountBases::FROM_ORIGINAL, DiscountBases::FROM_SENT, 535500],
    'z dnešní na cenu před slevou' => [DiscountBases::FROM_SENT, DiscountBases::FROM_ORIGINAL, 595000],
]);

it('plátce s dvěma sazbami a haléři: druhá sleva vyjde na haléř stejně, jako kdyby byla první', function () {
    $content = fn () => new QuoteContent([
        new QuoteLine('Pokládka vinylu', '2.500', Unit::SquareMetre, 35011, 'standard', 'standard', 'said'),
        new QuoteLine('Montáž', '1.000', Unit::Piece, 33333, 'standard', 'standard', 'said'),
        new QuoteLine('Lišty', '1.000', Unit::Piece, 10001, 'standard', 'reduced', 'said'),
    ], 'net', '2026-11-05', (string) $this->company->today()->plusDays(30));
    $prices = fn () => array_column(Quotes::lines($this->company, $this->quote), 'unit_price');
    $this->quote = ($this->newQuote)(false, $content());
    ($this->discount)(15);
    $direct = [discountToolRevision($this), $prices()];
    $this->quote = ($this->newQuote)(false, $content());
    ($this->discount)(7.5);
    $lower = discountToolRevision($this);
    ($this->discount)(15);

    expect([discountToolRevision($this), $prices()])->toBe($direct)
        ->and($lower[1])->toBeGreaterThan($direct[0][1])
        // 15 % z 1 308,62 Kč je 196,29 Kč: 181,29 Kč ve 21 % a 15 Kč ve 12 %. Po slevě 1 027,32 Kč a 21 % (215,74 Kč); 85,01 Kč a 12 % (10,20 Kč).
        ->and($direct)->toBe([[1, 133827, false], [35011, 33333, 10001, -18129, -1500]]);
});

it('čekající karta ke stažení nabídky se kvůli nové verzi stáhne a Bára se to dozví', function () {
    TradesmanTurns::ask($this->scene, 'Stáhni tu nabídku.', [Reply::withToolCall(WithdrawQuoteTool::NAME, ['quote_id' => $this->quote], id: 'call_withdraw'), Reply::withText('Stáhnout?')]);
    Turns::drainEvents();
    $pending = fn () => CompanyContext::run($this->company->id, fn () => Proposal::query()->where('payload->command->type', WithdrawQuoteCommand::NAME)->where('status', ProposalStatus::Pending)->count());
    expect($pending())->toBe(1);

    [$text, $error] = ($this->discount)(10);

    expect($error)->toBeFalse()
        ->and($text)->toContain(WithdrawQuoteTool::STALE_WITHDRAWN)
        ->and($pending())->toBe(0);
});

it('nad odeslanou verzí je úprava bez slevy: nic se nezapíše a vybere řemeslník', function (string $from, int $payable) {
    $quote = Quotes::load($this->company, $this->quote);
    $line = Quotes::content()->lines[0];
    $edited = new QuoteLine($line->name, $line->quantity, $line->unit, 40000, $line->vatMode, $line->vatCode, $line->origin);
    expect(CompanyActions::run($this->company, new EditQuote($quote->id, $quote->version, new QuoteContent([$edited], 'net', Quotes::content()->taxableDate, (string) $this->company->today()->plusDays(30))))->ok())->toBeTrue();

    $unclear = ($this->discount)(10);
    $between = discountToolRevision($this);
    ($this->discount)(10, $from);

    expect($unclear)->toBe([sprintf(DiscountSentences::WHICH, sprintf(DiscountSentences::BASES['sent'], '10 %', '7 000 Kč', '6 300 Kč').sprintf(DiscountSentences::BASES['unsent'], '10 %', '8 000 Kč', '7 200 Kč').DiscountSentences::EDITS_LOST), true])
        ->and($between)->toBe([2, 800000, false])
        ->and(discountToolRevision($this))->toBe([2, $payable, false]);
})->with([
    'z verze, kterou zákazník má' => [DiscountBases::FROM_SENT, 630000],
    'z neodeslané' => [DiscountBases::FROM_UNSENT, 720000],
]);

it('odmítnutá a stažená nabídka: sleva se zapíše a nabídne k odeslání', function (string $state) {
    Quotes::setState($this->company, $this->quote, $state);

    [, $error] = ($this->discount)(10);

    expect($error)->toBeFalse()
        ->and(discountToolRevision($this))->toBe([2, 630000, false])
        ->and(discountToolCards($this))->toHaveCount(1);
})->with([Quote::DECLINED, Quote::WITHDRAWN]);

it('volba na kartě ťuknutá dřív: věta slevu nahradí a otázka zákazníka zůstane u nové karty', function () {
    $question = ($this->handoff)();
    Proposals::answer($this->company, $this->scene->workerId, $question, ['option' => 'Po slevě 10 %: 6 300 Kč']);
    Turns::drainEvents();

    [, $error] = ($this->discount)(15, text: 'Ne, radši patnáct.');

    expect($error)->toBeFalse()
        ->and(discountToolRevision($this))->toBe([2, 595000, false])
        ->and(discountToolCards($this)->sole()->follows_id)->toBe($question);
});

it('zákazník slevu už dostal a řemeslník ťukl na další: jiná sleva řečená větou se zase ptá s oběma částkami', function (string $from, int $payable) {
    ($this->discount)(10);
    discountToolSend($this);
    $question = ($this->handoff)();
    Proposals::answer($this->company, $this->scene->workerId, $question, ['option' => 'Po slevě 5 %: 5 985 Kč']);
    Turns::drainEvents();
    $tapped = discountToolCards($this)->sole()->id;

    $unclear = ($this->discount)(15, text: 'Ne, radši patnáct.');
    $between = [discountToolRevision($this), discountToolCards($this)->sole()->id];
    [, $error] = ($this->discount)(15, $from, 'Vyber tuhle.');

    expect($unclear)->toBe([sprintf(DiscountSentences::WHICH, sprintf(DiscountSentences::BASES['original'], '15 %', '7 000 Kč', '5 950 Kč').sprintf(DiscountSentences::BASES['sent'], '15 %', '6 300 Kč', '5 355 Kč')), true])
        ->and($between)->toBe([[3, 598500, false], $tapped])
        ->and($error)->toBeFalse()
        ->and(discountToolRevision($this))->toBe([3, $payable, false])
        ->and(discountToolCards($this)->sole()->follows_id)->toBe($question);
})->with([
    'z ceny před slevou' => [DiscountBases::FROM_ORIGINAL, 595000],
    'z ceny, kterou má' => [DiscountBases::FROM_SENT, 535500],
]);

it('neodeslaná úprava se slevou má jinou cenu, než má zákazník: jiná sleva se zase ptá', function () {
    discountToolEdit($this, [['Pokládka vinylu', '20.000', 40000]]);
    ($this->discount)(10, DiscountBases::FROM_UNSENT);

    [$text, $error] = ($this->discount)(15);

    expect($error)->toBeTrue()
        ->and($text)->toContain('5 950 Kč')->toContain('6 800 Kč')
        ->and(discountToolRevision($this))->toBe([2, 720000, false]);
});

it('neodeslaná úprava za tutéž cenu není druhá cena: neptá se a úprava zůstane', function () {
    discountToolEdit($this, [['Pokládka s lištami', '20.000', 35000]]);

    [, $error] = ($this->discount)(10);

    expect($error)->toBeFalse()
        ->and(discountToolRevision($this))->toBe([2, 630000, false])
        ->and(array_column(Quotes::lines($this->company, $this->quote), 'name'))->toBe(['Pokládka s lištami', 'Sleva 10 %']);
});

it('odeslaná nabídka se slevou upravená větou a znovu odeslaná: sleva v ní zůstává poznat a Bára se zeptá', function (array $extra, array $amounts) {
    ($this->discount)(10);
    discountToolSend($this);
    // Úprava posílá položky s jejich cenami; slevu 10 % si nabídka drží a přepočítá.
    discountToolEdit($this, [['Pokládka vinylu', '20.000', 35000], ...$extra], 60);
    discountToolSend($this);

    [$text, $error] = ($this->discount)(15, text: 'Dej mu patnáct.');

    expect($error)->toBeTrue()
        ->and($text)->toBe(sprintf(DiscountSentences::WHICH, sprintf(DiscountSentences::BASES['original'], '15 %', $amounts[0], $amounts[1]).sprintf(DiscountSentences::BASES['sent'], '15 %', $amounts[2], $amounts[3])))
        ->and(discountToolRevision($this)[0])->toBe(3);
})->with([
    'jen delší platnost' => [[], ['7 000 Kč', '5 950 Kč', '6 300 Kč', '5 355 Kč']],
    'přidaná doprava' => [[['Doprava', '1.000', 50000]], ['7 500 Kč', '6 375 Kč', '6 750 Kč', '5 737,50 Kč']],
]);

it('prošlá nabídka: po doplnění platnosti jde sleva zapsat z kterékoli ceny', function (bool $discounted, ?string $from, int $payable) {
    if ($discounted) {
        ($this->discount)(10);
        discountToolSend($this);
    }
    $this->travel(31)->days();
    expect(($this->discount)(15, $from)[0])->toContain('Platnost nabídky už uplynula.');
    discountToolEdit($this, [['Pokládka vinylu', '20.000', $discounted ? 31500 : 35000]], 10);
    $until = Quotes::revision($this->company, $this->quote)->valid_until;

    [, $error] = ($this->discount)(15, $from);

    expect($error)->toBeFalse()
        ->and(discountToolRevision($this)[1])->toBe($payable)
        ->and(Quotes::revision($this->company, $this->quote)->valid_until)->toBe($until)
        ->and(discountToolCards($this))->toHaveCount(1);
})->with([
    'bez slevy' => [false, null, 595000],
    'se slevou, z ceny před ní' => [true, DiscountBases::FROM_ORIGINAL, 595000],
    'se slevou, z ceny, kterou má' => [true, DiscountBases::FROM_SENT, 535500],
]);

it('výběr jiné ceny, ve které přidaná položka není: Bára se dozví, co zmizelo', function () {
    ($this->discount)(10);
    discountToolSend($this);
    [$clean] = ($this->discount)(15, DiscountBases::FROM_ORIGINAL);
    discountToolEdit($this, [['Pokládka vinylu', '20.000', 29750], ['Doprava', '1.000', 50000]]);

    [$text, $error] = ($this->discount)(15, DiscountBases::FROM_SENT);

    expect($error)->toBeFalse()
        ->and(discountToolRevision($this))->toBe([3, 535500, false])
        ->and($text)->toContain('v nabídce nezůstaly: Doprava, 1 ')
        ->and($clean)->not->toContain('nezůstaly');
});

it('nabídku mezi čtením a zápisem změnil někdo jiný: nezapíše se nic', function () {
    $question = ($this->handoff)();
    $changed = false;
    // Hledání otázky na slevu je mezi čtením nabídky a zápisem verze.
    DB::listen(function (QueryExecuted $query) use (&$changed): void {
        if (! $changed && in_array('discount', $query->bindings, true) && str_contains($query->sql, 'topic_kind')) {
            $changed = true;
            DB::connection('pgsql_owner')->table('quotes')->where('id', $this->quote)->increment('version');
        }
    });

    [$text, $error] = ($this->discount)(10);

    expect($changed)->toBeTrue()
        ->and($error)->toBeTrue()
        ->and($text)->toStartWith(DiscountQuoteTool::NOT_WRITTEN)
        ->and(discountToolRevision($this))->toBe([1, 700000, true])
        ->and(discountToolCards($this))->toBeEmpty()
        ->and(Proposals::load($this->company, $question)->status)->toBe(ProposalStatus::Pending);
});

it('nabídku cizí firmy nevidí a nezmění', function () {
    $other = Companies::create('Svoboda');
    $foreign = Quotes::create($other, '777000222');
    BlindFake::knows($foreign, 'test chyby: id jiné firmy; nástroj ho má odmítnout');

    expect(($this->discount)(10, quote: $foreign))->toBe([DiscountQuoteTool::NO_QUOTE, true])
        ->and(Quotes::load($other, $foreign)->version)->toBe(1);
});

it('když sleva zapsat nejde, nezapíše se nic, otázka čeká dál a Bára dostane důvod', function (Closure $prepare, array $input, string $said) {
    $question = ($this->handoff)();
    $prepare($this);
    $before = discountToolRevision($this);

    $result = ($this->discount)(...$input);

    expect($result)->toBe([$said, true])
        ->and(discountToolRevision($this))->toBe($before)
        ->and(discountToolCards($this))->toBeEmpty()
        ->and(Proposals::load($this->company, $question)->status)->toBe(ProposalStatus::Pending);
})->with([
    'přijatá' => [fn (object $test) => Quotes::setState($test->company, $test->quote, Quote::ACCEPTED), ['percent' => 10], DraftQuoteTool::CLOSED],
    'neznámá nabídka' => [fn () => BlindFake::knows('0193a000-0000-7000-8000-000000000001', 'nabídka, která ve firmě není'), ['percent' => 10, 'quote' => '0193a000-0000-7000-8000-000000000001'], DiscountQuoteTool::NO_QUOTE],
    'nula procent' => [fn () => null, ['percent' => 0], SaidDiscount::NO_PERCENT],
    'záporné procento' => [fn () => null, ['percent' => -10], SaidDiscount::NO_PERCENT],
    'přes sto procent' => [fn () => null, ['percent' => 100.01], SaidDiscount::NO_PERCENT],
    'víc desetinných míst' => [fn () => null, ['percent' => 7.125], SaidDiscount::NO_PERCENT],
    'slova neřekl' => [fn () => null, ['percent' => 10, 'said' => 'Dej mu deset procent.'], HisWordsInTurn::NOT_HIS_WORDS],
    'prošlá platnost' => [fn (object $test) => $test->travel(31)->days(), ['percent' => 10], 'Sleva se do nabídky nezapsala, nabídku by nešlo poslat. Platnost nabídky už uplynula.'.DiscountQuoteTool::HINTS['quote_validity_lapsed']],
]);

it('obnovený tah řekne totéž a nic nezdvojí', function () {
    ($this->handoff)();
    [$first] = ($this->discount)(10);
    $turn = collect(Turns::all($this->company))->last();
    $record = CompanyContext::run($this->company->id, fn () => TurnRecord::query()->findOrFail($turn->id))->turn();

    $again = app(DiscountQuoteTool::class)->run(
        new ToolCall('call_discount', DiscountQuoteTool::NAME, json_encode(discountToolInput($this->quote, 10, 'Dej mu slevu.'), JSON_THROW_ON_ERROR)),
        new ToolRun($record, TurnKey::call($record->id, 1, 0), $this->scene->assistantFor()),
    );

    expect($again->isError)->toBeFalse()
        ->and(Str::startsWith($first, $again->text))->toBeTrue()
        ->and(discountToolRevision($this))->toBe([2, 630000, false])
        ->and(discountToolCards($this))->toHaveCount(1);
});
