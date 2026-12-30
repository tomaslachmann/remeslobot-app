<?php

use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\AnswerCard\AnswerCardTool;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\ClosableInConversationType;
use App\Domain\Proposals\Types\PayloadSchema;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\Question\AnsweredBySentence;
use App\Domain\Proposals\Types\Question\Contents\InitiatedLimit\InitiatedLimitContent;
use App\Domain\Proposals\Types\Question\QuestionContentModule;
use App\Domain\Proposals\Types\Question\QuestionContents;
use App\Domain\Proposals\Types\Question\QuestionType;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\CardOutcomeWaits;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\SentenceAnswers;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Proposals;

/*
 * Odpověď větou na zbylé obsahy otázek (#1809 část 2, zakladatel 6. 12. 2026: „Ano, všechny karty“): učení, řešení srážky,
 * nepotvrzený termín, strop zpráv a víkendové připomínky. Věta zapíše totéž rozhodnutí jako ťuknutí: stejný příkaz karty
 * a stejný stav; model ve výpisu karet ví, na co se karta ptá a co znamenají možnosti (review #1855 B1). Poznámka
 * zákazníka a předání zůstávají bez věty (`AnswerCardTest`). Přes šev: tah řemeslníka s fake modelem, konzumenti
 * událostí; strop zpráv jako `InitiatedLimitOverrideTest`. „Teď“ je pondělí 9. 11. 2026 10:00.
 */

uses(CleanDatabase::class);

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

beforeEach(function () {
    Proposals::registerTestModules();
    Outbound::registerTestModules();
    CardOutcomeWaits::install();
    TradesmanTurns::install();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene();
    app(EventConsumers::class)->run();
    $this->company = $this->scene->company;
    $this->room = HoldTurns::room($this->scene);
});

/** Strop zpráv stáhl šestou připomínku zákazníkovi (jako `InitiatedLimitOverrideTest`); vrátí otázku stropu a obsah. */
function contentsLimit(mixed $test): array
{
    Outbound::at('2026-11-09 10:05');
    $customer = Outbound::customer($test->company, 'sms', '+420731000999');
    foreach (range(1, 5) as $ignored) {
        expect(Outbound::send($test->company, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant)->ok())->toBeTrue();
    }
    Outbound::dispatch('2026-11-09 10:06');
    contentsSettle();
    $card = collect(Outbound::proposals($test->company))->firstWhere('payload.kind', InitiatedLimitContent::NAME);

    return [$card->id, $card->payload];
}

function contentsSettle(): void
{
    Turns::drainEvents();
    app(EventConsumers::class)->run();
}

/** Karta obsahu `$kind` (termíny scény vzniknou až teď); vrátí její ID a obsah. */
function contentsRaise(mixed $test, string $kind): array
{
    $held = fn (string $at): string => $test->scene->held($test->scene->customer(), Appointments::slot($at));
    $raise = fn (array $payload, string $subject, string $subjectType = 'room'): array => [Proposals::id(Proposals::raise($test->company, 'question', $payload, $subject, subjectType: $subjectType)), $payload];
    $raised = match ($kind) {
        'learning' => $raise(['kind' => 'learning', 'change' => 'Příště zákazníkům řeknu, že maluješ jen po svých podlahách.', 'rule_kind' => 'free',
            'sentence' => 'Malování neděláme, jen podlahy.', 'scopes' => [['scope_type' => 'company', 'label' => 'celá firma']],
            'evidence' => ['proposals/0193a0f2-0000-7000-8000-000000000001']], $test->scene->workerId, 'conversation'),
        'collision_resolution' => $raise(Proposals::collisionResolution($held('2026-11-11 09:00'), $held('2026-11-11 10:00')), $test->room),
        'appointment_unconfirmed' => (function () use ($test, $held, $raise): array {
            // Nepotvrzený termín čeká na zákazníka: řemeslník mu nabídl jiný čas (`UnconfirmedAppointments`).
            $id = $held('2026-11-11 09:00');
            $test->scene->propose($test->scene->tradesman(), $id, Appointments::slot('2026-11-12 09:00'));

            return $raise(['kind' => 'appointment_unconfirmed', 'appointment_id' => $id, 'version' => $test->scene->load($id)->version], $id, 'appointment');
        })(),
        'initiated_limit' => contentsLimit($test),
        'weekend_reminders' => $raise(['kind' => 'weekend_reminders'], $test->room),
    };
    contentsSettle();

    return $raised;
}

/** Řemeslník napíše `$text` a Bára zapíše na kartu `$card` odpověď `$answer` (bez ní jeho slova `$said`); vrátí výsledky nástrojů. */
function contentsSentence(mixed $test, string $card, string $text, string $said, ?array $answer): array
{
    $results = SentenceAnswers::turn($test, $test->scene, $text, Reply::withToolCall(AnswerCardTool::NAME, ['proposal_id' => $card, 'said' => $said, ...($answer === null ? [] : ['answer' => $answer])], id: 'call_answer'));
    contentsSettle();

    return $results;
}

/** Stav termínů karty a počet zpráv firmy: co se po odpovědi nesmí změnit, když nic neprovádí. */
function contentsWorld(mixed $test, array $payload): array
{
    $appointments = app(QuestionContents::class)->of($payload, 'invalid_payload')->appointmentIds($payload);

    return [
        array_map(fn (string $id) => [$test->scene->load($id)->state, $test->scene->load($id)->version], $appointments),
        CompanyContext::run($test->company->id, fn () => DB::table('room_messages')->count()),
    ];
}

it('věta zapíše totéž rozhodnutí jako ťuknutí: stejná možnost, stejný příkaz karty i se vstupem a stejný stav', function (string $kind, string $option, ?string $command, ?Closure $input, bool $bySentence) {
    [$card, $payload] = contentsRaise($this, $kind);

    if ($bySentence) {
        expect(contentsSentence($this, $card, 'Jo, udělej to tak.', 'udělej to tak', ['option' => $option])[0][1])->toBeFalse();
    } else {
        Proposals::answer($this->company, $this->scene->workerId, $card, ['option' => $option]);
        contentsSettle();
    }
    $answered = Proposals::load($this->company, $card);

    expect($answered->answer['option'])->toBe($option)
        ->and(SentenceAnswers::command($this->company, $card))->toEqual([$command, $input?->__invoke($payload)])
        ->and($answered->status)->toBe(ProposalStatus::Answered)
        ->and($answered->outcome)->toBe(SettlementOutcome::Answered);
})->with([
    'učení: rozsah' => ['learning', 'company', 'agree_rule', fn (array $p) => ['kind' => 'free', 'scope_type' => 'company', 'sentence' => $p['sentence'], 'origin' => 'proposal']],
    'řešení srážky: souhlas' => ['collision_resolution', 'accept', 'confirm_appointment', fn (array $p) => ['appointment_id' => $p['appointment_id'], 'version' => 1]],
    'nepotvrzený termín: uvolnit' => ['appointment_unconfirmed', 'release', 'release_appointment', fn (array $p) => ['appointment_id' => $p['appointment_id'], 'version' => $p['version']]],
    'strop zpráv: neposílat' => ['initiated_limit', 'do_not_send', null, null],
    'víkendové připomínky: dovolit' => ['weekend_reminders', 'allow', 'set_weekend_reminders', fn () => ['allowed' => true]],
    'víkendové připomínky: zákaz platí' => ['weekend_reminders', 'keep', 'set_weekend_reminders', fn () => ['allowed' => false]],
])->with(['ťuknutí' => [false], 'věta' => [true]]);

it('jeho vlastní slova nic neprovedou: žádný příkaz, termíny beze změny, žádná nová zpráva', function (string $kind) {
    [$card, $payload] = contentsRaise($this, $kind);
    $before = contentsWorld($this, $payload);

    $results = contentsSentence($this, $card, 'Nech to, ozvu se mu sám.', 'Nech to, ozvu se mu sám', null);

    expect($results[0][1])->toBeFalse()
        ->and(Proposals::load($this->company, $card)->answer)->toMatchArray(['text' => 'Nech to, ozvu se mu sám'])
        ->and(SentenceAnswers::command($this->company, $card))->toBe([null, null])
        ->and(contentsWorld($this, $payload))->toBe($before);
})->with(['initiated_limit', 'appointment_unconfirmed', 'collision_resolution']);

it('„pošli ji i tak“ větou: stažená zpráva jde do fronty a odejde právě jednou', function () {
    [$card, $payload] = contentsRaise($this, 'initiated_limit');
    $message = $payload['withdrawal']['message_id'];
    $sent = count(Outbound::sms());

    expect(contentsSentence($this, $card, 'Jo, pošli ji i tak.', 'pošli ji i tak', ['option' => 'send_anyway'])[0][1])->toBeFalse()
        ->and(Outbound::message($this->company, $message)->status)->toBe(OutboundStatus::Queued);

    Outbound::dispatch('2026-11-09 10:08');
    contentsSettle();
    Outbound::dispatch('2026-11-09 10:09');

    expect(Outbound::sms())->toHaveCount($sent + 1)
        ->and(Outbound::message($this->company, $message)->status)->toBe(OutboundStatus::Sent)
        ->and(Outbound::message($this->company, $message)->attempt)->toBe(2);
});

it('model má u všech pěti obsahů v open_proposals otázku s významem možností, možnosti i vlastní slova', function () {
    $cards = [];
    foreach (['learning', 'collision_resolution', 'appointment_unconfirmed', 'initiated_limit', 'weekend_reminders'] as $kind) {
        $cards[$kind] = contentsRaise($this, $kind)[0];
    }

    $model = TradesmanTurns::ask($this->scene, 'Co na mě čeká?', [Reply::withText('Pět karet.')]);
    $data = TradesmanTurns::subject($model->prompts()[0]->system);
    $listed = collect($data['conversation']['open_proposals']);
    $answers = fn (string $card) => array_intersect_key($listed->firstWhere('id', $card) ?? [], array_flip(['answer_question', 'answer_choices', 'answer_own_words']));

    expect(array_map($answers, $cards))->toBe([
        'learning' => ['answer_question' => 'Příště zákazníkům řeknu, že maluješ jen po svých podlahách. Mám si to pamatovat pro příště?', 'answer_choices' => [['option' => 'company'], ['option' => 'discard']], 'answer_own_words' => true],
        'collision_resolution' => ['answer_question' => 'Čas dostane Nováková. Byla první.', 'answer_choices' => [['option' => 'accept'], ['option' => 'decline']], 'answer_own_words' => true],
        'appointment_unconfirmed' => ['answer_question' => 'Zákazník termín nepotvrdil. Uvolnit (release), nebo ještě počkat (wait)? Uvolnit: termín se uvolní. Ještě počkat: termín zůstane podržený a lhůta se jednou prodlouží; když zákazník ani pak nepotvrdí, termín se uvolní sám.', 'answer_choices' => [['option' => 'release'], ['option' => 'wait']], 'answer_own_words' => true],
        'initiated_limit' => ['answer_question' => 'Strop zpráv zákazníkovi (3 za den) byl 2026-11-09 plný, další zpráva neodešla. Poslat ji i tak? Poslat i tak (send_anyway): stažená zpráva zákazníkovi odejde. Neposílat (do_not_send): neodejde.', 'answer_choices' => [['option' => 'send_anyway'], ['option' => 'do_not_send']], 'answer_own_words' => true],
        'weekend_reminders' => ['answer_question' => 'Víkend máš v okně zpráv zakázaný. Platí to i pro připomínky termínů? Připomínky dovolím (allow): připomínky termínů zákazníkům smí chodit i o víkendu. Platí i pro ně (keep): zákaz víkendu platí i pro připomínky termínů, o víkendu nechodí.', 'answer_choices' => [['option' => 'allow'], ['option' => 'keep']], 'answer_own_words' => true],
    ]);
});

/*
 * Pojistka (review #1855 B1): pro každý obsah otázky se značkou odpovědi větou a každý jiný druh, který ji dovolí, má
 * vzorek tady a ten dá modelu neprázdné znění otázky. Seznam se bere z registrů: nový obsah nebo druh bez vzorku, nebo
 * se vzorkem bez znění, test shodí. Kontroluje jen vzorek, ne každý možný obsah; výjimkou je schválení bez textu.
 */
const CONTENTS_SAMPLES = [
    'question:customer_note' => ['kind' => 'customer_note', 'text' => 'Platil jsem hotově.', 'about_money' => true],
    'question:text' => ['kind' => 'text', 'text' => 'Mám mu volat?', 'options' => ['ano', 'ne']],
    'question:appointment_request' => ['kind' => 'appointment_request', 'appointment_id' => '0190a0a0-0000-7000-8000-000000000001', 'version' => 1],
    'question:appointment_time' => ['kind' => 'appointment_time', 'appointment_id' => '0190a0a0-0000-7000-8000-000000000001', 'version' => 1,
        'parts' => [['starts_at' => '2026-11-12T09:00:00+01:00', 'ends_at' => '2026-11-12T10:00:00+01:00']], 'held_parts' => [['starts_at' => '2026-11-11T09:00:00+01:00', 'ends_at' => '2026-11-11T10:00:00+01:00']]],
    'question:appointment_unconfirmed' => ['kind' => 'appointment_unconfirmed', 'appointment_id' => '0190a0a0-0000-7000-8000-000000000001', 'version' => 1],
    'question:collision_resolution' => ['kind' => 'collision_resolution', 'text' => 'Čas dostane Nováková.', 'reason' => 'Byla první.', 'appointment_id' => '0190a0a0-0000-7000-8000-000000000001', 'version' => 1,
        'other_appointment_id' => '0190a0a0-0000-7000-8000-000000000002', 'other_version' => 1, 'command' => ['type' => 'confirm_appointment', 'input' => ['appointment_id' => '0190a0a0-0000-7000-8000-000000000001', 'version' => 1]]],
    'question:initiated_limit' => ['kind' => 'initiated_limit', 'local_date' => '2026-11-09', 'limit' => 3, 'withdrawal' => ['message_id' => '0190a0a0-0000-7000-8000-000000000003', 'attempt' => 1]],
    'question:learning' => ['kind' => 'learning', 'change' => 'Příště řeknu, že maluješ.', 'rule_kind' => 'free', 'sentence' => 'Malujeme.', 'scopes' => [['scope_type' => 'company', 'label' => 'celá firma']], 'evidence' => ['proposals/x']],
    'question:weekend_reminders' => ['kind' => 'weekend_reminders'],
    'question:access_offer' => ['kind' => 'access_offer', 'access' => 'calendar', 'text' => 'Termíny pak domluvím jen do volna.',
        'sees' => 'Uvidím jen, kdy máš v kalendáři telefonu obsazeno. Názvy, místa ani popisy událostí neuvidím.'],
    'question:contact_job' => ['kind' => 'contact_job', 'text' => 'Jana Nováková píše: „Kdy přijedete?“ Které zakázky se to týká?', 'question' => 'Jana Nováková píše. Které zakázky se to týká?', 'message_id' => '00000000-0000-4000-8000-000000000001', 'contact_person_id' => '00000000-0000-4000-8000-000000000002', 'jobs' => [['job_id' => '00000000-0000-4000-8000-000000000003', 'customer_id' => '00000000-0000-4000-8000-000000000004', 'label' => 'Koupelna Novák']]],
    'question:phone_contact' => ['kind' => 'phone_contact', 'phone' => '+420777123456'],
    'approval' => ['text' => 'Poslat Novákovi odpověď?', 'command' => ['type' => 'test_command', 'input' => []]],
];

/** Znění pro model u vzorku: `$kind` je druh a u otázky za dvojtečkou obsah. */
function contentsQuestion(string $kind, ?array $payload): ?string
{
    $types = app(ProposalTypes::class);
    $proposal = (new Proposal)->forceFill(['type' => explode(':', $kind)[0], 'payload' => $payload ?? [], 'requires_signature' => false]);

    return $payload !== null && $types->sentenceAnswersOf($proposal) !== null ? $types->sentenceQuestionOf($proposal) : null;
}

it('vzorek každého obsahu a druhu, na který jde odpovědět větou, dá modelu znění otázky; termínový čas bez pokynu pro tah se zákazníkem', function () {
    $sentenceKinds = [
        ...array_map(fn ($content) => 'question:'.$content->name(), array_values(array_filter(app(QuestionContents::class)->all(), fn ($content) => $content instanceof AnsweredBySentence))),
        ...array_map(fn ($type) => $type->name(), array_values(array_filter(app(ProposalTypes::class)->all(), fn ($type) => $type instanceof ClosableInConversationType && $type->name() !== QuestionType::NAME))),
    ];
    $questions = [];
    foreach ($sentenceKinds as $kind) {
        $questions[$kind] = contentsQuestion($kind, CONTENTS_SAMPLES[$kind] ?? null);
    }

    expect(array_keys(array_filter($questions, fn (?string $question) => $question === null || trim($question) === '')))->toBe([])
        // Pokyn pro tah se zákazníkem (`relayedQuestion` času) do tahu řemeslníka nepatří (review #1855 kolo 2, S1).
        ->and($questions['question:appointment_time'])->not->toContain('accepted_time')
        // Schválení, jehož text skládá aplikace z příkazu, znění nemá: model čte `payload.command` (stav z části 1).
        ->and(contentsQuestion('approval', ['command' => ['type' => 'test_command', 'input' => []]]))->toBeNull();
});

it('karta, na kterou větou odpovědět nejde, modelu znění otázky nedá, ani když ho její obsah má', function () {
    // Obsah s vlastním zněním otázky, který nenese značku odpovědi větou (žádný ze stávajících takový není).
    $silent = new readonly class extends QuestionContentModule
    {
        public function name(): string
        {
            return 'test_no_sentence';
        }

        public function validate(array $payload, string $code): void {}

        protected function shape(): array
        {
            return PayloadSchema::object(['kind' => PayloadSchema::names($this->name())]);
        }

        public function options(array $payload): array
        {
            return ['ano', 'ne'];
        }

        public function command(array $payload, array $answer): null
        {
            return null;
        }

        public function spokenQuestion(array $payload): string
        {
            return 'Zeptat se?';
        }
    };
    app()->instance(QuestionContents::class, new QuestionContents([...app(QuestionContents::class)->all(), $silent]));
    app()->forgetInstance(ProposalTypes::class);
    $types = app(ProposalTypes::class);
    $card = (new Proposal)->forceFill(['type' => QuestionType::NAME, 'payload' => ['kind' => 'test_no_sentence'], 'requires_signature' => false]);

    expect($types->find(QuestionType::NAME)->spokenQuestion($card))->toBe('Zeptat se?')
        ->and($types->sentenceAnswersOf($card))->toBeNull()
        ->and($types->sentenceQuestionOf($card))->toBeNull();
});

it('strop u karty bez stažené zprávy (před #682) znamená jen větu o stropu, bez otázky a možností', function () {
    $content = new InitiatedLimitContent;
    $payload = ['kind' => 'initiated_limit', 'local_date' => '2026-11-09', 'limit' => 3];

    expect($content->relayedQuestion($payload))->toBe(sprintf(InitiatedLimitContent::SENTENCE, 3, '2026-11-09'))
        ->and($content->relayedQuestion($payload))->not->toContain('send_anyway')->not->toContain('do_not_send');
});
