<?php

use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Text;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\Kinds\ConversationAnswer\ConversationAnswerCheck;
use App\Domain\Assistant\Internal\TurnRestore;
use App\Domain\Assistant\Outgoing\Draft;
use App\Domain\Assistant\Outgoing\TradesmanAnswer\TradesmanAnswerChannel;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\ToolMemory\ToolMemoryErasure;
use App\Domain\Assistant\Tools\ListRecords\ListRecordsTool;
use App\Domain\Assistant\Tools\Notebook\NotebookTool;
use App\Domain\Assistant\Tools\RecordPayment\RecordPaymentTool;
use App\Domain\Assistant\Tools\Remember\RememberTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Conversation\Kinds\TextAssistant\TextAssistantKind;
use App\Domain\Memories\Actions\RememberMemory;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\RecordTools;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Conversation\RecordingStream;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Drawer\SummedRecordKind;
use Tests\Support\Memories;
use Tests\Support\Proposals;
use Tests\TestCase;

/*
 * Částky v odpovědi řemeslníkovi z paměti nástrojů (#1717, zakladatel 1. 12. 2026: „Kód hlídá i částky z paměti
 * (Doporučeno)“): částka musí mít oporu ve výsledku nástroje, nebo ji řekl řemeslník. Od 24. 12. 2026 ji doloží
 * i výsledek z dřívějšího tahu, jehož záznam se nezměnil ({@see TradesmanAnswerEarlierResultsTest}). První zpráva
 * přečte výpis dlužníků (`list_records`), ten se do druhé zprávy přehraje pamětí nástrojů; kontrola proto ve druhé
 * zprávě běží, i když tah nesčítal.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „Kolik mi ještě dluží?“, Bára výpis přečte znovu a řekne částku z něj | odejde po kontrole; ta má výsledek z tohoto tahu i nezměněný výpis z dřívějšího |
 * | Bára řekne částku z výsledku nástroje v tomto tahu | odejde jako dnes |
 * | Bára zopakuje částku, kterou řemeslník právě řekl | odejde; kontrola má jeho slova |
 * | Bára použije částku, kterou řemeslník řekl o pár zpráv dřív | odejde; kontrola má jeho dřívější slova, ne odpovědi Báry |
 * | Bára řekne částku ze své stálé paměti (sazba) | odejde; kontrola má stálou paměť |
 * | paměť nástrojů tah dostal, ale v tahu ji smazal | kontrola běží podle toho, co tah dostal |
 * | řemeslník dřív odpověděl na kartu Báry | kontrola má jen jeho text a čas, znění karty (psala ho Bára) ne |
 * | řemeslník dřív ťukl možnost s částkou | kontrola má ťuknutou možnost mezi jeho dřívějšími slovy |
 * | Bára si v tahu zapíše částku přes `remember` (`OwnWording`) | volání kontrola mezi výsledky nedostane (jeho vstup nese znění Báry); nález vrátí |
 * | Bára si v tahu zapíše částku do Zápisníku (`OwnWording`) | výsledek zápisu kontrola mezi výsledky nedostane; nález vrátí |
 * | částka jen ve výsledku návrhového nástroje tohoto tahu (text karty) | oporu má, odpověď odejde |
 * | rozhovor tahu nejde obnovit | kontrola běží i bez paměti a součtu (raději navíc než bez ní) |
 * | Bára dopočítá částku z paměti a řekne ji | kód odpověď vrátí s radou přečíst stav znovu, Bára si stav přečte |
 * | tah bez paměti, bez součtu i bez čtení záznamu s penězi | kontrola neběží, odpověď jde proudem ({@see ConversationTotalsTest}, {@see MeasuredReadsTest}) |
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

/** Scéna s dlužníky a první zpráva, která přečte výpis: do druhé zprávy ho přehraje paměť nástrojů. */
function amountsScene(TestCase $test): Appointments
{
    ['scene' => $scene] = RecordTools::scene();
    SummedRecordKind::register(['Adam Novák' => 'payer-net', 'Bedřich Novák' => 'cash']);
    app()->forgetInstance(TurnTools::class);
    TradesmanTurns::install();
    TradesmanTurns::scriptedChecks();
    TimeTravel::to($test, '2026-09-01 10:00');

    // Výpis druhu, který se sčítá, nese peníze: už první odpověď jde přes kontrolu (#850).
    $first = TradesmanTurns::ask($scene, 'Kdo mi dluží?', [amountsList('call_first'), Reply::withText('Dluží ti Adam a Bedřich.'), ReplyTurns::checkPasses()]);
    expect(ReplyTurns::checkCalls($first, ConversationAnswerCheck::NAME))->toHaveCount(1);
    Turns::drainEvents();
    // Paměť přehrává jen dřívější tahy: druhá zpráva přijde o pár minut později.
    TimeTravel::to($test, '2026-09-01 10:04');

    return $scene;
}

function amountsList(string $id): Reply
{
    return Reply::withToolCall(ListRecordsTool::NAME, ['kind' => SummedRecordKind::NAME], id: $id);
}

/** @return array<string, mixed> */
function amountsSubject(Prompt $check): array
{
    $message = ReplyTurns::firstMessage($check);

    return json_decode(substr($message, (int) strpos($message, "\n") + 1), true, 16, JSON_THROW_ON_ERROR);
}

/** @return list<array{text: string, at: mixed}> */
function amountsEarlierWords(Prompt $check): array
{
    $earlier = amountsSubject($check)['tradesman_earlier'];
    foreach ($earlier as $said) {
        expect(array_keys($said))->toEqualCanonicalizing(['text', 'at']);
    }

    return $earlier;
}

/** @return list<string> */
function amountsAnswers(Appointments $scene): array
{
    return array_values(array_map(fn (array $entry) => $entry[1]['text'], array_filter(TradesmanTurns::entries($scene), fn (array $entry) => $entry[0] === TextAssistantKind::NAME)));
}

it('výpis v paměti: Bára ho přečte znovu, řekne částku z něj a kontrola má výsledek z tohoto tahu i nezměněný výpis z dřívějšího', function () {
    $scene = amountsScene($this);
    $model = TradesmanTurns::ask($scene, 'Kolik mi ještě dluží?', [amountsList('call_again'), Reply::withText('Adam ti dluží 12 100 Kč.'), ReplyTurns::checkPasses()]);

    [$check] = ReplyTurns::checkCalls($model, ConversationAnswerCheck::NAME);
    $subject = amountsSubject($check);

    expect($model->remaining())->toBe(0)
        ->and(array_keys($subject))->toEqualCanonicalizing(['text', 'today', 'results', TradesmanAnswerChannel::EARLIER, 'tradesman_said', 'tradesman_earlier', 'standing_memory'])
        ->and(array_column($subject['results'], 'tool'))->toBe([ListRecordsTool::NAME])
        ->and(array_column($subject[TradesmanAnswerChannel::EARLIER], 'tool'))->toBe([ListRecordsTool::NAME])
        ->and($subject['results'][0]['result'])->toContain('Adam Novák')
        ->and(amountsAnswers($scene))->toBe(['Dluží ti Adam a Bedřich.', 'Adam ti dluží 12 100 Kč.']);
});

it('částka z výsledku nástroje v tomto tahu odejde: mezi výsledky tahu je jen jeho volání, výpis z dřívější zprávy je zvlášť', function () {
    $scene = amountsScene($this);
    $model = TradesmanTurns::ask($scene, 'A kolik dluží Bedřich?', [amountsList('call_now'), Reply::withText('Bedřich ti dluží 3 000 Kč.'), ReplyTurns::checkPasses()]);

    $subject = amountsSubject(ReplyTurns::checkCalls($model, ConversationAnswerCheck::NAME)[0]);

    expect($subject['results'])->toHaveCount(1)
        ->and($subject[TradesmanAnswerChannel::EARLIER])->toHaveCount(1)
        ->and(amountsAnswers($scene)[1])->toBe('Bedřich ti dluží 3 000 Kč.');
});

it('částku, kterou řemeslník právě řekl, Bára zopakuje: kontrola dostane jeho slova a odpověď odejde', function () {
    $scene = amountsScene($this);
    $model = TradesmanTurns::ask($scene, 'Adam mi dneska poslal 5 000 Kč.', [Reply::withText('Super, Adam ti poslal 5 000 Kč.'), ReplyTurns::checkPasses()]);

    $subject = amountsSubject(ReplyTurns::checkCalls($model, ConversationAnswerCheck::NAME)[0]);

    expect(json_encode($subject['tradesman_said'], JSON_UNESCAPED_UNICODE))->toContain('Adam mi dneska poslal 5 000 Kč.')
        ->and($subject['results'])->toBe([])
        ->and(amountsAnswers($scene)[1])->toBe('Super, Adam ti poslal 5 000 Kč.');
});

it('částka dopočítaná z paměti neodejde: Bára dostane radu přečíst stav znovu, přečte ho a opravená odpověď odejde', function () {
    $scene = amountsScene($this);
    $model = TradesmanTurns::ask($scene, 'Kolik mi ještě dluží?', [
        Reply::withText('Celkem ti dluží 15 100 Kč.'),
        ReplyTurns::checkFinds('15 100 Kč'),
        amountsList('call_reread'),
        Reply::withText('Adam ti dluží 12 100 Kč a Bedřich 3 000 Kč.'),
        ReplyTurns::checkPasses(),
    ]);

    $turn = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN));
    $rebuke = array_last($turn[1]->messages)->content[0];
    $checks = ReplyTurns::checkCalls($model, ConversationAnswerCheck::NAME);

    expect($model->remaining())->toBe(0)
        ->and($rebuke)->toBeInstanceOf(Text::class)
        ->and($rebuke->text)->toContain('15 100 Kč')->toContain('přečti si ji teď znovu')
        ->and($rebuke->text)->toContain('ve slovech řemeslníka, ve znění karet, o kterých v rozhovoru víš, ani ve tvé stálé paměti')
        ->and(amountsSubject($checks[0])['results'])->toBe([])
        ->and(array_column(amountsSubject($checks[1])['results'], 'tool'))->toBe([ListRecordsTool::NAME])
        ->and(amountsAnswers($scene))->toBe(['Dluží ti Adam a Bedřich.', 'Adam ti dluží 12 100 Kč a Bedřich 3 000 Kč.'])
        ->and(RecordingStream::streamedText())->toContain('Celkem ti dluží 15 100 Kč.');
});

it('částka bez opory k řemeslníkovi nedojde, ani když by ji opakování kontroly nenašlo (#2381)', function () {
    $scene = amountsScene($this);
    $model = TradesmanTurns::ask($scene, 'Kolik mi ještě dluží?', [
        Reply::withText('Celkem ti dluží 15 100 Kč.'),
        ReplyTurns::checkFinds('15 100 Kč'),
        ReplyTurns::repeatWouldPass(Reply::withText('Podívám se na to.')),
        ReplyTurns::checkPasses(),
    ]);

    expect(amountsAnswers($scene))->toBe(['Dluží ti Adam a Bedřich.', 'Podívám se na to.'])
        ->and($model->remaining())->toBe(0);
});

it('částku, kterou řemeslník řekl o pár zpráv dřív, Bára použije: kontrola má jeho dřívější slova bez odpovědí Báry', function () {
    $scene = amountsScene($this);
    TradesmanTurns::ask($scene, 'Adamovi bych nabídl slevu, ať zaplatí 12 000 Kč.', [Reply::withText('Dobře, rozmysli si to.'), ReplyTurns::checkPasses()]);
    Turns::drainEvents();
    TimeTravel::to($this, '2026-09-01 10:08');
    $model = TradesmanTurns::ask($scene, 'Tak mu to navrhni.', [Reply::withText('Navrhnu Adamovi 12 000 Kč.'), ReplyTurns::checkPasses()]);

    $earlier = amountsEarlierWords(ReplyTurns::checkCalls($model, ConversationAnswerCheck::NAME)[0]);

    expect(json_encode($earlier, JSON_UNESCAPED_UNICODE))->toContain('ať zaplatí 12 000 Kč.')->not->toContain('rozmysli si to')
        ->and(amountsAnswers($scene)[2])->toBe('Navrhnu Adamovi 12 000 Kč.');
});

it('částku ze stálé paměti Bára řekne v tahu s pamětí nástrojů: kontrola má stálou paměť a odpověď odejde', function () {
    $scene = amountsScene($this);
    CompanyActions::run($scene->company, new RememberMemory('none', null, 'fact', 'Hodinová sazba je 650 Kč.', 'said'), actor: Memories::tradesman($scene->company));
    $model = TradesmanTurns::ask($scene, 'Kolik si beru za hodinu?', [Reply::withText('Za hodinu si bereš 650 Kč.'), ReplyTurns::checkPasses()]);

    $subject = amountsSubject(ReplyTurns::checkCalls($model, ConversationAnswerCheck::NAME)[0]);

    expect($subject['standing_memory'])->toContain('Hodinová sazba je 650 Kč.')
        ->and($subject['results'])->toBe([])
        ->and(amountsAnswers($scene)[1])->toBe('Za hodinu si bereš 650 Kč.');
});

it('paměť nástrojů smazaná v průběhu tahu kontrolu nevypne: rozhoduje blok, který tah dostal', function () {
    $scene = amountsScene($this);
    $model = TradesmanTurns::ask($scene, 'Kolik mi ještě dluží?', [function () use ($scene): Reply {
        app(ToolMemoryErasure::class)->company($scene->company->id);

        return Reply::withText('Celkem ti dluží 15 100 Kč.');
    }, ReplyTurns::checkPasses()]);

    expect(ReplyTurns::checkCalls($model, ConversationAnswerCheck::NAME))->toHaveCount(1)
        ->and($model->remaining())->toBe(0);
});

it('na kartu, kterou řemeslník dřív odpověděl, se kontrola nespolehne: dostane jen jeho text a čas, znění karty ne', function () {
    Queue::fake();
    $scene = amountsScene($this);
    $card = Proposals::id(Proposals::raise($scene->company, 'question', ['kind' => 'text', 'text' => 'Nabídnu Adamovi splátku 4 500 Kč?', 'options' => ['Jo', 'Ne']], $scene->workerId, subjectType: 'conversation'));
    Turns::drainEvents();
    Proposals::answer($scene->company, $scene->workerId, $card, ['option' => 'Jo']);
    Turns::drainEvents();
    TradesmanTurns::ask($scene, 'A co dál?', [Reply::withText('Nic dalšího.'), ReplyTurns::checkPasses()]);
    Turns::drainEvents();
    TimeTravel::to($this, '2026-09-01 10:08');
    $model = TradesmanTurns::ask($scene, 'Kolik mu tedy nabídneš?', [Reply::withText('Nabídnu mu 4 500 Kč.'), ReplyTurns::checkFinds('4 500 Kč'), Reply::withText('Částku si radši ověřím.'), ReplyTurns::checkPasses()]);

    $earlier = amountsEarlierWords(ReplyTurns::checkCalls($model, ConversationAnswerCheck::NAME)[0]);

    expect(array_column($earlier, 'text'))->toContain('Jo')
        ->and(json_encode($earlier, JSON_UNESCAPED_UNICODE))->not->toContain('4 500');
});

it('částku z možnosti, kterou řemeslník dřív ťukl, Bára použije: kontrola ji má mezi jeho dřívějšími slovy (#1828)', function () {
    Queue::fake();
    $scene = amountsScene($this);
    $card = Proposals::id(Proposals::raise($scene->company, 'question', ['kind' => 'text', 'text' => 'Co s Adamem?', 'options' => ['Dát slevu 500 Kč', 'Nic']], $scene->workerId, subjectType: 'conversation'));
    Turns::drainEvents();
    Proposals::answer($scene->company, $scene->workerId, $card, ['option' => 'Dát slevu 500 Kč']);
    Turns::drainEvents();
    TradesmanTurns::ask($scene, 'A co dál?', [Reply::withText('Nic dalšího.'), ReplyTurns::checkPasses()]);
    Turns::drainEvents();
    TimeTravel::to($this, '2026-09-01 10:08');
    $model = TradesmanTurns::ask($scene, 'Kolik mu tedy slevíme?', [Reply::withText('Slevíme mu 500 Kč.'), ReplyTurns::checkPasses()]);

    $earlier = amountsEarlierWords(ReplyTurns::checkCalls($model, ConversationAnswerCheck::NAME)[0]);

    expect(array_column($earlier, 'text'))->toContain('Dát slevu 500 Kč')
        ->and(amountsAnswers($scene))->toContain('Slevíme mu 500 Kč.');
});

it('částka, kterou si Bára v tahu sama zapíše přes remember: volání kontrola mezi výsledky nedostane, pokyn dál říká, že vlastní zápis oporu nedává, a nález odpověď vrátí', function () {
    $scene = amountsScene($this);
    $model = TradesmanTurns::ask($scene, 'Kolik si beru za hodinu?', [
        Reply::withToolCall(RememberTool::NAME, ['subject' => 'none', 'kind' => 'fact', 'text' => 'Hodinová sazba je 900 Kč.', 'affects_customer_or_money' => false, 'about_money' => false], id: 'call_remember'),
        Reply::withText('Za hodinu si bereš 900 Kč.'),
        ReplyTurns::checkFinds('900 Kč'),
        Reply::withText('Sazbu u sebe nemám, řekni mi ji.'),
        ReplyTurns::checkPasses(),
    ]);

    [$check] = ReplyTurns::checkCalls($model, ConversationAnswerCheck::NAME);
    $subject = amountsSubject($check);

    expect($subject['results'])->toBe([])
        ->and($subject['standing_memory'])->not->toContain('900 Kč')
        ->and(ReplyTurns::checkInstructions($check))->toContain('Text, který si parťák v tomhle tahu sám uložil do paměti, oporu nemá')
        ->and($model->remaining())->toBe(0)
        ->and(amountsAnswers($scene)[1])->toBe('Sazbu u sebe nemám, řekni mi ji.');
});

it('částka, kterou si Bára v tahu sama zapíše do Zápisníku: výsledek zápisu kontrola mezi výsledky nedostane a nález odpověď vrátí', function () {
    $scene = amountsScene($this);
    $model = TradesmanTurns::ask($scene, 'Zapiš si, že mi Novák dluží.', [
        Reply::withToolCall(NotebookTool::NAME, ['entry_id' => null, 'list' => 'Dluhy', 'text' => 'Novák dluží 900 Kč', 'quantity' => null, 'unit' => null, 'job_id' => null, 'from_quote' => false, 'state' => 'open'], id: 'call_note'),
        Reply::withText('Zapsáno, Novák ti dluží 900 Kč.'),
        ReplyTurns::checkFinds('900 Kč'),
        Reply::withText('Zapsala jsem to do seznamu Dluhy.'),
        ReplyTurns::checkPasses(),
    ]);

    [$check] = ReplyTurns::checkCalls($model, ConversationAnswerCheck::NAME);
    $subject = amountsSubject($check);

    expect($subject['results'])->toBe([])
        ->and(json_encode(array_diff_key($subject, ['text' => true]), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))->not->toContain('900 Kč')
        ->and($model->remaining())->toBe(0)
        ->and(amountsAnswers($scene)[1])->toBe('Zapsala jsem to do seznamu Dluhy.');
});

it('částka jen ve výsledku návrhového nástroje tohoto tahu (text karty platby) má oporu: kontrola ji dostane v results a odpověď odejde', function () {
    TimeTravel::to($this, '2026-11-23 10:00');
    TradesmanTurns::install();
    TradesmanTurns::scriptedChecks();
    $scene = Appointments::scene();
    $job = DocumentDrafts::job($scene->company);
    BlindFake::knows($job, 'zakázka z přípravy testu; Bára ji má z hledání, test ten krok vynechává');
    $invoice = DocumentDrafts::create($scene->company, job: $job);
    expect(CompanyActions::run($scene->company, new IssueDocumentContent($invoice, lumpSum: 237500))->ok())->toBeTrue();
    $pay = fn (string $id, int $amount, bool $another) => Reply::withToolCall(RecordPaymentTool::NAME, ['job_id' => $job, 'document_number' => null, 'amount' => $amount, 'another_instalment' => $another], id: $id);
    TradesmanTurns::ask($scene, 'Horák mi dal tisícovku.', [$pay('call_first', 1000, false), Reply::withText('Platbu máš ke schválení.')]);
    Turns::drainEvents();
    TimeTravel::to($this, '2026-11-23 10:04');

    $model = TradesmanTurns::ask($scene, 'A ještě pětistovku.', [$pay('call_second', 500, true), Reply::withText('Platbu máš ke schválení, zbude zaplatit 1 875 Kč.'), ReplyTurns::checkPasses()]);

    $results = amountsSubject(ReplyTurns::checkCalls($model, ConversationAnswerCheck::NAME)[0])['results'];

    expect(array_column($results, 'tool'))->toBe([RecordPaymentTool::NAME])
        ->and($results[0]['result'])->toContain('Zbude zaplatit')
        ->and($model->remaining())->toBe(0)
        ->and(amountsAnswers($scene)[1])->toBe('Platbu máš ke schválení, zbude zaplatit 1 875 Kč.');
});

it('rozhovor tahu, který nejde obnovit, kontrolu spustí i bez paměti nástrojů a součtu', function () {
    ['scene' => $scene] = RecordTools::scene();
    // Tah bez uloženého kroku: obnovit není co, stejně jako u záznamu, který kodek nepřečte.
    $turn = new AssistantTurn((string) Str::uuid7(), $scene->company->id, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $scene->workerId, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());

    expect(app(TurnRestore::class)->turn($turn)->prompt())->toBeNull()
        ->and(app(TradesmanAnswerChannel::class)->checks(app(TurnRestore::class)->turn($turn), new Draft('Dlužíš 500 Kč.', 'Dlužíš 500 Kč.')))->toBeTrue();
});
