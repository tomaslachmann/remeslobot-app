<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\FollowUp\AnswerRelay;
use App\Domain\Assistant\FollowUp\RunFollowUpTurn;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Tools\DiscountQuote\DiscountQuoteTool;
use App\Domain\Assistant\Tools\DraftQuote\DraftQuoteTool;
use App\Domain\Assistant\Tools\HisWords\HisWordsInTurn;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Proposals\Commands\SendQuote\SendQuoteCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\TurnKey;
use App\Domain\Quotes\Actions\CreateQuote;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Quotes\Quote;
use App\Support\Tenancy\CompanyContext;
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
use Tests\Support\CompanyActions;
use Tests\Support\Proposals;
use Tests\Support\Quotes;
use Tests\Support\Rooms;

/*
 * Sleva z nabídky řečená větou (`discount_quote`, story #47, #1819; zakladatel 25. 12. 2026: „Připravit novou verzi
 * a nabídnout k odeslání (Doporučeno)“) přes šev tahu s fake modelem. Že model nástroj zavolá, měří eval. Nabídka
 * z `Quotes::content()`: 20 m² po 350 Kč, 7 000 Kč, odeslaná.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | zákazník se na slevu ptal (předání i otázka textem), řemeslník řekne procento, i jiné než volby na kartě | nová verze, karta „Poslat nabídku?“ s podpisem, otázka vyřízená; navazující tah nevznikne a tah zákazníka ví, že odpověď čeká |
 * | nikdo se neptal | nová verze a karta |
 * | otázka jiného zákazníka, na jinou věc, na jinou nabídku nebo mladší než jeho věta | zůstane čekat |
 * | nad odeslanou verzí je neodeslaná | bez `from` se nezapíše nic a Bára dostane obě částky; jinak sleva ze zvolené verze a jediná čekající karta |
 * | nabídka ještě neodešla | sleva se zapíše do konceptu |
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
    $this->newQuote = function (bool $sent = true): string {
        $quote = (string) CompanyActions::run($this->company, new CreateQuote($this->scene->jobId, Quotes::content()))->data['quote_id'];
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
    return ['quote_id' => $quote, 'discount_percent' => $percent, 'said' => $said, 'from' => $from];
}

/** Textová otázka z tahu zákazníka v místnosti `$room` (jako z `ask_tradesman`). */
function discountToolQuestion(object $test, string $room, string $topic = 'discount'): string
{
    return Proposals::id(Proposals::send($test->company, Proposals::make('question', ['kind' => 'text', 'text' => 'Dáte slevu?', 'topic_kind' => $topic], $room, turnId: Turns::finished($test->company, AssistantMode::Customer, $room))));
}

/** @return Collection<int, Proposal> čekající karty k odeslání nabídky */
function discountToolCards(object $test): Collection
{
    return CompanyContext::run($test->company->id, fn () => Proposal::query()->where('payload->command->type', SendQuoteCommand::NAME)->where('status', ProposalStatus::Pending)->get()->toBase());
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
        ->and($text)->toStartWith(DiscountQuoteTool::READY)->toContain('„Poslat nabídku na 6 440 Kč')
        ->and(discountToolRevision($this))->toBe([2, 644000, false])
        ->and(array_column(Quotes::lines($this->company, $this->quote), 'unit_price'))->toBe([32200])
        ->and($send->requires_signature)->toBeTrue()
        ->and($send->subject_id)->toBe($this->scene->workerId)
        ->and($send->turn_id)->not->toBeNull()
        ->and($send->follows_id)->toBe($question)
        ->and($answered->status)->not->toBe(ProposalStatus::Pending)
        ->and($answered->answerWords())->toBe('Dej mu osm procent.')
        // Zpráva z odpovědi čeká na řemeslníka: vidí to tah zákazníka i ostatní, kdo by mu chtěli psát.
        ->and(CompanyContext::run($this->company->id, fn () => array_map(fn (array $waiting) => [$waiting['answer']->id, $waiting['card']->id], app(AnswerRelay::class)->waiting($this->company->id, $this->room))))->toBe([[$question, $send->id]]);
    Queue::assertNotPushed(RunFollowUpTurn::class);
})->with([
    'předání z odpovědi zákazníkovi' => [fn (object $test) => ($test->handoff)()],
    'otázka textem' => [fn (object $test) => discountToolQuestion($test, $test->room)],
]);

it('sleva řečená sama od sebe: nová verze a karta k odeslání', function () {
    [, $error] = ($this->discount)(7.5, text: 'Dej Novákovi sedm a půl procenta.');

    expect($error)->toBeFalse()
        ->and(discountToolRevision($this))->toBe([2, 647500, false])
        ->and(discountToolCards($this)->sole()->follows_id)->toBeNull();
});

it('otázka, na kterou sleva neodpovídá, čeká dál', function (Closure $ask) {
    $question = $ask($this);

    [, $error] = ($this->discount)(10);

    expect($error)->toBeFalse()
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

it('nad odeslanou verzí je neodeslaná: bez from nic, pak sleva ze zvolené verze a jediná čekající karta', function (string $from, int $payable) {
    ($this->discount)(10);
    $first = discountToolCards($this)->sole()->id;

    $unclear = ($this->discount)(15, text: 'Ne, radši patnáct.');
    $between = [discountToolRevision($this), discountToolCards($this)->sole()->id];
    [, $error] = ($this->discount)(15, $from, 'Ne, radši patnáct.');

    expect($unclear)->toBe([sprintf(DiscountQuoteTool::WHICH, '7 000 Kč', '6 300 Kč'), true])
        ->and($between)->toBe([[2, 630000, false], $first])
        ->and($error)->toBeFalse()
        ->and(discountToolRevision($this))->toBe([2, $payable, false])
        ->and(discountToolCards($this)->sole()->id)->not->toBe($first)
        ->and(Proposals::load($this->company, $first)->status)->toBe(ProposalStatus::Withdrawn);
})->with([
    'z verze, kterou zákazník má' => [DiscountQuoteTool::FROM_SENT, 595000],
    'z neodeslané' => [DiscountQuoteTool::FROM_UNSENT, 535500],
]);

it('nabídka ještě neodešla: sleva se zapíše do konceptu', function () {
    $this->quote = ($this->newQuote)(false);

    [, $error] = ($this->discount)(10);

    expect($error)->toBeFalse()
        ->and(discountToolRevision($this))->toBe([1, 630000, false])
        ->and(discountToolCards($this))->toHaveCount(1);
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
    'nula procent' => [fn () => null, ['percent' => 0], DiscountQuoteTool::NO_PERCENT],
    'přes sto procent' => [fn () => null, ['percent' => 100.01], DiscountQuoteTool::NO_PERCENT],
    'víc desetinných míst' => [fn () => null, ['percent' => 7.125], DiscountQuoteTool::NO_PERCENT],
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
