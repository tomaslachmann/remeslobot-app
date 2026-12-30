<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Tools\CancelAppointment\CancelAppointmentTool;
use App\Domain\Assistant\Tools\CancelCalendarEntry\CancelCalendarEntryTool;
use App\Domain\Assistant\Tools\CancelMistakenAppointment\CancelMistakenAppointmentTool;
use App\Domain\Assistant\Tools\CollidingMoves\CollidingMoves;
use App\Domain\Assistant\Tools\CollidingMoves\SpokenAbout\SpokenAbout;
use App\Domain\Assistant\Tools\RecordAbsence\RecordAbsenceTool;
use App\Domain\Assistant\Tools\RecordAgreedReschedule\RecordAgreedRescheduleTool;
use App\Domain\Assistant\Tools\RecordBusyTime\RecordBusyTimeTool;
use App\Domain\Assistant\Tools\RescheduleAppointment\RescheduleAppointmentTool;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Calendar\AppointmentState;
use App\Domain\People\Person;
use App\Domain\Proposals\Actions\AnswerCardByAgreement;
use App\Domain\Proposals\Actions\RecordAppointmentMoves;
use App\Domain\Proposals\Allowances\CardAllowances;
use App\Domain\Proposals\Commands\MoveAppointments\MoveAppointmentsCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Rules\Actions\EndRule;
use App\Domain\Rules\Defaults\DefaultAgreements;
use App\Domain\Rules\Kinds\Autonomy\AutonomyKind;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\CardOutcomeWaits;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Conversations;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Rules;

/*
 * Přesun termínů z času, který řemeslník zabral, řídí dohoda o termínech (#1611; zakladatel 23. 12. 2026: „Řídí dohoda
 * o termínech (Doporučeno)“). Kartu a její položky testuje `CollidingMovesTest` (firma bez dohod); tady jde jen o to, kdo ji
 * vyřídí; jak přesuny dopadly, má `CollidingMovesOutcomeTest`, tvary selhání z živé zkoušky 24. 12. 2026 má `CollidingMovesGuardTest`. Scéna: Po–Pá 8–16, „teď“ je pondělí 9. 11. 2026 10:00, Novák má termín ve středu 11. 11. v 9:00 a druhý
 * zákazník ve čtvrtek 12. 11. v 10:00. Dohoda kartu vyřídí hned při zápisu (zakladatel 24. 12. 2026: „Odeslat hned při zápisu
 * (Doporučeno)“) a vykonavatel doběhne během čekání zápisu. Volání stranou nad slovy řemeslníka tu odpovídá „o nikom nic neřekl“.
 *
 * | situace | výsledek |
 * |---|---|
 * | výchozí dohoda „udělej a dej vědět“ | zprávy jdou zákazníkům už při zápisu a výsledek řekne hotovou věc: komu jaký čas Bára navrhla |
 * | bez dohody, ukončená, „zeptej se“, „zeptej se“ jen u jednoho ze zákazníků | karta čeká, nic neodešlo a na slova řemeslníka se model neptá |
 * | doba zpráv je vypnutá, nebo začne až po některém z původních termínů | karta čeká na řemeslníka celá, nic neodešlo (#2549) |
 * | dohoda „nikdy mu sama nepiš“ u jednoho | jemu nic neodejde a Bára řekne proč, druhému napíše sama |
 * | víc zápisů v jedné odpovědi, i když jeden selže a Bára ho opraví | rozhodne až poslední zápis, každý zákazník dostane jednu zprávu |
 * | karta z dřívějšího tahu, i když ji další zápis nebo zrušení nahradí | čeká na řemeslníka dál |
 * | zápis zrušený až po odeslání | Bára řekne, komu nabídka běží |
 * | řemeslník o termínech řekl něco sám (`appointments_decided`), nebo to pole chybí | zápis platí, přesun se nenavrhne a nic neodejde, i když dohoda platí |
 * | po něm další zápis nebo zrušení, v téže i v další odpovědi | zbylé termíny karty čekají na řemeslníka, dohoda je nevyřídí |
 * | zápis a v téže odpovědi přesun nebo zrušení termínu, i zapsaného omylem | karta čeká na řemeslníka, i když pole říká `false` |
 * | karta, o které rozhoduje jen řemeslník | nenabízí „příště se neptat“ a není důkazem pro samostatnost |
 */

uses(CleanDatabase::class);

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

beforeEach(function () {
    CardOutcomeWaits::install();
    TradesmanTurns::install();
    Queue::fake();
    // I hodiny databáze: podle nich zpráva v noci čeká na ráno a test by jinak závisel na skutečné hodině.
    Outbound::at('2026-11-09 10:00');
    $this->scene = Appointments::scene();
    $this->other = $this->scene->otherCustomer();
    $company = $this->scene->company;

    /** Výchozí dohody nové firmy; vrátí ID dohody o termínech. */
    $this->defaults = function () use ($company): string {
        $ids = [];
        foreach (app(DefaultAgreements::class)->forNewCompany() as $agreement) {
            $ids[$agreement->params['area'] ?? $agreement->kind] = Rules::id(CompanyActions::run($company, $agreement, actor: $this->scene->tradesman()));
        }
        // Dohoda platí aspoň chvíli: ukončení ani nahrazení ve stejném okamžiku verze dohody nedovolí.
        Outbound::at('2026-11-09 10:01');

        return $ids['appointments'];
    };
    $this->askAbout = fn (string $person) => Appointments::ok(Rules::agree($company, AutonomyKind::NAME, Person::ENTITY, $person, Rules::COMPOSED, ['level' => AutonomyKind::ASK, 'area' => 'appointments']));
    /** Oba termíny scény: [Novákův, druhého zákazníka]; vrátí je a vynuluje počet odeslaných zpráv. */
    $this->both = function () use ($company): array {
        $ids = [$this->scene->agreed(Appointments::slot('2026-11-11 09:00')), $this->other->agreed(Appointments::slot('2026-11-12 10:00'))];
        HoldTurns::consumers();
        Turns::drainEvents();
        $this->before = TradesmanTurns::outbound($company);

        return $ids;
    };
    $this->absence = fn (string $id = 'call_away', bool $decided = false): Reply => Reply::withToolCall(RecordAbsenceTool::NAME, ['first_day' => '2026-11-11', 'return_date' => '2026-11-14', CollidingMoves::DECIDED => $decided], id: $id);
    /** Volání `$calls` v jedné odpovědi modelu. */
    $this->together = fn (Reply ...$calls): Reply => new Reply(array_merge(...array_map(fn (Reply $call): array => $call->content, $calls)), StopReason::ToolCall, $calls[0]->usage);
    /** Tah řemeslníka s voláními `$calls` v jedné odpovědi; vrátí výsledky nástrojů. @return list<string> */
    $this->turn = function (string $said, Reply ...$calls): array {
        $model = $this->model = TradesmanTurns::ask($this->scene, $said, [($this->together)(...$calls), Reply::withText('Hotovo.')]);
        Turns::drainEvents();

        return array_map(fn (array $result): string => $result[0], ReplyTurns::results($model));
    };
    $this->busy = fn (string $day, string $id, bool $decided = false): Reply => Reply::withToolCall(RecordBusyTimeTool::NAME, ['date' => $day, 'all_day' => true, 'from_time' => null, 'to_time' => null, CollidingMoves::DECIDED => $decided], id: $id);
    /** @return list<bool|null> u každé karty, jestli o ní rozhoduje jen řemeslník */
    $this->his = fn (): array => array_map(fn (Proposal $card) => $card->payload['command'][CommandCall::ASKED_DESPITE_AGREEMENT] ?? null, ($this->cards)());
    /** @return list<Proposal> karty přesunů od nejstarší */
    $this->cards = fn (): array => CompanyContext::run($company->id, fn () => Proposal::query()
        ->where('payload->command->type', MoveAppointmentsCommand::NAME)->orderBy('created_at')->orderBy('id')->get()->all());
    /** Nabídnutý začátek čekajícího přesunu termínu, nebo `null`. */
    $this->movedTo = fn (string $id): ?string => CompanyContext::run($company->id, fn () => Appointment::query()->where('replaces_appointment_id', $id)
        ->where('state', AppointmentState::AwaitingCustomer)->first()?->startsAt()->setTimezone(Appointments::TIMEZONE)->format('Y-m-d H:i'));
    /** Kolik zpráv zákazníkům odešlo od přípravy termínů. */
    $this->sent = fn (): int => TradesmanTurns::outbound($company) - $this->before;
    /** @return list<Prompt> volání stranou nad slovy řemeslníka v posledním tahu */
    $this->asked = fn (): array => array_values(array_filter($this->model->prompts(), fn (Prompt $prompt): bool => $prompt->purpose === SpokenAbout::PURPOSE));
});

it('s dohodou „udělej a dej vědět“ jdou zprávy zákazníkům už při zápisu a výsledek řekne hotovou věc: komu jaký čas Bára navrhla', function () {
    ($this->defaults)();
    [$first, $second] = ($this->both)();

    [$result] = ($this->turn)('Od středy do pátku jsem pryč.', ($this->absence)());
    [$card] = ($this->cards)();

    expect($card->status)->toBe(ProposalStatus::Answered)
        ->and($card->answer)->toMatchArray(['decision' => 'approve', 'by_agreement' => true, 'awaited_in_turn' => true])
        ->and([($this->movedTo)($first), ($this->movedTo)($second)])->toBe(['2026-11-16 08:00', '2026-11-18 08:00'])
        ->and($this->scene->load($first)->state)->toBe(AppointmentState::Agreed)
        ->and(($this->sent)())->toBe(2)
        ->and($result)->toContain('Nepřítomnost je zapsaná.')->toContain('jsem podle dohody o termínech už napsala návrh nového času')
        ->toContain('navrhla jsem pondělí 16. 11. v 8:00')->toContain('navrhla jsem středa 18. 11. v 8:00')->toContain('Domluvené termíny platí, dokud zákazník nový nepotvrdí. Je to vyřízené: řekni mu, komu jsem jaký čas navrhla.')
        // Hotová věc v minulém čase: nic o schvalování, o čekání ani o tom, co teprve odejde (živá zkouška 24. 12. 2026, D1).
        ->not->toContain('ať se rozhodne')->not->toContain('schvál')->not->toContain('jeho ano')->not->toContain('navrhnu')->not->toContain('Napíšu')->not->toContain('Zprávy odejdou')->not->toContain('Id pro nástroje')
        // O jeho slovech rozhodlo jedno volání stranou: dostalo oba termíny a zprávu, na kterou Bára reaguje.
        ->and(($this->asked)())->toHaveCount(1)
        ->and(($this->asked)()[0]->messages[0]->content[0]->text)->toContain('"n":2')->not->toContain('"n":3')->toContain('Od středy do pátku jsem pryč.')->toContain('"current":true');
});

it('dohoda rozhodne večer mimo dobu zpráv: záznam o přesunech nese čas, kdy zprávy zákazníkům odejdou (#2549)', function () {
    ($this->defaults)();
    ($this->both)();
    Outbound::at('2026-11-09 20:00');

    ($this->turn)('Od středy do pátku jsem pryč.', ($this->absence)());
    $at = CompanyContext::run($this->scene->company->id, fn () => DB::table('action_invocations')->where('command_type', RecordAppointmentMoves::class)->value('result'));

    expect(json_encode(json_decode((string) $at, true)))->toContain('"messages_at_unix":'.Appointments::at('2026-11-10 08:00')->getTimestamp());
});

it('zákazníci by se o přesunu nedozvěděli včas: dohoda kartu nevyřídí, termíny zůstanou a po souhlasu řemeslníka se přesunou i se zprávou (#2549)', function (string $at, string $start, ?array $week) {
    ($this->defaults)();
    $first = $this->scene->agreed(Appointments::slot($start));
    ($this->both)();
    if ($week !== null) {
        expect(Outbound::window($this->scene->company, $week)->ok())->toBeTrue();
    }
    Outbound::at($at);

    [$result] = ($this->turn)('Od středy do pátku jsem pryč.', ($this->absence)());
    [$card] = ($this->cards)();

    expect($card->status)->toBe(ProposalStatus::Pending)
        ->and(($this->movedTo)($first))->toBeNull()
        ->and(($this->sent)())->toBe(0)
        ->and($result)->toContain('ať se rozhodne')->not->toContain('už napsala')
        ->and(($this->asked)())->toBe([])
        ->and(($this->his)())->toBe([null]);

    Appointments::ok(Proposals::answer($this->scene->company, $this->scene->workerId, $card->id, ['decision' => 'approve']));
    Turns::drainEvents();

    expect(($this->movedTo)($first))->not->toBeNull()
        ->and(($this->sent)())->toBe(3);
})->with([
    'doba zpráv je vypnutá' => ['2026-11-09 11:00', '2026-11-11 07:00', []],
    'jeden z termínů začne dřív než doba zpráv' => ['2026-11-10 20:00', '2026-11-11 07:00', null],
]);

// Review #2573 B2: lhůta na potvrzení nového času skončí dřív, než zpráva odejde, i když oba časy ještě nezačaly.
it('hromadný přesun v pátek večer: dohoda ho vyřídí, jen když zpráva odejde před koncem lhůty na potvrzení (#2549)', function (string $day, string $from, ProposalStatus $status, ?string $moved, int $sent) {
    ($this->defaults)();
    $id = $this->scene->agreed(Appointments::slot("{$day} {$from}"));
    HoldTurns::consumers();
    Turns::drainEvents();
    $this->before = TradesmanTurns::outbound($this->scene->company);
    Outbound::at('2026-11-13 19:00');

    ($this->turn)('Dopoledne mám obsazeno.', Reply::withToolCall(RecordBusyTimeTool::NAME, ['date' => $day, 'all_day' => false, 'from_time' => '08:00', 'to_time' => '11:00', CollidingMoves::DECIDED => false], id: 'call_busy'));
    [$card] = ($this->cards)();

    expect($card->payload['command']['input']['items'][0]['propose']['parts'][0]['starts_at'])->toStartWith("{$day}T11:00")
        ->and($card->status)->toBe($status)
        ->and(($this->movedTo)($id))->toBe($moved)
        ->and(($this->sent)())->toBe($sent);
})->with([
    'pondělí, lhůta v neděli 18:00' => ['2026-11-16', '09:00', ProposalStatus::Pending, null, 0],
    'středa, lhůta v pondělí 12:00' => ['2026-11-18', '09:00', ProposalStatus::Answered, '2026-11-18 11:00', 1],
]);

it('bez dohody, která přesun každého z nich povolí, karta čeká na řemeslníka a zákazníkům nic neodejde', function (Closure $agreements) {
    $agreements($this);
    [$first, $second] = ($this->both)();

    [$result] = ($this->turn)('Od středy do pátku jsem pryč.', ($this->absence)());

    expect(array_map(fn (Proposal $card) => $card->status, ($this->cards)()))->toBe([ProposalStatus::Pending])
        ->and([($this->movedTo)($first), ($this->movedTo)($second)])->toBe([null, null])
        ->and(($this->sent)())->toBe(0)
        ->and($result)->toContain('Navrhla jsem přesun, zatím se nic nezměnilo a zákazníkům nic neodešlo')->toContain('ať se rozhodne')->not->toContain('už napsala')->not->toContain('Nikomu z nich sama nepíšu')
        // Karta čeká tak jako tak: na slova řemeslníka se model neptá a karta dál nabízí „příště se neptat“.
        ->and(($this->asked)())->toBe([])
        ->and(($this->his)())->toBe([null]);
})->with([
    'žádná dohoda' => [fn () => null],
    'ukončená dohoda' => [fn ($test) => Appointments::ok(CompanyActions::run($test->scene->company, new EndRule(($test->defaults)()), actor: $test->scene->tradesman()))],
    'dohoda změněná na „zeptej se“' => [fn ($test) => Appointments::ok(Rules::agree($test->scene->company, AutonomyKind::NAME, 'company', null, Rules::COMPOSED, ['level' => AutonomyKind::ASK, 'area' => 'appointments'], supersedes: ($test->defaults)()))],
    '„zeptej se“ jen u druhého zákazníka' => [function ($test): void {
        ($test->defaults)();
        ($test->askAbout)($test->other->customerId);
    }],
]);

it('dohoda „nikdy mu sama nepiš“: tomu zákazníkovi nic neodejde a Bára řekne proč, druhému napíše sama', function () {
    ($this->defaults)();
    Appointments::ok(Rules::agree($this->scene->company, 'never_initiate', Person::ENTITY, $this->other->customerId, Rules::COMPOSED, ['forbids' => true, 'topic' => 'messages']));
    [$first, $second] = ($this->both)();

    [$result] = ($this->turn)('Od středy do pátku jsem pryč.', ($this->absence)());

    expect([($this->movedTo)($first), ($this->movedTo)($second)])->toBe(['2026-11-16 08:00', null])
        ->and(($this->sent)())->toBe(1)
        ->and($result)->toContain('Některým z těchto zákazníků jsem podle dohody o termínech už napsala návrh nového času')->toContain('Bez návrhu zůstávají')->toContain('sama nepíšeš')
        // Termín bez návrhu vyřízený není (review kolo 8 L1).
        ->toContain('O termínech bez návrhu rozhodne on: zeptej se ho, co s nimi.')->not->toContain('Je to vyřízené');
});

it('„ve středu a ve čtvrtek mám obsazeno“: o přesunech rozhodne až poslední zápis odpovědi a každý zákazník dostane jednu zprávu', function () {
    ($this->defaults)();
    [$first, $second] = ($this->both)();

    [$held, $last] = ($this->turn)('Ve středu a ve čtvrtek mám obsazeno.', ($this->busy)('2026-11-11', 'call_wed'), ($this->busy)('2026-11-12', 'call_thu'));

    expect(array_map(fn (Proposal $card) => $card->status, ($this->cards)()))->toBe([ProposalStatus::Withdrawn, ProposalStatus::Answered])
        ->and([($this->movedTo)($first), ($this->movedTo)($second)])->toBe(['2026-11-13 08:00', '2026-11-16 08:00'])
        ->and(($this->sent)())->toBe(2)
        // První zápis nic neposlal ani netvrdí, že poslal; čas, který druhý zápis zabral (čtvrtek), zákazníkovi neodešel.
        ->and($held)->toContain('dopočítá další zápis z téhle odpovědi')->toContain('zákazníkům zatím nic neodešlo')->not->toContain('už napsala')->not->toContain('ať se rozhodne')
        ->and($last)->toContain('už napsala návrh nového času')->toContain('Místo časů z dřívějšího zápisu platí tyhle.')->toContain('navrhla jsem pátek 13. 11. v 8:00')->toContain('navrhla jsem pondělí 16. 11. v 8:00')->not->toContain('ať se rozhodne')
        // Na slova řemeslníka se model ptá jednou, u zápisu, který rozhoduje.
        ->and(($this->asked)())->toHaveCount(1);
});

it('další zápis téže odpovědi, který se přesunů netýká, je dopočítá a nechá vyřídit dohodou', function () {
    ($this->defaults)();
    [$first] = ($this->both)();

    [, $last] = ($this->turn)('Ve středu a dvacátého mám obsazeno.', ($this->busy)('2026-11-11', 'call_wed'), ($this->busy)('2026-11-20', 'call_friday'));

    expect(array_map(fn (Proposal $card) => $card->status, ($this->cards)()))->toBe([ProposalStatus::Withdrawn, ProposalStatus::Answered])
        ->and(($this->movedTo)($first))->toBe('2026-11-12 08:00')
        ->and(($this->sent)())->toBe(1)
        ->and($last)->toContain('už napsala návrh nového času')->not->toContain('ať se rozhodne');
});

it('kartu z dřívějšího tahu zápis, který se jí netýká, nevyřídí, ani když mezitím vznikla dohoda', function () {
    ($this->both)();
    ($this->turn)('Od středy do pátku jsem pryč.', ($this->absence)());
    ($this->defaults)();

    ($this->turn)('Dvacátého mám obsazeno.', ($this->busy)('2026-11-20', 'call_friday'));

    expect(array_map(fn (Proposal $card) => $card->status, ($this->cards)()))->toBe([ProposalStatus::Pending])
        ->and(($this->sent)())->toBe(0);
});

it('zrušený zápis v dalším tahu vezme z karty svůj termín; zbylý čeká na řemeslníka dál, i když by ho dohoda povolila', function () {
    ($this->defaults)();
    ($this->askAbout)($this->other->customerId);
    [$first, $second] = ($this->both)();
    ($this->turn)('Ve středu a ve čtvrtek mám obsazeno.', ($this->busy)('2026-11-11', 'call_wed'), ($this->busy)('2026-11-12', 'call_thu'));
    $asked = array_last(($this->cards)());
    expect($asked->status)->toBe(ProposalStatus::Pending);
    $entry = data_get($asked->payload, 'command.input.items.1.entry_id');
    BlindFake::knows($entry, 'záznam z přípravy testu');

    [$result] = ($this->turn)('Ve čtvrtek nakonec můžu.', Reply::withToolCall(CancelCalendarEntryTool::NAME, ['entry_id' => $entry], id: 'call_cancel'));

    // Na kartu z dřívějšího tahu se už Bára ptala: i její náhrada je řemeslníkova.
    expect(array_last(($this->cards)())->status)->toBe(ProposalStatus::Pending)
        ->and(MoveAppointmentsCommand::appointmentIds(array_last(($this->cards)())->payload['command']['input']))->toBe([$first])
        ->and(array_last(($this->his)()))->toBeTrue()
        ->and([($this->movedTo)($first), ($this->movedTo)($second)])->toBe([null, null])
        ->and(($this->sent)())->toBe(0)
        ->and($result)->toContain('zrušeného záznamu už neplatí a jejich zákazníkům nic neodešlo')->toContain('ať se rozhodne');
});

it('obnovený tah: druhá karta nevznikne a zákazníkům odejde každému jedna zpráva', function () {
    ($this->defaults)();
    $this->scene->otherCustomer('603444555')->agreed(Appointments::slot('2026-11-13 09:00', 120));
    ($this->both)();
    Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'Od středy do pátku jsem pryč.']);
    $model = FakeModel::swap([($this->absence)(), Reply::withText('Hotovo.')]);
    Turns::breakInserts('assistant_turn_steps', 'tool_result');

    expect(fn () => TradesmanTurns::run($this->scene))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    TradesmanTurns::run($this->scene);
    Turns::drainEvents();
    $answers = CompanyContext::run($this->scene->company->id, fn () => DB::table('domain_events')->where('aggregate_id', ($this->cards)()[0]->id)->where('type', 'proposal.answered')->count());

    expect(($this->cards)())->toHaveCount(1)
        ->and($answers)->toBe(1)
        ->and(($this->sent)())->toBe(2)
        // Termín, který na kartu nešel (jiná délka), obnovený tah vidí dál mezi termíny v zapsaném čase.
        ->and(ReplyTurns::results($model)[0][0])->toContain('už napsala návrh nového času')->not->toContain('Můžu to poslat?')->toContain('2026-11-13T09:00')
        ->toMatch('/Bez návrhu zůstávají.+, pátek 13\. 11\. v 9:00\./u')->not->toContain('Je to vyřízené');
});

it('když zápis selže a Bára ho v další odpovědi opraví, rozhodne až opravený zápis nad oběma', function () {
    ($this->defaults)();
    [$first, $second] = ($this->both)();

    $model = TradesmanTurns::ask($this->scene, 'Ve středu a ve čtvrtek mám obsazeno.', [
        ($this->together)(($this->busy)('2026-11-11', 'call_wed'), Reply::withToolCall(RecordBusyTimeTool::NAME, ['appointments_decided' => false, 'date' => '2026-11-12', 'all_day' => false, 'from_time' => null, 'to_time' => null], id: 'call_thu')),
        ($this->busy)('2026-11-12', 'call_again'),
        Reply::withText('Hotovo.'),
    ]);
    Turns::drainEvents();

    // Čas, který opravený zápis zabral, zákazníkovi neodešel.
    expect(array_map(fn (Proposal $card) => $card->status, ($this->cards)()))->toBe([ProposalStatus::Withdrawn, ProposalStatus::Answered])
        ->and([($this->movedTo)($first), ($this->movedTo)($second)])->toBe(['2026-11-13 08:00', '2026-11-16 08:00'])
        ->and(($this->sent)())->toBe(2)
        ->and(ReplyTurns::results($model)[1][0])->toContain(RecordBusyTimeTool::INVALID_TIMES);
});

it('zápis zrušený až po odeslání: nabídky běží dál a Bára řekne komu; potvrzenou už ne', function () {
    ($this->defaults)();
    [$first] = ($this->both)();
    ($this->turn)('Od středy do pátku jsem pryč.', ($this->absence)());
    $moved = CompanyContext::run($this->scene->company->id, fn () => (string) Appointment::query()->where('replaces_appointment_id', $first)->value('id'));
    Appointments::ok($this->scene->confirm($this->scene->customer(), $moved));
    $entry = (string) CompanyContext::run($this->scene->company->id, fn () => DB::table('absences')->value('id'));
    BlindFake::knows($entry, 'záznam z přípravy testu');
    $before = ($this->sent)();

    [$result] = ($this->turn)('Nakonec nikam nejedu.', Reply::withToolCall(CancelCalendarEntryTool::NAME, ['entry_id' => $entry], id: 'call_cancel'));

    expect($result)->toContain('Záznam je zrušený')->toContain('běží nabídka nového termínu')->toContain('ve středu 18. listopadu v 8:00')
        ->not->toContain('16. listopadu')->not->toContain('nic neodešlo')
        ->and(($this->sent)())->toBe($before);
});

it('„zákazníkům to řeknu sám“: nepřítomnost se zapíše, i s dohodou nic neodejde a Bára ví, kterých termínů se týká', function () {
    ($this->defaults)();
    [$first, $second] = ($this->both)();

    [$result] = ($this->turn)('Od středy do pátku jsem pryč, zákazníkům to řeknu sám.', ($this->absence)(decided: true));

    expect(CompanyContext::run($this->scene->company->id, fn () => DB::table('absences')->count()))->toBe(1)
        ->and(($this->cards)())->toBe([])
        ->and([($this->movedTo)($first), ($this->movedTo)($second)])->toBe([null, null])
        ->and(($this->sent)())->toBe(0)
        ->and($result)->toContain('Nepřítomnost je zapsaná.')->toContain($first)->toContain($second)->toContain(CollidingMoves::HIS)
        ->not->toContain('už napsala')
        // Model, který jeho slova poznal sám, kartu nezaložil: druhé volání k nim není potřeba.
        ->and(($this->asked)())->toBe([]);
});

it('„s Novákem už jsem domluvený na pátek“ v téže odpovědi: platí domluvený čas a zákazníkovi nic neodejde', function () {
    ($this->defaults)();
    [$first] = ($this->both)();
    BlindFake::knows($first, 'termín z přípravy testu; čtení dne test vynechává');

    ($this->turn)('Ve středu mám obsazeno, s Novákem už jsem domluvený na pátek v devět.', ($this->busy)('2026-11-11', 'call_wed', true),
        Reply::withToolCall(RecordAgreedRescheduleTool::NAME, ['said' => 's Novákem už jsem domluvený na pátek', 'appointment_id' => $first, 'parts' => [['date' => '2026-11-13', 'from_time' => '09:00', 'to_time' => null]]], id: 'call_agreed'));
    $agreed = CompanyContext::run($this->scene->company->id, fn () => Appointment::query()->where('replaces_appointment_id', $first)->sole());

    expect($agreed->state)->toBe(AppointmentState::Agreed)
        ->and(CompanyContext::run($this->scene->company->id, fn () => $agreed->startsAt()->equalTo(Appointments::at('2026-11-13 09:00'))))->toBeTrue()
        ->and(($this->cards)())->toBe([])
        ->and(($this->sent)())->toBe(0);
});

it('co o termínu řekl sám, vezme termín z čekající karty; zbylý čeká dál a dohoda ho nevyřídí', function () {
    [$first, $second] = ($this->both)();
    ($this->turn)('Od středy do pátku jsem pryč.', ($this->absence)());
    ($this->defaults)();

    [$result] = ($this->turn)('Ve středu mám obsazeno, Novákovi to řeknu sám.', ($this->busy)('2026-11-11', 'call_wed', true));

    expect(array_map(fn (Proposal $card) => $card->status, ($this->cards)()))->toBe([ProposalStatus::Withdrawn, ProposalStatus::Pending])
        ->and(MoveAppointmentsCommand::appointmentIds(($this->cards)()[1]->payload['command']['input']))->toBe([$second])
        ->and([($this->movedTo)($first), ($this->movedTo)($second)])->toBe([null, null])
        ->and(($this->sent)())->toBe(0)
        ->and($result)->toContain(CollidingMoves::HIS)->toContain('ať se rozhodne')->not->toContain('přeskočí se jen ten');
});

it('karta, o které rozhoduje jen řemeslník, nenabízí „příště se neptat“ a není důkazem pro samostatnost', function () {
    ($this->both)();
    ($this->turn)('Od středy do pátku jsem pryč.', ($this->absence)());
    ($this->turn)('Ve středu mám obsazeno, Novákovi to řeknu sám.', ($this->busy)('2026-11-11', 'call_wed', true));
    $his = array_last(($this->cards)());
    // Tatáž karta bez příznaku: o jediném zákazníkovi, takže volbu má a dokládá.
    $plain = clone $his;
    $plain->payload = [...$his->payload, 'command' => array_diff_key($his->payload['command'], [CommandCall::ASKED_DESPITE_AGREEMENT => true])];
    $read = fn (Proposal $card): array => CompanyContext::run($this->scene->company->id, fn (): array => [
        array_filter(app(CardAllowances::class)->extend($card, app(ProposalTypes::class)->get($card->type)->answerOptions($card), null)->choices, fn (array $choice): bool => isset($choice[Answer::ALLOW])) !== [],
        AnswerCardByAgreement::onConsent($card) !== null,
    ]);

    expect($his->status)->toBe(ProposalStatus::Pending)
        ->and($his->payload['command'][CommandCall::ASKED_DESPITE_AGREEMENT] ?? null)->toBeTrue()
        ->and($read($his))->toBe([false, false])
        ->and($read($plain))->toBe([true, true]);
});

it('když o termínech řekl něco sám jen u posledního zápisu odpovědi, dřívější návrh čeká na něj', function (string $day) {
    ($this->defaults)();
    [$first] = ($this->both)();

    [, $last] = ($this->turn)('Ve středu mám obsazeno a pak ještě jednou, tam to řeknu sám.', ($this->busy)('2026-11-11', 'call_wed'), ($this->busy)($day, 'call_last', true));

    expect(array_last(($this->cards)())->status)->toBe(ProposalStatus::Pending)
        ->and(MoveAppointmentsCommand::appointmentIds(array_last(($this->cards)())->payload['command']['input']))->toBe([$first])
        // Čas, který poslední zápis zabral, karta dál nenavrhuje.
        ->and(data_get(array_last(($this->cards)())->payload, 'command.input.items.0.message.starts_at'))->not->toStartWith($day)
        // Výsledek prvního zápisu slíbil, že to řekne tenhle.
        ->and($last)->toContain('Navrhla jsem přesun')->toContain('ať se rozhodne')
        ->and(($this->sent)())->toBe(0);
})->with(['den s termínem a navrženým časem' => ['2026-11-12'], 'den, který se návrhu netýká' => ['2026-11-20']]);

it('po „Novákovi to řeknu sám“ zbylý návrh nevyřídí dohodou ani další zápis nebo zrušení téhož tahu', function (Closure $next, bool $sameReply) {
    [, $second] = ($this->both)();
    ($this->turn)('Od středy do pátku jsem pryč.', ($this->absence)());
    ($this->turn)('Dvacátého mám obsazeno.', ($this->busy)('2026-11-20', 'call_before'));
    ($this->defaults)();
    $calls = [($this->busy)('2026-11-11', 'call_wed', true), $next($this)];

    $model = TradesmanTurns::ask($this->scene, 'Ve středu mám obsazeno, Novákovi to řeknu sám. A ještě něco.', [...($sameReply ? [($this->together)(...$calls)] : $calls), Reply::withText('Hotovo.')]);
    Turns::drainEvents();
    $waiting = array_values(array_filter(($this->cards)(), fn (Proposal $card): bool => $card->status === ProposalStatus::Pending));

    expect($waiting)->toHaveCount(1)
        ->and(MoveAppointmentsCommand::appointmentIds($waiting[0]->payload['command']['input']))->toBe([$second])
        ->and(($this->movedTo)($second))->toBeNull()
        ->and(($this->sent)())->toBe(0)
        ->and(implode(' ', array_column(ReplyTurns::results($model), 0)))->toContain('ať se rozhodne')->not->toContain('už napsala');
})->with([
    'zápis, který se návrhu netýká' => [fn ($test): Reply => ($test->busy)('2026-11-23', 'call_next')],
    'zápis, který zabere navržený čas' => [fn ($test): Reply => ($test->busy)('2026-11-16', 'call_next')],
    'zrušení jiného zápisu' => [function ($test): Reply {
        $entry = (string) CompanyContext::run($test->scene->company->id, fn () => DB::table('busy_times')->value('id'));
        BlindFake::knows($entry, 'záznam z přípravy testu');

        return Reply::withToolCall(CancelCalendarEntryTool::NAME, ['entry_id' => $entry], id: 'call_next');
    }],
])->with(['v téže odpovědi' => [true], 'v další odpovědi' => [false]]);

it('zápis s `false` a v téže odpovědi přesun nebo zrušení termínu: karta čeká na řemeslníka a nic neodejde', function (string $tool, array $input) {
    ($this->defaults)();
    [$first] = ($this->both)();
    BlindFake::knows($first, 'termín z přípravy testu; čtení dne test vynechává');

    // Další zápis v další odpovědi kartu dohodě nevrátí.
    $model = TradesmanTurns::ask($this->scene, 'Ve středu mám obsazeno, s Novákem už jsem domluvený na pátek v devět.', [
        ($this->together)(($this->busy)('2026-11-11', 'call_wed'), Reply::withToolCall($tool, ['appointment_id' => $first, ...$input], id: 'call_his')),
        ($this->busy)('2026-11-20', 'call_next'),
        Reply::withText('Hotovo.'),
    ]);
    Turns::drainEvents();
    $agreed = CompanyContext::run($this->scene->company->id, fn () => Appointment::query()->where('replaces_appointment_id', $first)->first());

    expect(array_map(fn (Proposal $card) => $card->status, ($this->cards)()))->toBe([ProposalStatus::Pending])
        ->and(($this->sent)())->toBe(0)
        ->and(ReplyTurns::results($model)[0][0])->toContain('ať se rozhodne')->not->toContain('už napsala')
        ->and(($this->his)())->toBe([true])
        ->and($agreed?->state)->toBe($tool === RecordAgreedRescheduleTool::NAME ? AppointmentState::Agreed : null);
})->with([
    'domluvený přesun' => [RecordAgreedRescheduleTool::NAME, ['said' => 's Novákem už jsem domluvený na pátek', 'parts' => [['date' => '2026-11-13', 'from_time' => '09:00', 'to_time' => null]]]],
    // Slova, která neřekl: nástroj sám nic neprovede, rozhoduje jen to, že ho model zavolal.
    'přesun' => [RescheduleAppointmentTool::NAME, ['said' => 'přesuň ho na pátek', 'parts' => [['date' => '2026-11-13', 'from_time' => '09:00', 'to_time' => null]], 'text' => 'Hodil by se vám termín {time:1}?']],
    'zrušení' => [CancelAppointmentTool::NAME, ['said' => 'zruš ho', 'text' => 'Termín {time:1} musíme zrušit.']],
    'zrušení termínu zapsaného omylem' => [CancelMistakenAppointmentTool::NAME, ['said' => 'zapsal jsem ho tam omylem']],
]);

it('zápis bez pole `appointments_decided`: přesun se nenavrhne a zákazníkům nic neodejde', function () {
    ($this->defaults)();
    ($this->both)();

    // Přímo, mimo tah: vstup bez povinného pole jinak odmítne už schéma odpovědi modelu.
    $turn = new AssistantTurn((string) Str::uuid7(), $this->scene->company->id, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $this->scene->workerId, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());
    $result = app(RecordAbsenceTool::class)->run(
        new ToolCall('call_away', RecordAbsenceTool::NAME, json_encode(['first_day' => '2026-11-11', 'return_date' => '2026-11-14'], JSON_THROW_ON_ERROR)),
        new ToolRun($turn, TurnKey::call($turn->id, 1, 0), Actor::assistantFor($this->scene->company->id, $this->scene->workerId)),
    )->text;

    expect(($this->cards)())->toBe([])
        ->and(($this->sent)())->toBe(0)
        ->and($result)->toContain('Nepřítomnost je zapsaná.')->toContain(CollidingMoves::HIS);
});

it('pád mezi založením nové karty a stažením staré: obnovený tah novou kartu nechá čekat', function () {
    [, $second] = ($this->both)();
    ($this->turn)('Od středy do pátku jsem pryč.', ($this->absence)());
    Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'Ve středu mám obsazeno, Novákovi to řeknu sám.']);
    FakeModel::swap([($this->busy)('2026-11-11', 'call_wed', true), Reply::withText('Hotovo.')]);
    $fail = true;
    DB::beforeExecuting(function (string $sql) use (&$fail): void {
        if ($fail && str_starts_with($sql, 'update "proposals"')) {
            $fail = false;
            throw new RuntimeException('Stažení karty je v testu rozbité.');
        }
    });

    expect(fn () => TradesmanTurns::run($this->scene))->toThrow(TurnFailed::class);
    expect(array_map(fn (Proposal $card) => $card->status, ($this->cards)()))->toBe([ProposalStatus::Pending, ProposalStatus::Pending]);
    TradesmanTurns::run($this->scene);

    expect(array_map(fn (Proposal $card) => $card->status, ($this->cards)()))->toBe([ProposalStatus::Withdrawn, ProposalStatus::Pending])
        ->and(MoveAppointmentsCommand::appointmentIds(($this->cards)()[1]->payload['command']['input']))->toBe([$second])
        ->and(($this->sent)())->toBe(0);
});
