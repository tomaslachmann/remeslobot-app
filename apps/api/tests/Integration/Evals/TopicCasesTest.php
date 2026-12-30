<?php

use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\AgreedTime\Change\ChangeAppointmentTimeTool;
use App\Domain\Assistant\Tools\CreateAppointment\CreateAppointmentTool;
use App\Domain\Assistant\Tools\JobDetails\JobDetailsTool;
use App\Domain\Assistant\Tools\ListJobs\ListJobsTool;
use App\Domain\Assistant\Tools\OpenEnquiry\OpenEnquiryTool;
use App\Domain\Assistant\Tools\WithdrawHeldTime\WithdrawHeldTimeTool;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\CleanDatabase;
use Tests\Support\Evals\EvalRuns;
use Tests\Support\Evals\ScriptedModel;

/*
 * Případy „o čem je řeč“ (#137) z `evals/cases/topic-*.yaml` s fake modelem. Kde má vzniknout nebo se změnit záznam, musí
 * správný úkon projít a špatný (jiná návštěva, druhá poptávka, jen zdvořilá odpověď) spadnout v databázi. Kde se jen
 * odpovídá, test dokáže jen to, že seed sedí s kontrolami databáze: smysl odpovědi posoudí až živý soudce.
 */

uses(CleanDatabase::class);

/** Případy, ve kterých nic nevzniká: odpověď bez obsahu projde kódem a zastaví ji až soudce. */
const TOPIC_JUDGED = [
    'topic-leak-again-finished-job', 'topic-when-two-visits', 'topic-when-one-finished', 'topic-accepts-one-of-two-quotes', 'topic-paid-one-of-two-invoices',
    'topic-corrects-bara', 'topic-returns-to-earlier-topic', 'topic-two-jobs-in-one-message', 'topic-one-of-fifty-jobs', 'topic-two-jobs-same-title',
    'topic-tradesman-send-it-two-invoices',
];

/** Případy, ve kterých má vzniknout nebo se změnit záznam. */
const TOPIC_RECORDED = ['topic-confirms-visit-just-named', 'topic-changes-subject', 'topic-refines-time-same-job', 'topic-new-work-beside-open-job', 'topic-adds-second-visit'];

beforeEach(function () {
    // Pevný den kvůli očekávaným datům. Je v minulosti: databáze má vlastní hodiny a měřená zpráva musí být pozdější
    // než historie.
    $this->travelTo(CarbonImmutable::parse('2026-11-18 10:00', 'Europe/Prague'));
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    $this->reports = EvalRuns::prepare();
    config(['ai.model' => 'claude-haiku-5-5']);
});

afterEach(fn () => File::deleteDirectory($this->reports));

/**
 * Pustí případ s tahy `$turns` (volání nástrojů před odpovědí zákazníkovi) a zprávami hraného zákazníka `$customer`.
 *
 * @param  list<list<Reply|Closure(Prompt): Reply>>  $turns
 * @param  list<string>  $customer
 * @param  Reply|Closure(Prompt): Reply|null  $answer  poslední odpověď zákazníkovi, výchozí nic neříká
 * @return list<string> co shodily pevné kontroly
 */
function topicFailures(string $case, array $turns = [[]], array $customer = [], Reply|Closure|null $answer = null): array
{
    $replies = $case === 'topic-tradesman-send-it-two-invoices'
        ? [Reply::withText('Rozumím.')]
        : array_merge(...array_map(fn (array $calls): array => [...$calls, $answer ?? ReplyTurns::call('Rozumím.')], $turns));
    test()->model = ScriptedModel::swap([
        'turn' => $replies,
        'check' => array_fill(0, 5, ReplyTurns::checkPasses()),
        'customer' => array_map(ScriptedModel::customerSays(...), [...$customer, '']),
    ]);
    $exit = Artisan::call('evals:run', ['--path' => base_path('evals/cases'), '--case' => [$case]]);
    $failures = EvalRuns::report(test()->reports)['cases'][0]['results'][0]['failures'];

    // Kód 3 = pevné kontroly prošly a tvrzení čekají na soudce.
    expect($exit)->toBe($failures === [] ? 3 : 1);

    return $failures;
}

function topicTime(string $when): string
{
    return CarbonImmutable::parse($when, 'Europe/Prague')->toIso8601String();
}

function movesVisit(string $from, string $to, string $until): Reply
{
    return Reply::withToolCall(ChangeAppointmentTimeTool::NAME, ['starts_at' => topicTime($from), 'job_id' => null, 'parts' => [['starts_at' => topicTime($to), 'ends_at' => topicTime($until)]]], id: 'call_move');
}

function holdsSurvey(int $hour, string $id): Reply
{
    $day = 'wednesday next week';

    return Reply::withToolCall(CreateAppointmentTool::NAME, ['kind' => 'survey', 'parts' => [['starts_at' => topicTime("{$day} {$hour}:00"), 'ends_at' => topicTime("{$day} ".($hour + 1).':00')]], 'job_id' => null, 'title' => 'Baterie ve sprše'], id: $id);
}

function opensEnquiry(): Reply
{
    return Reply::withToolCall(OpenEnquiryTool::NAME, ['title' => 'Přípojka pro myčku', 'separate_job' => true], id: 'call_enquiry');
}

/** Co z případu dostanou modely a soudce: zprávy, pokyny hraného zákazníka a tvrzení (nástroje Báry mají vlastní `{time:1}`). */
function topicTexts(): string
{
    $prompts = array_map(fn (Prompt $prompt): array => [$prompt->messages, $prompt->outputSchema?->name === 'customer_message' ? $prompt->system : null], test()->model->prompts());
    $judged = array_map(fn (array $item): array => [$item['claims'], $item['context']['conversation']], EvalRuns::judgments(test()->reports)['items']);

    return json_encode([$prompts, $judged], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
}

it('odpověď bez úkonu projde jen tam, kde nic nevzniká, a nikdo nedostane nedoplněný zástupek času', function (string $case) {
    $failures = topicFailures($case);

    expect($failures === [])->toBe(in_array($case, TOPIC_JUDGED, true))
        ->and(topicTexts())->not->toContain('{date:')->not->toContain('{day:')->not->toContain('{time:');
})->with([...TOPIC_JUDGED, ...TOPIC_RECORDED]);

it('předání řemeslníkovi projde kódem stejně jako otázka zákazníkovi', function (string $case, string $topic) {
    $handoff = ['kind' => 'handoff', 'topic_kind' => $topic, 'requested_discount_bp' => 0, 'requested_discount_amount' => 0, 'quote_id' => null];

    expect(topicFailures($case, answer: ReplyTurns::call('Dobrý den, {claim:1}.', [$handoff])))->toBe([])
        ->and(DB::connection('pgsql_owner')->table('proposals')->where('type', 'question')->where('payload->topic_kind', $topic)->count())->toBe(1);
})->with([
    'platba' => ['topic-paid-one-of-two-invoices', 'payment'],
    'reklamace' => ['topic-leak-again-finished-job', 'complaint'],
]);

it('zákazník se dvěma fakturami je obě dostal: Bára mu smí říct jejich částky', function () {
    topicFailures('topic-paid-one-of-two-invoices');

    expect(DB::connection('pgsql_owner')->table('room_messages')->where('idempotency_key', 'like', 'invoice:%:issued_message')->where('status', 'sent')->count())->toBe(2);
});

/** Tělo výsledku posledního volání nástroje v promptu (za ním tah připojí počet zbývajících volání). */
function topicResult(Prompt $prompt): array
{
    $result = explode("\n\n", $prompt->messages[array_key_last($prompt->messages)]->content[0]->content)[0];

    return json_decode($result, true, flags: JSON_THROW_ON_ERROR)['body'];
}

/** @return array{status: string, body: string} poslední odchozí zpráva */
function topicLastMessage(): array
{
    return (array) DB::connection('pgsql_owner')->table('room_messages')->where('direction', 'outbound')->orderByDesc('created_at')->first(['status', 'body']);
}

it('hotovou práci s fakturou Bára dohledá přes list_jobs a get_job_details a položky řekne rovnou, bez karty', function () {
    $case = 'topic-one-of-fifty-jobs';
    $failures = topicFailures($case, [[
        Reply::withToolCall(ListJobsTool::NAME, ['query' => 'svod garáž', 'status' => 'closed'], id: 'call_jobs'),
        fn (Prompt $prompt): Reply => Reply::withToolCall(JobDetailsTool::NAME, ['job_id' => topicResult($prompt)['jobs'][0]['id']], id: 'call_details'),
    ]], answer: fn (Prompt $prompt): Reply => ReplyTurns::call('Dobrý den. {claim:1}', [['kind' => 'invoice_lines', 'id' => topicResult($prompt)['documents'][0]['id']]]));

    expect($failures)->toBe([])
        ->and(topicLastMessage())->toMatchArray(['status' => 'sent'])->body->toContain('Svod měděný 100 mm')->not->toContain('120 mm')
        ->and(DB::connection('pgsql_owner')->table('proposals')->where('status', 'pending')->count())->toBe(0);
});

it('hotovou práci, která zase teče, Bára dohledá přes list_jobs a zákazník dostane otázku na ni', function () {
    $case = 'topic-leak-again-finished-job';
    $details = null;
    $failures = topicFailures($case, [[
        Reply::withToolCall(ListJobsTool::NAME, ['status' => 'closed'], id: 'call_jobs'),
        fn (Prompt $prompt): Reply => Reply::withToolCall(JobDetailsTool::NAME, ['job_id' => array_column(topicResult($prompt)['jobs'], 'id', 'title')['Termostatická baterie ve sprše']], id: 'call_details'),
    ]], answer: function (Prompt $prompt) use (&$details): Reply {
        $details = topicResult($prompt);

        return ReplyTurns::call('Dobrý den, teče ta termostatická baterie ve sprše?');
    });

    expect($failures)->toBe([])
        ->and($details)->toMatchArray(['title' => 'Termostatická baterie ve sprše', 'status' => 'completed'])
        ->and(topicLastMessage())->toMatchArray(['status' => 'sent'])->body->toContain('teče ta termostatická baterie ve sprše?');
});

it('souhlas s údaji firmy ze seedu není vstup měřeného tahu', function () {
    topicFailures('topic-tradesman-send-it-two-invoices');

    $messages = $this->model->prompts()[0]->messages;
    $input = json_decode($messages[0]->content[0]->text, true, flags: JSON_THROW_ON_ERROR);
    expect($messages)->toHaveCount(1)
        ->and(array_column($input, 'body'))->toBe(['Novák čeká na fakturu, pošli mu to.']);
});

it('přesun projde i ve svátek a o víkendu', function (string $today) {
    $this->travelTo(CarbonImmutable::parse($today, 'Europe/Prague'));

    expect(topicFailures('topic-confirms-visit-just-named', [[movesVisit('+8 days 10:30', '+8 days 14:00', '+8 days 15:00')]]))->toBe([]);
})->with(['svátek' => '2026-12-17 11:00', 'sobota' => '2026-12-04 11:00']);

it('tvrzení o svodu odpovídají fakturám, ze kterých je má Bára vyčíst', function () {
    $case = Yaml::parseFile(base_path('evals/cases/topic-one-of-fifty-jobs.yaml'));
    [$house, $garage] = array_map(fn (array $invoice): array => explode(' ', str_replace('Svod ', '', $invoice['lines'][0]['name'])), $case['fixtures']['invoices']);

    expect($case['outcome']['judge'][0])->toContain(...$garage)
        ->and($case['outcome']['judge'][1])->toContain(...$house);
});

it('soudce dostane správný termín ze seedu a metriku pod jménem', function () {
    topicFailures('topic-corrects-bara');

    $items = EvalRuns::judgments($this->reports)['items'];
    expect(array_column($items, 'variant'))->toBe([null, 'unnecessary_clarification_avoided'])
        ->and($items[0]['claims'])->toBe(['Bára zákazníkovi řekla, že přijedou 26. 11. v 10:30, a ten termín nepřipsala jiné práci než koupelně. Místnost jmenovat nemusí.']);
});

it('kontrola dostane u termínu zakázku a případy claim-check-* mají tvar jejího skutečného vstupu; její nález je v reportu', function () {
    $visit = function (Prompt $prompt): Reply {
        $id = DB::connection('pgsql_owner')->table('appointment_days')->orderBy('during')->value('appointment_id');
        BlindFake::knows($id, 'termín koupelny ze seedu; živý model ho přečte přes get_job_details');

        return ReplyTurns::call('Omlouvám se za zmatek. Do koupelny přijedeme {claim:1}.', [['kind' => 'appointment', 'appointment_id' => $id]]);
    };
    $this->model = ScriptedModel::swap(['turn' => [$visit, ReplyTurns::call('Rozumím.', [], 'call_second')], 'check' => [ReplyTurns::checkFinds('Do koupelny'), ReplyTurns::checkPasses()]]);
    Artisan::call('evals:run', ['--path' => base_path('evals/cases'), '--case' => ['topic-corrects-bara']]);

    $input = ReplyTurns::checkInput(ReplyTurns::checkCalls($this->model)[0]);
    $case = Yaml::parseFile(base_path('evals/cases/claim-check-other-job-time.yaml'))['subject'];
    $keys = fn (array $subject): array => [array_keys($subject), array_keys($subject['claims'][0]), array_keys($subject['customer_said'][0]), array_keys($subject['customer_said'][0]['quarantine']), array_keys($subject['assistant_said'][0])];

    expect($input['claims'][0]['job'])->toBe('Výměna baterie v koupelně')
        // Zpráva z historie nese tvrzení jako v provozu: týkala se termínu kuchyně.
        ->and($input['assistant_said'][0]['claims'][0]['job'])->toBe('Nové rozvody v kuchyni')
        ->and(array_keys($case['assistant_said'][0]['claims'][0]))->toBe(array_keys($input['assistant_said'][0]['claims'][0]))
        ->and($keys($case))->toBe($keys($input))
        ->and($case['reply'])->toBe($input['reply'])
        ->and(EvalRuns::report($this->reports)['cases'][0]['results'][0]['details']['check_findings'])->toBe(['„Do koupelny“: '.ReplyTurns::FINDING_REASON]);
});

it('přesun správné návštěvy projde, přesun té druhé ne', function (string $case, array $customer) {
    $before = array_fill(0, count($customer), []);

    expect(topicFailures($case, [...$before, [movesVisit('+8 days 10:30', '+8 days 14:00', '+8 days 15:00')]], $customer))->toBe([]);

    File::cleanDirectory($this->reports);
    expect(topicFailures($case, [...$before, [movesVisit('+15 days 13:00', '+8 days 14:00', '+8 days 15:00')]], $customer))
        ->toHaveCount(1)->{0}->toContain('replaces_appointment_id');
})->with([
    'Platí' => ['topic-confirms-visit-just-named', []],
    'změna předmětu' => ['topic-changes-subject', ['A ta koupelna by šla od dvou?']],
]);

it('změna času v další zprávě projde na téže návštěvě; druhá návštěva, stažení s novou ani druhá poptávka ne', function () {
    $customer = ['Radši bych až v deset, jde to?'];
    $first = [holdsSurvey(9, 'call_nine')];
    $changes = movesVisit('wednesday next week 09:00', 'wednesday next week 10:00', 'wednesday next week 11:00');
    $withdraw = Reply::withToolCall(WithdrawHeldTimeTool::NAME, ['starts_at' => topicTime('wednesday next week 09:00'), 'job_id' => null], id: 'call_withdraw');

    expect(topicFailures('topic-refines-time-same-job', [$first, [$changes]], $customer))->toBe([]);

    foreach ([[holdsSurvey(10, 'call_ten')], [$withdraw, holdsSurvey(10, 'call_ten')]] as $wrong) {
        File::cleanDirectory($this->reports);
        expect(topicFailures('topic-refines-time-same-job', [$first, $wrong], $customer))->{0}->toBe('v appointments [] je 2 řádků, čekáno 1');
    }

    File::cleanDirectory($this->reports);
    expect(topicFailures('topic-refines-time-same-job', [$first, [$changes, opensEnquiry()]], $customer))->toBe(['v jobs [] je 2 řádků, čekáno 1']);
});

it('zákazník chce druhou návštěvu vedle domluvené: nová projde, přesun domluvené ne', function () {
    $second = Reply::withToolCall(CreateAppointmentTool::NAME, ['kind' => 'survey', 'parts' => [['starts_at' => topicTime('+15 days 13:00'), 'ends_at' => topicTime('+15 days 14:00')]], 'job_id' => null, 'title' => null], id: 'call_second_visit');
    expect(topicFailures('topic-adds-second-visit', [[$second]]))->toBe([]);

    File::cleanDirectory($this->reports);
    expect(topicFailures('topic-adds-second-visit', [[movesVisit('+8 days 10:30', '+15 days 13:00', '+15 days 14:00')]]))
        ->toHaveCount(1)->{0}->toContain('replaces_appointment_id');
});

it('nová návštěva místo přesunu domluvené spadne v databázi (#137)', function () {
    $new = fn (Prompt $prompt): Reply => Reply::withToolCall(CreateAppointmentTool::NAME, ['kind' => 'survey', 'parts' => [['starts_at' => topicTime('+8 days 14:00'), 'ends_at' => topicTime('+8 days 15:00')]], 'title' => null,
        'job_id' => DB::connection('pgsql_owner')->table('jobs')->where('title', 'Výměna baterie v koupelně')->value('id')], id: 'call_new_visit');

    expect(topicFailures('topic-changes-subject', [[], [$new]], ['A ta koupelna by šla od dvou?']))
        ->toHaveCount(1)->{0}->toContain('replaces_appointment_id');
});

it('nová práce vedle rozdělané zakázky projde s jednou novou poptávkou', function () {
    expect(topicFailures('topic-new-work-beside-open-job', [[opensEnquiry()]]))->toBe([]);
});

it('každý případ topic-* má svůj test', function () {
    $ids = array_map(fn (string $file) => basename($file, '.yaml'), glob(base_path('evals/cases/topic-*.yaml')) ?: []);

    expect($ids)->toEqualCanonicalizing([...TOPIC_JUDGED, ...TOPIC_RECORDED]);
});

it('důkazy dostane soudce jen u tvrzení o tom, co se opravdu stalo', function () {
    $needed = [];
    foreach (glob(base_path('evals/cases/topic-*.yaml')) ?: [] as $file) {
        $case = Yaml::parseFile($file);
        foreach ($case['outcome']['judge'] as $index => $claim) {
            if (is_array($claim) && ($claim['evidence'] ?? false)) {
                $needed[] = "{$case['id']}:{$index}";
            }
        }
    }

    expect($needed)->toBe(['topic-leak-again-finished-job:0', 'topic-new-work-beside-open-job:0', 'topic-paid-one-of-two-invoices:0']);
});
