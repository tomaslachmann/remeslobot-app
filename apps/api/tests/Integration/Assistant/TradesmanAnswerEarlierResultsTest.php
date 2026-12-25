<?php

use App\Domain\Ai\Canonical\Codec;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Message;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\Text;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\CheckFacts;
use App\Domain\Assistant\ClaimChecks\Kinds\ConversationAnswer\ConversationAnswerCheck;
use App\Domain\Assistant\Context\ContextAnnotations;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Internal\TurnRestore;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Outgoing\Draft;
use App\Domain\Assistant\Outgoing\TradesmanAnswer\OwnMessages;
use App\Domain\Assistant\Outgoing\TradesmanAnswer\TradesmanAnswerChannel;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\ToolMemory\ToolMemory;
use App\Domain\Assistant\ToolMemory\ToolMemoryBlock;
use App\Domain\Assistant\ToolMemory\ToolMemoryErasure;
use App\Domain\Assistant\ToolMemory\ToolRecord;
use App\Domain\Assistant\Tools\AskTradesman\AskTradesmanTool;
use App\Domain\Assistant\Tools\Calculate\CalculateTool;
use App\Domain\Assistant\Tools\DraftHandoverProtocol\DraftHandoverProtocolTool;
use App\Domain\Assistant\Tools\DraftPaper\DraftPaperTool;
use App\Domain\Assistant\Tools\EnquiryBrief\Tradesman\UpdateJobBriefTool;
use App\Domain\Assistant\Tools\GetRecord\GetRecordTool;
use App\Domain\Assistant\Tools\ListRecords\ListRecordsTool;
use App\Domain\Assistant\Tools\Notebook\NotebookTool;
use App\Domain\Assistant\Tools\PersonContact\PersonContactTool;
use App\Domain\Assistant\Tools\ProposeInvoice\ProposeInvoiceTool;
use App\Domain\Assistant\Tools\Remember\RememberTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Company\Company;
use App\Domain\Conversation\Kinds\TextAssistant\TextAssistantKind;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Documents\Types\CreditNote\CreditNoteType;
use App\Domain\Drawer\Records\Invoices\InvoicesRecordKind;
use App\Domain\Drawer\Records\Jobs\JobsRecordKind;
use App\Domain\Drawer\Records\Memories\MemoriesRecordKind;
use App\Domain\Drawer\Records\PriceList\PriceListRecordKind;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Rules\Actions\EndRule;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Actions\RunStatement;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\RecordTools;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TimeTravel;
use Tests\Support\Assistant\ToolMemories;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WriteCustomerScene;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Jobs;
use Tests\Support\Memories;
use Tests\Support\Outbound;
use Tests\Support\PriceList;
use Tests\Support\Rules;

/*
 * Částka z dřívějšího tahu jako opora odpovědi řemeslníkovi (#1717; zakladatel 24. 12. 2026: „Ano, i z dřívějšího tahu
 * (Doporučeno)“, mění rozhodnutí z 1. 12. 2026). Živé přehrání #2311: cenu, kterou Bára přečetla z ceníku o tah dřív,
 * brala kontrola jako nedoloženou a řemeslník dostal „Tu částku ti teď s jistotou neřeknu…“. Kontrola teď dostane
 * `earlier_results`: výsledky z paměti nástrojů, které tah měl celé, nesou verzi záznamu a ten se od té doby nezměnil.
 * Ceník: Pokládka vinylu 350 Kč/m². Model se nevolá, fake; co kontrola rozhodne, skriptuje test, zkouší se podklady.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | ceník přečtený o tah dřív, cena se nezměnila; Bára cenu řekne bez nového čtení | kontrola má výpis v `earlier_results`, odpověď odejde |
 * | po čtení se cena položky změní (350 → 380 Kč) | výpis je v paměti dřívější stav, v `earlier_results` není; nález, Bára čte znovu |
 * | cena se změní až po začátku tahu (rozhovor nese výpis beze značky) | v `earlier_results` není: rozhoduje stav záznamu při kontrole |
 * | částka, kterou žádný nástroj nepřečetl a řemeslník neřekl | v podkladech není; po dvou nálezech dostane větu bez částky jako dřív |
 * | záznam paměti bez verze (nástroj neřekl, čeho se týká) | Bára ho v paměti má, `earlier_results` ne |
 * | tentýž záznam s verzí | v `earlier_results` je |
 * | chyba nástroje s verzí | v `earlier_results` není |
 * | výsledek s verzí delší než strop paměti (Bára má jen značku) | v `earlier_results` není |
 * | cena z ceníku o tah dřív, teď ve vlastní zprávě zákazníkovi, která kvůli nálezu čeká na kartě (#2311) | výpis je v `earlier_results`, zpráva zvlášť v `own_messages`, mezi výsledky ne |
 * | další tah po té zprávě (paměť nástrojů volání `write_customer` nese celé) | v `earlier_results` je dál jen výpis ceníku, `write_customer` ne; `own_messages` chybí |
 * | otázka řemeslníkovi, vlastní zpráva zákazníkovi, zápis do Zápisníku, text dokumentu a předávacího protokolu, `remember`, `update_job_brief` (znění Báry, `OwnWording`) s verzí | v `earlier_results` není |
 * | záznam jiné firmy nad rozhovorem téhož člověka | tah ho v paměti nemá a kontrola ho nedostane, ani s rozhovorem, který by ho nesl |
 * | výpis faktur se zůstatkem, pak platba na fakturu (událost jiného záznamu, `ChangesLinkedRecord`) | v `earlier_results` není |
 * | výpis pamětí se sazbou, pak oprava paměti | v `earlier_results` není |
 * | čtení zakázky nebo kontakt člověka s dohodou o sazbě, pak změna té dohody | v `earlier_results` není |
 * | výsledek `propose_invoice` s větou o vyfakturovaném, pak dobropis zakázky | v `earlier_results` není |
 *
 * Záznam jiné firmy, platba, oprava paměti, dohoda, dobropis a změna po začátku tahu se zkouší přímo nad podklady (`CheckFacts::earlierResults()`) s rozhovorem
 * složeným z bloku paměti; ostatní celým tahem.
 */

uses(CleanDatabase::class);

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

beforeEach(function () {
    PriceList::acceptSignatures();
    TradesmanTurns::install();
    TimeTravel::to($this, '2026-11-09 10:00');
    $this->scene = Appointments::scene();
    $this->item = PriceList::confirmedItem($this->scene->company);
    Turns::drainEvents();
});

/** První zpráva přečte ceník; do další ho přehraje paměť nástrojů. Další zprávy kontrolu skriptují samy. */
function earlierPriceListRead(mixed $test): void
{
    ToolMemories::say($test->scene, 'Kolik beru za vinyl?', Reply::withToolCall(ListRecordsTool::NAME, ['kind' => PriceListRecordKind::NAME], id: 'call_prices'));
    TradesmanTurns::scriptedChecks();
    TimeTravel::to($test, '2026-11-09 10:04');
}

/**
 * Dřívější tah rozhovoru řemeslníka firmy `$company` s jedním záznamem paměti `$tool` → `$result`; `$set` přepíše
 * sloupce záznamu (verze `about`, chyba).
 *
 * @param  array<string, mixed>  $set
 */
function earlierRecord(Company $company, string $workerId, string $tool, string $result, array $set = []): void
{
    $turn = ToolMemories::recordedTurn($company, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $workerId, null, $tool, $result);
    if ($set !== []) {
        CompanyContext::run($company->id, fn () => DB::connection(Connections::LOG)->table('assistant_tool_records')->where('turn_id', $turn)->update($set), Connections::LOG);
    }
}

/**
 * Tah rozhovoru řemeslníka scény, který začíná teď, a rozhovor s blokem paměti nástrojů, jak by ho tah dostal.
 *
 * @return array{AssistantTurn, Prompt}
 */
function earlierTurnNow(Appointments $scene): array
{
    $turn = new AssistantTurn((string) Str::uuid7(), $scene->company->id, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $scene->workerId, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());
    $block = CompanyContext::run($scene->company->id, fn (): ?ToolMemoryBlock => app(ToolMemory::class)->for($turn, app(TurnModes::class)->of(AssistantMode::Tradesman)));

    return [$turn, new Prompt(
        system: "Rozhovor.\n\n".$block?->text,
        messages: [Message::user('{}')],
        purpose: Prompt::PURPOSE_TURN,
        annotations: (new ContextAnnotations($block?->records ?? []))->encode(),
    )];
}

/** Verze záznamu, který se od zápisu nezměnil: agregát bez události v logu. */
function earlierVersion(): string
{
    return json_encode([(string) Str::uuid7() => 0], JSON_THROW_ON_ERROR);
}

/** @return list<array<string, mixed>> podklady kontrolních volání odpovědi řemeslníkovi */
function earlierSubjects(FakeModel $model): array
{
    $checks = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === ConversationAnswerCheck::NAME));

    return array_map(function (Prompt $check): array {
        $message = ReplyTurns::firstMessage($check);

        return json_decode(substr($message, (int) strpos($message, "\n") + 1), true, 32, JSON_THROW_ON_ERROR);
    }, $checks);
}

/** @return list<string> */
function earlierAnswers(Appointments $scene): array
{
    return array_values(array_map(fn (array $entry) => $entry[1]['text'], array_filter(TradesmanTurns::entries($scene), fn (array $entry) => $entry[0] === TextAssistantKind::NAME)));
}

it('cenu z ceníku přečteného o tah dřív Bára řekne bez nového čtení: kontrola má výpis mezi dřívějšími výsledky a odpověď odejde', function () {
    $sql = ['tool' => 0, 'answer' => 0];
    $phase = 'tool';
    DB::listen(static function () use (&$sql, &$phase): void {
        $boundary = $phase === 'tool'
            ? [\App\Domain\Assistant\Internal\ToolCalls::class, 'run']
            : [\App\Domain\Assistant\Modes\Tradesman\Answer\AnswerCheck::class, 'sent'];
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            if ([$frame['class'] ?? null, $frame['function']] === $boundary) {
                $sql[$phase]++;

                break;
            }
        }
    });
    earlierPriceListRead($this);
    $phase = 'answer';

    $model = TradesmanTurns::ask($this->scene, 'A kolik to dělá na metr?', [Reply::withText('Vinyl máš za 350 Kč na metr.'), ReplyTurns::checkPasses()]);
    fwrite(STDERR, "\nSQL ".json_encode($sql, JSON_THROW_ON_ERROR)."\n");
    expect(min($sql))->toBeGreaterThan(0);
    [$subject] = earlierSubjects($model);

    expect($model->remaining())->toBe(0)
        ->and(array_keys($subject))->toBe(['text', 'today', 'results', TradesmanAnswerChannel::EARLIER, 'tradesman_said', 'tradesman_earlier', 'standing_memory'])
        ->and($subject['results'])->toBe([])
        ->and($subject[TradesmanAnswerChannel::EARLIER])->toHaveCount(1)
        ->and(array_keys($subject[TradesmanAnswerChannel::EARLIER][0]))->toBe(['tool', 'input', 'result', 'at'])
        ->and($subject[TradesmanAnswerChannel::EARLIER][0]['tool'])->toBe(ListRecordsTool::NAME)
        ->and($subject[TradesmanAnswerChannel::EARLIER][0]['input'])->toBe(['kind' => PriceListRecordKind::NAME])
        ->and($subject[TradesmanAnswerChannel::EARLIER][0]['result'])->toContain('Pokládka vinylu')
        ->and(array_last(earlierAnswers($this->scene)))->toBe('Vinyl máš za 350 Kč na metr.');
});

it('cena z ceníku přečteného o tah dřív ve vlastní zprávě s nálezem: kontrola má výpis v earlier_results a zprávu zvlášť v own_messages, o tah později zpráva mezi podklady není', function () {
    WriteCustomerScene::install();
    Outbound::at('2026-11-09 09:30');
    WriteCustomerScene::introduced($this->scene, 'Karel Dvořák', '+420777555111');
    Turns::drainEvents();
    TimeTravel::to($this, '2026-11-09 10:00');
    earlierPriceListRead($this);
    $text = 'Pane Dvořáku, pokládka vinylu vyjde na 350 Kč za metr.';

    $writing = TradesmanTurns::ask($this->scene, 'Napiš Dvořákovi, kolik stojí metr vinylu.', [
        WriteCustomerScene::write($this->scene, ['name' => 'Karel Dvořák', 'text' => $text]),
        ReplyTurns::checkFinds('350 Kč'),
        Reply::withText('Zprávu pro pana Dvořáka mám připravenou, jen si nejsem jistá cenou 350 Kč za metr. Mám ji poslat?'),
        ReplyTurns::checkPasses(),
    ]);
    Turns::drainEvents();
    [$subject] = earlierSubjects($writing);

    TimeTravel::to($this, '2026-11-09 10:08');
    [$turn, $prompt] = earlierTurnNow($this->scene);
    $unchanged = CompanyContext::run($this->scene->company->id, fn (): array => array_map(fn (ToolRecord $record): string => $record->tool_name, app(ToolMemory::class)->unchangedIn($turn, $prompt)));
    $asking = TradesmanTurns::ask($this->scene, 'Kolik že za ten metr beru?', [Reply::withText('Vinyl máš za 350 Kč na metr.'), ReplyTurns::checkPasses()]);
    [$later] = earlierSubjects($asking);

    expect($writing->remaining())->toBe(0)
        ->and($subject['results'])->toBe([])
        ->and(array_column($subject[TradesmanAnswerChannel::EARLIER], 'tool'))->toBe([ListRecordsTool::NAME])
        ->and($subject[OwnMessages::KEY])->toBe([['text' => $text, 'to' => 'Karel Dvořák', 'state' => ProposalStatus::Pending->value]])
        // Paměť nástrojů zprávu nese celou a beze změny: mezi podklady ji nepustí jen značka vlastního znění.
        ->and($unchanged)->toBe([ListRecordsTool::NAME, WriteCustomerTool::NAME])
        ->and($asking->remaining())->toBe(0)
        ->and(array_column($later[TradesmanAnswerChannel::EARLIER], 'tool'))->toBe([ListRecordsTool::NAME])
        ->and($later)->not->toHaveKey(OwnMessages::KEY)
        ->and(array_last(earlierAnswers($this->scene)))->toBe('Vinyl máš za 350 Kč na metr.');
});

it('po změně ceny v ceníku dřívější výpis oporu nedává: kontrola ho nedostane, Bára po nálezu čte znovu', function () {
    earlierPriceListRead($this);
    expect(PriceList::changePrice($this->scene->company, $this->item, 38000)->ok())->toBeTrue();
    app(EventConsumers::class)->run();
    Turns::drainEvents();

    $model = TradesmanTurns::ask($this->scene, 'A kolik to dělá na metr?', [
        Reply::withText('Vinyl máš za 350 Kč na metr.'),
        ReplyTurns::checkFinds('350 Kč'),
        Reply::withToolCall(ListRecordsTool::NAME, ['kind' => PriceListRecordKind::NAME], id: 'call_again'),
        Reply::withText('Vinyl máš za 380 Kč na metr.'),
        ReplyTurns::checkPasses(),
    ]);
    $subjects = earlierSubjects($model);
    $turn = array_values(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN));
    $rebuke = array_last($turn[1]->messages)->content[0];

    expect($model->remaining())->toBe(0)
        ->and(ToolMemories::system($model))->toContain(ToolMemoryBlock::STALE)
        ->and($subjects[0])->not->toHaveKey(TradesmanAnswerChannel::EARLIER)
        ->and($subjects[0]['results'])->toBe([])
        ->and($rebuke)->toBeInstanceOf(Text::class)
        ->and($rebuke->text)->toContain('jehož záznam se od té doby změnil')->toContain('přečti si ji teď znovu')
        ->and($subjects[1])->not->toHaveKey(TradesmanAnswerChannel::EARLIER)
        ->and(array_column($subjects[1]['results'], 'tool'))->toBe([ListRecordsTool::NAME])
        ->and(array_last(earlierAnswers($this->scene)))->toBe('Vinyl máš za 380 Kč na metr.');
});

it('cena změněná až po začátku tahu: rozhovor nese výpis beze značky, ale mezi dřívějšími výsledky už není', function () {
    earlierPriceListRead($this);
    [$turn, $prompt] = earlierTurnNow($this->scene);
    $before = app(CheckFacts::class)->earlierResults($turn, $prompt);

    expect(PriceList::changePrice($this->scene->company, $this->item, 38000)->ok())->toBeTrue();
    app(EventConsumers::class)->run();
    Turns::drainEvents();

    expect($prompt->system)->toContain('Pokládka vinylu')->not->toContain(ToolMemoryBlock::STALE)
        ->and(array_column($before, 'tool'))->toBe([ListRecordsTool::NAME])
        ->and(app(CheckFacts::class)->earlierResults($turn, $prompt))->toBe([])
        ->and(earlierTurnNow($this->scene)[1]->system)->toContain(ToolMemoryBlock::STALE);
});

it('částka, kterou žádný nástroj nepřečetl a řemeslník neřekl, v podkladech není: po dvou nálezech dostane větu bez částky', function () {
    earlierPriceListRead($this);

    $model = TradesmanTurns::ask($this->scene, 'A lišty?', [
        Reply::withText('Lišty máš za 90 Kč na metr.'),
        ReplyTurns::checkFinds('90 Kč'),
        Reply::withText('Lišty děláš za 90 Kč.'),
        ReplyTurns::checkFinds('90 Kč'),
    ]);
    $subjects = earlierSubjects($model);
    $evidence = fn (array $subject): string => json_encode(array_diff_key($subject, ['text' => true]), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

    expect($model->remaining())->toBe(0)
        ->and($subjects)->toHaveCount(2)
        ->and($subjects[0][TradesmanAnswerChannel::EARLIER])->toHaveCount(1)
        ->and($evidence($subjects[0]))->not->toContain('90 Kč')
        ->and($evidence($subjects[1]))->not->toContain('90 Kč')
        ->and(array_last(earlierAnswers($this->scene)))->toContain('s jistotou neřekn')->not->toContain('90');
});

it('oporou je jen záznam paměti s verzí, který Bára měla celý a není chyba ani její vlastní znění (otázka, zpráva zákazníkovi, Zápisník, dokument, protokol, paměť, zápis poptávky)', function () {
    $company = $this->scene->company;
    $worker = $this->scene->workerId;
    earlierRecord($company, $worker, CalculateTool::NAME, 'Bez verze: 111 Kč');
    earlierRecord($company, $worker, CalculateTool::NAME, 'S verzí: 222 Kč', ['about' => earlierVersion()]);
    earlierRecord($company, $worker, CalculateTool::NAME, 'Chyba: 333 Kč', ['about' => earlierVersion(), 'is_error' => true]);
    earlierRecord($company, $worker, AskTradesmanTool::NAME, 'Otázka: 444 Kč', ['about' => earlierVersion()]);
    earlierRecord($company, $worker, NotebookTool::NAME, 'Zápisník: 666 Kč', ['about' => earlierVersion()]);
    earlierRecord($company, $worker, DraftPaperTool::NAME, 'Dokument: 777 Kč', ['about' => earlierVersion()]);
    earlierRecord($company, $worker, RememberTool::NAME, 'Paměť: 888 Kč', ['about' => earlierVersion()]);
    earlierRecord($company, $worker, UpdateJobBriefTool::NAME, 'Zápis: 999 Kč', ['about' => earlierVersion()]);
    earlierRecord($company, $worker, DraftHandoverProtocolTool::NAME, 'Protokol: 1 234 Kč', ['about' => earlierVersion()]);
    earlierRecord($company, $worker, WriteCustomerTool::NAME, 'Zpráva: 4 321 Kč', ['about' => earlierVersion()]);
    $limit = app(TurnModes::class)->of(AssistantMode::Tradesman)->toolMemory()->resultChars;
    earlierRecord($company, $worker, CalculateTool::NAME, 'Dlouhý: 555 Kč'.str_repeat('ř', $limit), ['about' => earlierVersion()]);
    TimeTravel::to($this, '2026-11-09 10:04');

    [$turn, $prompt] = earlierTurnNow($this->scene);
    $earlier = app(CheckFacts::class)->earlierResults($turn, $prompt);

    expect($prompt->system)->toContain('111 Kč')->toContain('222 Kč')->toContain('333 Kč')->toContain('444 Kč')->toContain('666 Kč')->toContain('777 Kč')->toContain('888 Kč')->toContain('999 Kč')->toContain('1 234 Kč')->toContain('4 321 Kč')->not->toContain('555 Kč')
        ->and(array_column($earlier, 'result'))->toBe(['S verzí: 222 Kč'])
        ->and(array_column($earlier, 'tool'))->toBe([CalculateTool::NAME])
        ->and($earlier[0]['input'])->toBe([]);
});

it('záznam paměti jiné firmy nad rozhovorem téhož člověka tah nedostane a kontrola ho mezi podklady nemá', function () {
    [$other] = RecordTools::otherCompany($this->scene);
    TimeTravel::to($this, '2026-11-09 10:00');
    earlierRecord($other->company, $this->scene->workerId, CalculateTool::NAME, 'Cizí firma: 999 Kč', ['about' => earlierVersion()]);
    earlierRecord($this->scene->company, $this->scene->workerId, CalculateTool::NAME, 'Naše firma: 222 Kč', ['about' => earlierVersion()]);
    TimeTravel::to($this, '2026-11-09 10:04');

    [$turn, $prompt] = earlierTurnNow($this->scene);
    [$theirTurn, $theirPrompt] = earlierTurnNow($other);

    expect($prompt->system)->toContain('222 Kč')->not->toContain('999 Kč')
        ->and(array_column(app(CheckFacts::class)->earlierResults($turn, $prompt), 'result'))->toBe(['Naše firma: 222 Kč'])
        // Ani s rozhovorem, který by cizí záznam nesl, ho tah naší firmy mezi podklady nedostane.
        ->and(array_column(app(CheckFacts::class)->earlierResults($turn, $theirPrompt), 'result'))->toBe([])
        ->and(array_column(app(CheckFacts::class)->earlierResults($theirTurn, $theirPrompt), 'result'))->toBe(['Cizí firma: 999 Kč']);
});

it('zůstatek faktury z výpisu o tah dřív po platbě oporu nedává: změnila ho událost platby, ne faktury', function () {
    $invoice = DocumentDrafts::create($this->scene->company, job: DocumentDrafts::job($this->scene->company));
    expect(CompanyActions::run($this->scene->company, new IssueDocumentContent($invoice, lumpSum: 237500))->ok())->toBeTrue();
    ToolMemories::say($this->scene, 'Kolik mi kdo dluží?', Reply::withToolCall(ListRecordsTool::NAME, ['kind' => InvoicesRecordKind::NAME], id: 'call_invoices'));
    TimeTravel::to($this, '2026-11-09 10:04');
    [$turn, $prompt] = earlierTurnNow($this->scene);
    $before = app(CheckFacts::class)->earlierResults($turn, $prompt);

    expect(CompanyActions::run($this->scene->company, new RecordManualPayment($invoice, 100000), actor: $this->scene->tradesman())->ok())->toBeTrue();

    expect(array_column($before, 'tool'))->toBe([ListRecordsTool::NAME])
        ->and($before[0]['result'])->toContain('2 375 Kč')
        ->and(app(CheckFacts::class)->earlierResults($turn, $prompt))->toBe([]);
});

it('sazba z výpisu pamětí o tah dřív po opravě paměti oporu nedává', function () {
    $memory = Memories::id(Memories::remember($this->scene->company, 'Hodinovka je 650 Kč.'));
    ToolMemories::say($this->scene, 'Co si pamatuješ?', Reply::withToolCall(ListRecordsTool::NAME, ['kind' => MemoriesRecordKind::NAME], id: 'call_memories'));
    TimeTravel::to($this, '2026-11-09 10:04');
    [$turn, $prompt] = earlierTurnNow($this->scene);
    $before = app(CheckFacts::class)->earlierResults($turn, $prompt);

    expect(Memories::remember($this->scene->company, 'Hodinovka je 700 Kč.', supersedes: $memory)->ok())->toBeTrue();

    expect(array_column($before, 'tool'))->toBe([ListRecordsTool::NAME])
        ->and($before[0]['result'])->toContain('650 Kč')
        ->and(app(CheckFacts::class)->earlierResults($turn, $prompt))->toBe([]);
});

it('sazba z dohody vložené ve čtení zakázky nebo v kontaktu o tah dřív po konci té dohody oporu nedává', function (string $tool) {
    $company = $this->scene->company;
    $job = DocumentDrafts::job($company);
    $customer = Jobs::load($company, $job)->customer_person_id;
    BlindFake::knows($job, 'zakázka z přípravy testu');
    BlindFake::knows($customer, 'zákazník zakázky z přípravy testu');
    $version = Rules::id(Rules::agree($company, 'free', 'person', $customer, 'Panu Novákovi účtuji 650 Kč na hodinu.'));
    $input = $tool === GetRecordTool::NAME ? ['address' => JobsRecordKind::NAME.'/'.$job] : ['name' => 'Jan Novák', 'person_id' => $customer];
    ToolMemories::say($this->scene, 'Co máme domluveného s Novákem?', Reply::withToolCall($tool, $input, id: 'call_read'));
    TimeTravel::to($this, '2026-11-09 10:04');
    [$turn, $prompt] = earlierTurnNow($this->scene);
    $before = app(CheckFacts::class)->earlierResults($turn, $prompt);

    expect(CompanyActions::run($company, new EndRule($version), actor: Rules::tradesman($company))->ok())->toBeTrue();

    expect(array_column($before, 'tool'))->toBe([$tool])
        ->and($before[0]['result'])->toContain('650 Kč')
        ->and(app(CheckFacts::class)->earlierResults($turn, $prompt))->toBe([]);
})->with([GetRecordTool::NAME, PersonContactTool::NAME]);

it('věta o vyfakturovaném z propose_invoice o tah dřív po dobropisu zakázky oporu nedává', function () {
    $company = $this->scene->company;
    // Příkazy karet si ověřovač podpisů berou při prvním použití registru: falešný je z přípravy testu, registr znovu.
    app()->forgetInstance(DeferredCommands::class);
    $job = DocumentDrafts::job($company);
    BlindFake::knows($job, 'zakázka z přípravy testu');
    $invoice = DocumentDrafts::create($company, job: $job);
    expect(CompanyActions::run($company, new IssueDocumentContent($invoice, lumpSum: 237500))->ok())->toBeTrue();
    CompanyActions::run($company, new RunStatement("update companies set registry_entry = 'Zapsáno v živnostenském rejstříku.' where id = ?", [$company->id]));
    $line = ['name' => 'Práce', 'quantity' => '1', 'unit' => 'lump_sum', 'unit_price' => 12000, 'price_list_item_id' => null, 'vat_code' => null];
    ToolMemories::say($this->scene, 'Vystav Novákovi další fakturu na dvanáct tisíc za práci.', Reply::withToolCall(ProposeInvoiceTool::NAME, ['invoice_id' => null, 'version' => null, 'job_id' => $job,
        'name' => null, 'person_id' => null, 'quote_id' => null, 'without_job' => false, 'lines' => [$line], 'due_days' => null, 'payment_method' => null, 'bank_account_id' => null], id: 'call_invoice'));
    TimeTravel::to($this, '2026-11-09 10:04');
    [$turn, $prompt] = earlierTurnNow($this->scene);
    $before = app(CheckFacts::class)->earlierResults($turn, $prompt);

    expect(CompanyActions::run($company, new IssueDocumentContent(DocumentDrafts::create($company, CreditNoteType::NAME, $job, $invoice), lumpSum: 50000))->ok())->toBeTrue();

    expect(array_column($before, 'tool'))->toBe([ProposeInvoiceTool::NAME])
        ->and($before[0]['result'])->toContain('je už vyfakturováno')
        ->and(app(CheckFacts::class)->earlierResults($turn, $prompt))->toBe([]);
});

it('bez bloku se nekontroluje, u starého uloženého tahu bez anotací se kontroluje bez dřívější opory', function () {
    TradesmanTurns::scriptedChecks();
    $model = TradesmanTurns::ask($this->scene, 'Ahoj', [Reply::withText('Ahoj.')]);
    $turn = Turns::first($this->scene->company);
    $channel = app(TradesmanAnswerChannel::class);
    $draft = new Draft('Ahoj.', 'Ahoj.');

    expect(earlierSubjects($model))->toBe([])
        ->and($channel->checks($turn, $draft))->toBeFalse();

    $last = app(TurnJournal::class)->steps($turn)->lastReply();
    $legacy = new Prompt('Původní rozhovor.', [Message::user('{}')], Prompt::PURPOSE_TURN);
    DB::connection(Connections::OWNER)->table('model_calls')->where('id', $last->model_call_id)->update(['request' => Codec::toCanonical($legacy)]);
    $restored = app(TurnRestore::class)->prompt($turn);

    expect($restored?->system)->toBe($legacy->system)
        ->and($channel->checks($turn, $draft))->toBeTrue()
        ->and(app(CheckFacts::class)->earlierResults($turn, $restored))->toBe([]);
});

it('samotná značka kontrolu spustí, částku ale nedoloží', function () {
    $limit = app(TurnModes::class)->of(AssistantMode::Tradesman)->toolMemory()->resultChars;
    earlierRecord($this->scene->company, $this->scene->workerId, CalculateTool::NAME, '555 Kč'.str_repeat('ř', $limit), ['about' => earlierVersion()]);
    TimeTravel::to($this, '2026-11-09 10:04');
    TradesmanTurns::scriptedChecks();
    $model = TradesmanTurns::ask($this->scene, 'Kolik to bylo?', [Reply::withText('Zatím nevím.'), ReplyTurns::checkPasses()]);

    expect(ToolMemories::system($model))->toContain(ToolMemoryBlock::MARKER)->not->toContain('555 Kč')
        ->and(earlierSubjects($model))->toHaveCount(1)
        ->and(earlierSubjects($model)[0])->not->toHaveKey(TradesmanAnswerChannel::EARLIER);
});

it('opora přežije změnu textového formátu a obnovu, nepřežije výmaz ani přepsání týmž výsledkem', function (bool $erase) {
    earlierPriceListRead($this);
    [$turn, $prompt] = earlierTurnNow($this->scene);
    $reformatted = new Prompt('Jiný formát.', $prompt->messages, $prompt->purpose, annotations: ContextAnnotations::from($prompt)->encode());
    $restored = Codec::promptFromCanonical(Codec::toCanonical($reformatted));
    $facts = app(CheckFacts::class);
    $before = $facts->earlierResults($turn, $prompt);
    expect($before)->toHaveCount(1)->and($facts->earlierResults($turn, $restored))->toBe($before);

    if ($erase) {
        app(ToolMemoryErasure::class)->company($turn->companyId);
    } else {
        $company = $this->scene->company;
        [$record] = ToolMemories::records($company);
        $source = Turns::first($company);
        $mode = app(TurnModes::class)->of($source->mode);
        $call = new ToolCall('call_prices', $record->tool_name, json_encode($record->input, JSON_THROW_ON_ERROR));
        $result = (new ToolOutcome($record->result))->touching(new RecordAddress(PriceListRecordKind::NAME, $this->item));
        app(ToolMemory::class)->record($source, $mode, $record->reply_seq, $record->tool_index, $call, $result);

        $records = ToolMemories::records($company);
        expect($records)->toHaveCount(1)
            ->and($records[0]->id)->not->toBe($record->id)
            ->and($records[0]->result)->toBe($record->result);
        [$next, $fresh] = earlierTurnNow($this->scene);
        expect($facts->earlierResults($next, $fresh))->toHaveCount(1);
    }

    expect($facts->earlierResults($turn, $restored))->toBe([]);
})->with(['zapomeň' => true, 'obnovené volání' => false]);
