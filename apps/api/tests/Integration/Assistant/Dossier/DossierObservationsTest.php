<?php

use App\Domain\Actions\Actor;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Context\Dossier\Dossier;
use App\Domain\Assistant\Context\Dossier\Observations\CardResults\CardResults;
use App\Domain\Assistant\Context\Dossier\Observations\Observations;
use App\Domain\Assistant\Context\Dossier\Observations\ObservationSource;
use App\Domain\Assistant\Context\Dossier\Observations\RelayedQuestions\RelayedQuestions;
use App\Domain\Assistant\Modes\Watcher\WatcherServiceProvider;
use App\Domain\Events\CueSubject;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Support\Tenancy\Connections;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Postřehy ve složce (#1216, kritéria v komentáři #1216 z 21. 11. 2026 podle návrhu Fable v #1207, oddíl 2.3):
 *
 * | Kritérium | Situace | Ve složce (`observations`) |
 * |---|---|---|
 * | 6, 3 | schválení, zamítnutí, zodpovězená otázka; karta stažená Bárou | řádek s adresou, druhem, příkazem, subjektem a výsledkem, bez znění; stažená chybí |
 * | 2 | karta nad zakázkou; karty dvou zákazníků | ve složce zakázky; ve složce firmy obě |
 * | 7, 4 | otázka z tahu zákazníka zodpovězená řemeslníkem | otázka, odpověď a zpráva zákazníka v obalu se zdrojem |
 * | 7 | otázka z tahu řemeslníka, nezodpovězená otázka | mezi předanými chybí |
 * | 5 | 25 karet; dlouhé předané otázky | nejvýš 20 na zdroj; nad strop znaků zmizí nejstarší |
 * | 2 | vyřízená před víc než 2 týdny | chybí |
 * | 1 | nový zdroj v registru | jeho část je ve složce bez změny jádra |
 *
 * Izolace firem je v `DossierBoundaryTest`. „Teď“ je pondělí 9. 11. 2026 10:00.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    Proposals::registerTestModules();
    Outbound::registerTestModules();
    // Tahy, které vyřízení karet spustí, tu neběží: test čte jen složku.
    Queue::fake();
    $this->scene = Appointments::scene();
    $this->room = Dossiers::room($this->scene->company, $this->scene->customerId);
});

/** Otázka s vlastním zněním nad místností (nebo jiným subjektem) z tahu `$turnId`; vrátí ID návrhu. */
function observedQuestion(Appointments $scene, string $subject, string $text, ?string $turnId = null, string $subjectType = 'room'): string
{
    return Proposals::id(Proposals::send($scene->company, Proposals::make('question', ['kind' => 'text', 'text' => $text, 'options' => ['ano', 'ne']], $subject, subjectType: $subjectType, turnId: $turnId)));
}

/** @return array<string, list<array<string, mixed>>> postřehy složky subjektu */
function observationsOf(Appointments $scene, string $type, string $id): array
{
    return Dossiers::of($scene->company, $type, $id)['observations'];
}

/** Doběhlý tah se zákazníkem, který odpovídal na zprávu `$messageId` (jako `Turns::finished()`, jen s tím vstupem). */
function customerTurnOn(Appointments $scene, string $room, string $messageId): string
{
    $turn = (string) Str::uuid7();
    DB::connection(Connections::OWNER)->table('assistant_turns')->insert([
        'id' => $turn, 'company_id' => $scene->company->id, 'mode' => AssistantMode::Customer->value, 'subject_type' => 'room', 'subject_id' => $room,
        'trigger' => 'message', 'last_input_id' => $messageId, 'agent_version' => 'test-1', 'state' => 'done',
    ]);

    return $turn;
}

/**
 * Karty `$cards` vyřízené po minutě v pořadí klíčů (od nejstarší), aby pořadí nezáviselo na rychlosti testu.
 *
 * @param  array<int, string>  $cards
 */
function observedSettledInOrder(array $cards): void
{
    foreach ($cards as $i => $card) {
        DB::connection(Connections::OWNER)->table('proposals')->where('id', $card)->update(['settled_at' => CarbonImmutable::now()->subHours(30)->addMinutes($i)]);
    }
}

it('výsledky karet: řádek říká, co se stalo, s adresou karty, druhem, příkazem a subjektem, bez znění; kartu staženou Bárou nemá', function () {
    $approved = Proposals::approval($this->scene->company, $this->room);
    $declined = Proposals::approval($this->scene->company, $this->room, ['type' => 'test_command', 'input' => ['fail' => false]], text: 'Poslat Novákovi jinou odpověď?');
    $answered = observedQuestion($this->scene, $this->room, 'Bereš i malování?');
    $withdrawn = observedQuestion($this->scene, $this->room, 'Jezdíš do Blanska?');
    Turns::drainEvents();
    Proposals::answer($this->scene->company, $this->scene->workerId, $approved, ['decision' => 'approve']);
    Proposals::answer($this->scene->company, $this->scene->workerId, $declined, ['decision' => 'decline']);
    Proposals::answer($this->scene->company, $this->scene->workerId, $answered, ['option' => 'ne']);
    expect(app(DomainProposals::class)->withdraw(Actor::assistant($this->scene->company->id), $withdrawn, (string) Str::uuid7())->ok())->toBeTrue();
    Turns::drainEvents();

    $rows = array_column(observationsOf($this->scene, CueSubject::ROOM, $this->room)[CardResults::NAME], null, 'address');

    expect(array_keys($rows))->toEqualCanonicalizing(["proposals/{$approved}", "proposals/{$declined}", "proposals/{$answered}"])
        ->and(array_keys($rows["proposals/{$approved}"]))->toBe(['at', 'address', 'type', 'command', 'subject', 'result'])
        ->and($rows["proposals/{$approved}"])->toMatchArray(['type' => 'approval', 'command' => 'test_command', 'subject' => ['type' => 'room', 'id' => $this->room], 'result' => 'approved'])
        ->and($rows["proposals/{$declined}"])->toMatchArray(['command' => 'test_command', 'result' => 'declined'])
        ->and(array_keys($rows["proposals/{$answered}"]))->toBe(['at', 'address', 'type', 'subject', 'result'])
        ->and($rows["proposals/{$answered}"])->toMatchArray(['type' => 'question', 'result' => 'answered']);
});

it('postřehy jsou ve složce zakázky (karty nad zakázkou) i firmy (karty napříč zákazníky)', function () {
    $other = $this->scene->otherCustomer();
    $otherRoom = Dossiers::room($this->scene->company, $other->customerId);
    $onJob = observedQuestion($this->scene, $this->scene->jobId, 'Lišty k té podlaze taky?', subjectType: 'job');
    $onRoom = observedQuestion($this->scene, $otherRoom, 'Jezdíš do Blanska?');
    Turns::drainEvents();
    Proposals::answer($this->scene->company, $this->scene->workerId, $onJob, ['option' => 'ano']);
    Proposals::answer($this->scene->company, $this->scene->workerId, $onRoom, ['option' => 'ne']);
    Turns::drainEvents();

    $addresses = fn (string $type, string $id) => array_column(observationsOf($this->scene, $type, $id)[CardResults::NAME] ?? [], 'address');

    expect($addresses(CueSubject::JOB, $this->scene->jobId))->toBe(["proposals/{$onJob}"])
        ->and($addresses(CueSubject::COMPANY, $this->scene->company->id))->toEqualCanonicalizing(["proposals/{$onJob}", "proposals/{$onRoom}"])
        ->and($addresses(CueSubject::ROOM, $this->room))->toBe([]);
});

it('předaná otázka: karta z tahu zákazníka zodpovězená řemeslníkem nese otázku, odpověď a zprávu zákazníka v obalu se zdrojem', function () {
    $asked = Rooms::sms($this->scene->company, '777123456', 'A vymalovali byste mi potom obývák?');
    $relayed = observedQuestion($this->scene, $this->room, 'Horáková se ptá, jestli malujete i obývák.', customerTurnOn($this->scene, $this->room, $asked->messageId));
    $fromTradesman = observedQuestion($this->scene, $this->room, 'Mám Horákové poslat ceník?', Turns::finished($this->scene->company, AssistantMode::Tradesman));
    // Nezodpovězená otázka z tahu zákazníka mezi předanými chybí.
    observedQuestion($this->scene, $this->room, 'Horáková se ptá na Blansko.', customerTurnOn($this->scene, $this->room, $asked->messageId));
    Turns::drainEvents();
    Proposals::answer($this->scene->company, $this->scene->workerId, $relayed, ['text' => 'Jo, ale jen po svých podlahách.']);
    Proposals::answer($this->scene->company, $this->scene->workerId, $fromTradesman, ['option' => 'ano']);
    Turns::drainEvents();

    $rows = observationsOf($this->scene, CueSubject::ROOM, $this->room)[RelayedQuestions::NAME];

    expect(array_column($rows, 'address'))->toBe(["proposals/{$relayed}"])
        ->and($rows[0])->toMatchArray(['question' => 'Horáková se ptá, jestli malujete i obývák.', 'answer' => 'Jo, ale jen po svých podlahách.'])
        ->and($rows[0]['customer_message'])->toMatchArray(['source' => 'sms', 'author' => 'customer', 'body' => 'A vymalovali byste mi potom obývák?'])
        ->and($rows[0]['customer_message'])->toHaveKey('received_at');
});

it('limit na zdroj: nejvýš 20 nejnovějších řádků, od nejstaršího', function () {
    $cards = [];
    foreach (range(1, Dossier::PER_PART + 5) as $i) {
        $cards[$i] = observedQuestion($this->scene, $this->room, "Otázka číslo {$i}?");
    }
    Turns::drainEvents();
    foreach ($cards as $card) {
        Proposals::answer($this->scene->company, $this->scene->workerId, $card, ['option' => 'ano']);
    }
    Turns::drainEvents();
    observedSettledInOrder($cards);

    $rows = observationsOf($this->scene, CueSubject::ROOM, $this->room)[CardResults::NAME];

    expect(array_column($rows, 'address'))->toBe(array_map(fn (int $i) => "proposals/{$cards[$i]}", range(6, Dossier::PER_PART + 5)));
});

it('strop části: nad strop znaků zmizí nejstarší řádky napříč zdroji, nejnovější zůstanou', function () {
    $asked = Rooms::sms($this->scene->company, '777123456', str_repeat('Dlouhá otázka zákazníka o malování. ', 10));
    $cards = [];
    foreach (range(1, 12) as $i) {
        $cards[$i] = observedQuestion($this->scene, $this->room, str_repeat("Otázka {$i} od Horákové o malování. ", 8), customerTurnOn($this->scene, $this->room, $asked->messageId));
    }
    Turns::drainEvents();
    foreach ($cards as $card) {
        Proposals::answer($this->scene->company, $this->scene->workerId, $card, ['text' => str_repeat('Jo, ale jen po svých podlahách. ', 8)]);
    }
    Turns::drainEvents();
    observedSettledInOrder($cards);

    $observations = observationsOf($this->scene, CueSubject::ROOM, $this->room);
    $relayed = array_column($observations[RelayedQuestions::NAME], 'address');
    $results = array_column($observations[CardResults::NAME], 'address');
    $newest = fn (array $kept) => array_slice(array_map(fn (int $i) => "proposals/{$cards[$i]}", range(1, 12)), -count($kept));

    expect(mb_strlen(json_encode($observations, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)))->toBeLessThanOrEqual(Observations::MAX_CHARS)
        ->and(count($relayed))->toBeLessThan(12)
        ->and($relayed)->toBe($newest($relayed))
        ->and($results)->toBe($newest($results));
});

it('karta vyřízená před víc než dvěma týdny ve složce není', function () {
    $old = observedQuestion($this->scene, $this->room, 'Stará otázka?');
    Turns::drainEvents();
    Proposals::answer($this->scene->company, $this->scene->workerId, $old, ['option' => 'ano']);
    Turns::drainEvents();
    DB::connection(Connections::OWNER)->table('proposals')->where('id', $old)->update(['settled_at' => CarbonImmutable::now()->subDays(Dossier::DAYS + 1)]);

    expect(observationsOf($this->scene, CueSubject::ROOM, $this->room))->toBe([]);
});

it('nový zdroj postřehů je jen modul a registrace: jeho část je ve složce bez změny jádra', function () {
    $source = new class implements ObservationSource
    {
        public function name(): string
        {
            return 'test_source';
        }

        public function of(array $focus, CarbonImmutable $since, Timezone $timezone, int $limit): array
        {
            return [['at' => CarbonImmutable::now()->toAtomString(), 'address' => 'jobs/'.$focus['job_id'], 'what' => 'test']];
        }
    };
    app()->instance('test.observation_source', $source);
    app()->tag(['test.observation_source'], WatcherServiceProvider::OBSERVATIONS);
    app()->forgetInstance(Observations::class);

    expect(observationsOf($this->scene, CueSubject::JOB, $this->scene->jobId)['test_source'])
        ->toBe([['at' => CarbonImmutable::now()->toAtomString(), 'address' => "jobs/{$this->scene->jobId}", 'what' => 'test']]);
});
