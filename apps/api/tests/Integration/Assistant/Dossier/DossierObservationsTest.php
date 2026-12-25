<?php

use App\Domain\Actions\Actor;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Context\Dossier\Dossier;
use App\Domain\Assistant\Context\Dossier\Observations\AnsweredCustomerQuestions\AnsweredCustomerQuestions;
use App\Domain\Assistant\Context\Dossier\Observations\CardResults\CardResults;
use App\Domain\Assistant\Context\Dossier\Observations\Observations;
use App\Domain\Assistant\Context\Dossier\Observations\ObservationSource;
use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubjects;
use App\Domain\Assistant\Modes\Watcher\WatcherServiceProvider;
use App\Domain\Events\CueSubject;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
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
 * | 6, 3 | schválení, zamítnutí, zodpovězená otázka; karta stažená Bárou | ve složce firmy řádek s odkazem, druhem, příkazem, subjektem a výsledkem, bez znění; stažená chybí |
 * | 2 | karty nad zakázkou a nad dvěma zákazníky | výsledky karet jen ve složce firmy (místnost a zakázka mají `settled_cards`) |
 * | 7, 4 | otázka z tahu zákazníka zodpovězená řemeslníkem | otázka, odpověď a zpráva zákazníka v obalu se zdrojem |
 * | 7 | otázka z tahu řemeslníka, nezodpovězená, s vyřízením, které neprošlo; poznámka od zákazníka, žádost o termín | mezi předanými chybí |
 * | 7 | zpráva zákazníka k otázce zmizela; dlouhá otázka, odpověď i zpráva | řádek bez zprávy; texty zkrácené s příznakem |
 * | 5 | 25 karet; limit zdroje předaných otázek; dlouhé předané otázky | nejvýš limit na zdroj; nad strop znaků zmizí nejstarší napříč zdroji |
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

/** Odpoví na karty `$cards` odpovědí `$answer` a seřadí jejich vyřízení po minutách v pořadí klíčů. */
function observedAnswered(Appointments $scene, array $cards, array $answer): void
{
    Turns::drainEvents();
    foreach ($cards as $card) {
        Proposals::answer($scene->company, $scene->workerId, $card, $answer);
    }
    Turns::drainEvents();
    observedSettledInOrder($cards);
}

/** @return list<string> odkazy na karty `$cards` v pořadí klíčů `$keys` */
function observedRefs(array $cards, array $keys): array
{
    return array_map(fn (int $i) => "proposals/{$cards[$i]}", $keys);
}

it('výsledky karet: ve složce firmy řádek říká, co se stalo, s odkazem na kartu, druhem, příkazem a subjektem, bez znění; kartu staženou Bárou nemá', function () {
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

    $rows = array_column(observationsOf($this->scene, CueSubject::COMPANY, $this->scene->company->id)[CardResults::NAME], null, 'ref');

    expect(array_keys($rows))->toEqualCanonicalizing(["proposals/{$approved}", "proposals/{$declined}", "proposals/{$answered}"])
        ->and(array_keys($rows["proposals/{$approved}"]))->toEqualCanonicalizing(['at', 'ref', 'type', 'command', 'subject', 'result'])
        ->and($rows["proposals/{$approved}"])->toMatchArray(['type' => 'approval', 'command' => 'test_command', 'subject' => ['type' => 'room', 'id' => $this->room], 'result' => 'approved'])
        ->and($rows["proposals/{$declined}"])->toMatchArray(['command' => 'test_command', 'result' => 'declined'])
        ->and(array_keys($rows["proposals/{$answered}"]))->toEqualCanonicalizing(['at', 'ref', 'type', 'subject', 'result'])
        ->and($rows["proposals/{$answered}"])->toMatchArray(['type' => 'question', 'result' => 'answered']);
});

it('výsledky karet jsou jen ve složce firmy, napříč zákazníky; místnost a zakázka je nemají', function () {
    $other = $this->scene->otherCustomer();
    $otherRoom = Dossiers::room($this->scene->company, $other->customerId);
    $onJob = observedQuestion($this->scene, $this->scene->jobId, 'Lišty k té podlaze taky?', subjectType: 'job');
    $onRoom = observedQuestion($this->scene, $otherRoom, 'Jezdíš do Blanska?');
    observedAnswered($this->scene, [$onJob, $onRoom], ['option' => 'ano']);

    $refs = fn (string $type, string $id) => array_column(observationsOf($this->scene, $type, $id)[CardResults::NAME] ?? [], 'ref');

    expect($refs(CueSubject::COMPANY, $this->scene->company->id))->toBe(["proposals/{$onJob}", "proposals/{$onRoom}"])
        ->and($refs(CueSubject::JOB, $this->scene->jobId))->toBe([])
        ->and($refs(CueSubject::ROOM, $otherRoom))->toBe([]);
});

it('předaná otázka: karta z tahu zákazníka zodpovězená řemeslníkem nese otázku, odpověď a zprávu zákazníka v obalu; ostatní karty z tahu zákazníka mezi předanými nejsou', function () {
    $asked = Rooms::sms($this->scene->company, '777123456', 'A vymalovali byste mi potom obývák?');
    $turn = fn () => customerTurnOn($this->scene, $this->room, (string) $asked->messageId);
    $relayed = observedQuestion($this->scene, $this->room, 'Horáková se ptá, jestli malujete i obývák.', $turn());
    $fromTradesman = observedQuestion($this->scene, $this->room, 'Mám Horákové poslat ceník?', Turns::finished($this->scene->company, AssistantMode::Tradesman));
    $note = Proposals::id(Proposals::send($this->scene->company, Proposals::make('question', ['kind' => 'customer_note', 'text' => 'Soused říkal, že mu dal slevu.'], $this->room, turnId: $turn())));
    $hold = Proposals::id(Proposals::send($this->scene->company, Proposals::make('question', ['kind' => 'appointment_request', 'appointment_id' => '0190a0a0-0000-7000-8000-000000000001', 'version' => 1], $this->room, turnId: $turn())));
    $failed = observedQuestion($this->scene, $this->room, 'Horáková se ptá, jestli jezdíte do Brna.', $turn());
    // Nezodpovězená otázka z tahu zákazníka mezi předanými chybí.
    observedQuestion($this->scene, $this->room, 'Horáková se ptá na Blansko.', $turn());
    Turns::drainEvents();
    Proposals::answer($this->scene->company, $this->scene->workerId, $relayed, ['text' => 'Jo, ale jen po svých podlahách.']);
    Proposals::answer($this->scene->company, $this->scene->workerId, $fromTradesman, ['option' => 'ano']);
    Proposals::answer($this->scene->company, $this->scene->workerId, $note, ['option' => 'discard']);
    Proposals::answer($this->scene->company, $this->scene->workerId, $hold, ['option' => 'decline']);
    Proposals::answer($this->scene->company, $this->scene->workerId, $failed, ['text' => 'Do Brna ne.']);
    Turns::drainEvents();
    // Vyřízení, které neprošlo (třeba příkaz odpovědi selhal), není odpověď, kterou by Bára předala.
    DB::connection(Connections::OWNER)->table('proposals')->where('id', $failed)->update(['outcome' => 'failed', 'settled_at' => CarbonImmutable::now()->subHour()]);

    $rows = observationsOf($this->scene, CueSubject::ROOM, $this->room)[AnsweredCustomerQuestions::NAME];

    expect(array_column($rows, 'ref'))->toBe(["proposals/{$relayed}"])
        ->and($rows[0])->toMatchArray(['question' => 'Horáková se ptá, jestli malujete i obývák.', 'answer' => 'Jo, ale jen po svých podlahách.'])
        ->and($rows[0]['customer_message'])->toMatchArray(['source' => 'sms', 'author' => 'customer', 'body' => 'A vymalovali byste mi potom obývák?'])
        ->and($rows[0]['customer_message'])->toHaveKey('received_at');
});

it('předaná otázka bez dohledatelné zprávy zákazníka má řádek bez zprávy; dlouhé texty jsou zkrácené s příznakem', function () {
    $long = Rooms::sms($this->scene->company, '777123456', str_repeat('Dlouhá zpráva zákazníka. ', 20));
    $missing = observedQuestion($this->scene, $this->room, 'Horáková se ptá na lišty.', customerTurnOn($this->scene, $this->room, (string) Str::uuid7()));
    $shortened = observedQuestion($this->scene, $this->room, str_repeat('Dlouhá otázka. ', 20), customerTurnOn($this->scene, $this->room, (string) $long->messageId));
    Turns::drainEvents();
    Proposals::answer($this->scene->company, $this->scene->workerId, $missing, ['text' => 'Ano.']);
    Proposals::answer($this->scene->company, $this->scene->workerId, $shortened, ['text' => str_repeat('Dlouhá odpověď. ', 20)]);
    Turns::drainEvents();
    observedSettledInOrder([$missing, $shortened]);

    [$withoutMessage, $truncated] = observationsOf($this->scene, CueSubject::ROOM, $this->room)[AnsweredCustomerQuestions::NAME];

    expect(array_keys($withoutMessage))->toEqualCanonicalizing(['at', 'ref', 'question', 'answer', 'relay'])
        ->and($truncated)->toMatchArray(['question_truncated' => true, 'answer_truncated' => true])
        ->and(mb_strlen($truncated['question']))->toBeLessThanOrEqual(Dossier::BODY_LENGTH + 1)
        ->and(mb_strlen($truncated['answer']))->toBeLessThanOrEqual(Dossier::BODY_LENGTH + 1)
        ->and($truncated['customer_message'])->toMatchArray(['body_truncated' => true]);
});

it('limit na zdroj: výsledků karet nejvýš 20 nejnovějších, od nejstaršího', function () {
    $cards = [];
    foreach (range(1, Dossier::PER_PART + 5) as $i) {
        $cards[$i] = observedQuestion($this->scene, $this->room, "Otázka číslo {$i}?");
    }
    observedAnswered($this->scene, $cards, ['option' => 'ano']);

    $rows = observationsOf($this->scene, CueSubject::COMPANY, $this->scene->company->id)[CardResults::NAME];

    expect(array_column($rows, 'ref'))->toBe(observedRefs($cards, range(6, Dossier::PER_PART + 5)));
});

it('porada vyřadí otázky ze čtyř tahů řemeslníka jedním dotazem na původ tahů', function () {
    $cards = [];
    foreach (range(1, 4) as $i) {
        $turn = Turns::finished($this->scene->company, AssistantMode::Tradesman);
        $cards[] = observedQuestion($this->scene, $this->room, "Mám poslat ceník {$i}?", $turn);
    }
    observedAnswered($this->scene, $cards, ['option' => 'ano']);
    $focus = CompanyContext::run($this->scene->company->id, fn () => app(DossierSubjects::class)->get(CueSubject::COMPANY)->focus($this->scene->company->id));

    // Bez předaných otázek odpadají samostatná čtení zpráv a stavu předání pro zobrazené řádky.
    $queries = 0;
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        if (str_contains($query->sql, 'assistant_turns')) {
            $queries++;
        }
    });
    $rows = CompanyContext::run($this->scene->company->id, fn () => app(AnsweredCustomerQuestions::class)->of($focus, CarbonImmutable::now()->subDays(Dossier::DAYS), $this->scene->company->timezone, 2));

    expect($rows)->toBe([])->and($queries)->toBe(1);
});

it('limit na zdroj platí i pro předané otázky: nejnovější, od nejstaršího', function () {
    $asked = Rooms::sms($this->scene->company, '777123456', 'Jedna otázka.');
    $cards = [];
    foreach (range(1, 4) as $i) {
        $cards[$i] = observedQuestion($this->scene, $this->room, "Horáková se ptá {$i}.", customerTurnOn($this->scene, $this->room, (string) $asked->messageId));
    }
    observedAnswered($this->scene, $cards, ['text' => 'Ano.']);
    $focus = CompanyContext::run($this->scene->company->id, fn () => app(DossierSubjects::class)->get(CueSubject::ROOM)->focus($this->room));

    $rows = CompanyContext::run($this->scene->company->id, fn () => app(AnsweredCustomerQuestions::class)->of($focus, CarbonImmutable::now()->subDays(Dossier::DAYS), $this->scene->company->timezone, 2));

    expect(array_column($rows, 'ref'))->toBe(observedRefs($cards, [3, 4]));
});

it('strop části: nad strop znaků zmizí nejstarší řádky napříč zdroji, nejnovější zůstanou', function () {
    $asked = Rooms::sms($this->scene->company, '777123456', str_repeat('Dlouhá otázka zákazníka o malování. ', 10));
    $cards = [];
    // Nejdřív starší schválení (jen ve výsledcích karet), pak dlouhé předané otázky (v obou zdrojích).
    foreach (range(1, 8) as $i) {
        $cards[$i] = Proposals::approval($this->scene->company, $this->room, text: "Poslat Novákovi odpověď {$i}?");
    }
    foreach (range(9, 20) as $i) {
        $cards[$i] = observedQuestion($this->scene, $this->room, str_repeat("Otázka {$i} od Horákové o malování. ", 8), customerTurnOn($this->scene, $this->room, (string) $asked->messageId));
    }
    Turns::drainEvents();
    foreach ($cards as $i => $card) {
        Proposals::answer($this->scene->company, $this->scene->workerId, $card, $i <= 8 ? ['decision' => 'approve'] : ['text' => str_repeat('Jo, ale jen po svých podlahách. ', 8)]);
    }
    Turns::drainEvents();
    observedSettledInOrder($cards);

    $observations = observationsOf($this->scene, CueSubject::COMPANY, $this->scene->company->id);
    $relayed = array_column($observations[AnsweredCustomerQuestions::NAME], 'ref');
    $results = array_column($observations[CardResults::NAME], 'ref');
    $newest = fn (array $kept) => array_slice(observedRefs($cards, range(1, 20)), -count($kept));

    // Schválení jsou nejstarší řádky, takže zmizí dřív než kterákoli předaná otázka.
    expect(mb_strlen(json_encode($observations, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)))->toBeLessThanOrEqual(Observations::MAX_CHARS)
        ->and(array_intersect($results, observedRefs($cards, range(1, 8))))->toBe([])
        ->and($relayed)->not->toBe([])
        ->and($relayed)->toBe($newest($relayed))
        ->and($results)->toBe($newest($results));
});

it('karta vyřízená před víc než dvěma týdny ve složce není', function () {
    $old = observedQuestion($this->scene, $this->room, 'Stará otázka?');
    observedAnswered($this->scene, [$old], ['option' => 'ano']);
    DB::connection(Connections::OWNER)->table('proposals')->where('id', $old)->update(['settled_at' => CarbonImmutable::now()->subDays(Dossier::DAYS + 1)]);

    expect(observationsOf($this->scene, CueSubject::COMPANY, $this->scene->company->id))->toBe([]);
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
            return [['at' => CarbonImmutable::now()->toAtomString(), 'ref' => 'jobs/'.$focus['job_id'], 'what' => 'test']];
        }
    };
    app()->instance('test.observation_source', $source);
    app()->tag(['test.observation_source'], WatcherServiceProvider::OBSERVATIONS);
    app()->forgetInstance(Observations::class);

    expect(observationsOf($this->scene, CueSubject::JOB, $this->scene->jobId)['test_source'])
        ->toBe([['at' => CarbonImmutable::now()->toAtomString(), 'ref' => "jobs/{$this->scene->jobId}", 'what' => 'test']]);
});
