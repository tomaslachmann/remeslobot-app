<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Ai\StopReason;
use App\Domain\Ai\Text;
use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Tools\AnswerCard\AnswerCardTool;
use App\Domain\Assistant\Tools\CancelAppointment\CancelAppointmentTool;
use App\Domain\Assistant\Tools\CancelMistakenAppointment\CancelMistakenAppointmentTool;
use App\Domain\Assistant\Tools\ChangesAppointments;
use App\Domain\Assistant\Tools\CollidingMoves\CollidingMoves;
use App\Domain\Assistant\Tools\CollidingMoves\RecordsTakenTime;
use App\Domain\Assistant\Tools\CollidingMoves\SpokenAbout\SpokenAbout;
use App\Domain\Assistant\Tools\OfferAppointment\OfferAppointmentTool;
use App\Domain\Assistant\Tools\RecordAbsence\RecordAbsenceTool;
use App\Domain\Assistant\Tools\RecordAgreedAppointment\RecordAgreedAppointmentTool;
use App\Domain\Assistant\Tools\RecordAgreedReschedule\RecordAgreedRescheduleTool;
use App\Domain\Assistant\Tools\RecordBusyTime\RecordBusyTimeTool;
use App\Domain\Assistant\Tools\RescheduleAppointment\RescheduleAppointmentTool;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Proposals\Commands\MoveAppointments\MoveAppointmentsCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Types\Approval\ApprovalWords;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Rules\Defaults\DefaultAgreements;
use App\Support\Tenancy\CompanyContext;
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
use Tests\Support\Outbound;
use Tests\Support\Proposals;

/*
 * Kdy karta přesunů z nepřítomnosti čeká na řemeslníka celá, i když dohoda o termínech platí (#1611). O jeho slovech
 * rozhoduje nezávislé volání stranou (`SpokenAbout`; zakladatel 24. 12. 2026: „Ano, samostatné volání (Doporučeno)“ a „Celá
 * karta počká (Doporučeno)“), ne pole od jednajícího modelu; vedle něj fakta z deníku tahu. Tvary selhání z živých zkoušek
 * PR #2326 24. 12. 2026 jako sled volání nástrojů, volání stranou odpovídá fake portu. Firma má výchozí dohodu o termínech
 * „udělej a dej vědět“, takže bez těchhle pojistek by zákazníkům odešla zpráva. Scéna jako v `CollidingMovesByAgreementTest`:
 * „teď“ je pondělí 9. 11. 2026 10:00, Novák má termín ve středu 11. 11. v 9:00 a druhý zákazník ve čtvrtek 12. 11. v 10:00.
 *
 * | co se stalo (zápis vždy s `appointments_decided: false`) | výsledek |
 * |---|---|
 * | volání stranou: o nikom nic neřekl | zprávy jdou oběma už při zápisu, druhý tah kvůli výsledku nevznikne |
 * | volání stranou: něco řekl o jednom zákazníkovi (A2, A12: „s Novákem už jsem domluvený na pátek“) | čeká celá karta, neodejde nic ani druhému; karta i výsledek u jeho termínu ukážou, co řekl |
 * | totéž a v dalším tahu zapíše další čas | nově spočítaná karta jeho slova u termínu drží |
 * | volání stranou slova neopíše doslova | karta řekne jen, že k tomu už něco zaznělo |
 * | volání stranou: něco řekl o všech najednou („napiš jim, že se ozvu“) | čeká celá karta |
 * | volání stranou selže, je useknuté nebo verdikt o některém termínu chybí | čeká celá karta a výsledek netvrdí, že něco řekl |
 * | jméno padlo v dřívější zprávě rozhovoru | volání stranou ji dostane vedle zprávy tohoto tahu |
 * | dřívější zpráva z místnosti zákazníka („s ní už jsem domluvený“) | volání stranou ví, z čí místnosti je, a nedostane `is_recipient`, který by tu byl vždy `false` |
 * | nástroj termínů před zápisem, i neúspěšný (A17), nebo za ním v téže odpovědi | karta čeká a volání stranou se nevolá |
 * | nástroj termínů až v odpovědi po zápisu | zprávy už odešly při zápisu (známý okraj) |
 * | nástroj termínů v dřívějším tahu, zápis v dalším | dohodu nezastaví |
 * | vlastní zpráva zákazníkovi (`write_customer`) a zápis v témž tahu | karta čeká na řemeslníka |
 * | jeho ano na čekající kartu zákazníka (`answer_card`) a zápis v témž tahu (B1: „Ano, pošli jim to a nepřítomnost zapiš.“) | karta čeká na řemeslníka |
 * | jeho ano na kartu, která není žádného zákazníka, a zápis v témž tahu | dohodu nezastaví |
 * | zápis v noci | zprávy čekají na ráno a výsledek řekne, kdy odejdou |
 * | žádný zápis („Ve čtvrtek nemůžu, zatím jim nepiš.“, A3, A13) | nic se nezapíše a nic neodejde; kód tu fakt nemá |
 */

uses(CleanDatabase::class);

afterEach(fn () => Outbound::resetClock());

beforeEach(function () {
    CardOutcomeWaits::install();
    TradesmanTurns::install();
    Queue::fake();
    Outbound::at('2026-11-09 10:00');
    $this->scene = Appointments::scene();
    $this->other = $this->scene->otherCustomer();
    $company = $this->scene->company;
    foreach (app(DefaultAgreements::class)->forNewCompany() as $agreement) {
        Appointments::ok(CompanyActions::run($company, $agreement, actor: $this->scene->tradesman()));
    }
    Outbound::at('2026-11-09 10:01');
    $this->appointments = [$this->scene->agreed(Appointments::slot('2026-11-11 09:00')), $this->other->agreed(Appointments::slot('2026-11-12 10:00'))];
    HoldTurns::consumers();
    Turns::drainEvents();
    $before = TradesmanTurns::outbound($company);

    $this->absence = fn (): Reply => Reply::withToolCall(RecordAbsenceTool::NAME, ['first_day' => '2026-11-11', 'return_date' => '2026-11-14', CollidingMoves::DECIDED => false], id: 'call_away');
    /** Co volání stranou nad slovy řemeslníka odpoví místo výchozího „o nikom nic neřekl“. */
    $this->spoken = fn (Reply $verdict) => app(FakeModel::class)->answering(SpokenAbout::PURPOSE, $verdict);
    /** Termín, který model zapisuje k zakázce se spleteným id (A17): nástroj nic nezapíše, ale tah ho zavolal. */
    $this->agreedElsewhere = function (string $id): Reply {
        $job = (string) Str::uuid7();
        BlindFake::knows($job, 'id zakázky, které model opsal špatně');

        return Reply::withToolCall(RecordAgreedAppointmentTool::NAME, ['kind' => 'work', 'said' => 'S Malou už jsem domluvený na pátek', 'job_id' => "jobs/{$job}", 'parts' => [['date' => '2026-11-20', 'from_time' => null, 'to_time' => null]]], id: $id);
    };
    /** Tah řemeslníka, ve kterém model odpoví `$replies` a nakonec textem; vrátí výsledky nástrojů v pořadí. @return list<string> */
    $this->turn = function (string $said, Reply ...$replies): array {
        $model = $this->model = TradesmanTurns::ask($this->scene, $said, [...$replies, Reply::withText('Hotovo.')]);
        Turns::drainEvents();

        return array_column(ReplyTurns::results($model), 0);
    };
    /** @return list<array{ProposalStatus, bool}> stav každé karty přesunů a jestli o ní rozhoduje jen řemeslník */
    $this->cards = fn (): array => CompanyContext::run($company->id, fn () => Proposal::query()
        ->where('payload->command->type', MoveAppointmentsCommand::NAME)->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (Proposal $card): array => [$card->status, ($card->payload['command'][CommandCall::ASKED_DESPITE_AGREEMENT] ?? false) === true])->all());
    /** @return list<string> řádky termínů na poslední kartě přesunů, jak je vidí řemeslník */
    $this->rows = fn (): array => array_slice(explode("\n", CompanyContext::run($company->id, fn () => Proposal::query()
        ->where('payload->command->type', MoveAppointmentsCommand::NAME)->orderByDesc('created_at')->orderByDesc('id')->firstOrFail()->payload['text'])), 1, -1);
    /** @return list<Prompt> volání stranou nad slovy řemeslníka v posledním tahu */
    $this->asked = fn (): array => array_values(array_filter($this->model->prompts(), fn (Prompt $prompt): bool => $prompt->purpose === SpokenAbout::PURPOSE));
    /** Kolikrát zavolá model další tah nad jeho rozhovorem. */
    $this->next = function (): int {
        $model = FakeModel::swap([Reply::withText('Dobře.')]);
        TradesmanTurns::run($this->scene);

        return count($model->prompts());
    };
    /** Kolik zpráv zákazníkům odešlo a kolik termínů má nabídnutý nový čas. @return array{int, int} */
    $this->left = fn (): array => [
        TradesmanTurns::outbound($company) - $before,
        CompanyContext::run($company->id, fn () => Appointment::query()->whereIn('replaces_appointment_id', $this->appointments)->where('state', AppointmentState::AwaitingCustomer)->count()),
    ];
});

it('„Příští týden jsem pryč.“: o nikom nic neřekl, zprávy jdou oběma už při zápisu a druhý tah nevznikne', function () {
    [$result] = ($this->turn)('Od středy do pátku jsem pryč.', ($this->absence)());

    expect(($this->cards)())->toBe([[ProposalStatus::Answered, false]])
        ->and(($this->left)())->toBe([2, 2])
        // Výsledek karty dostal tentýž tah jako vstup, další kvůli němu nevznikne.
        ->and(TradesmanTurns::outcomeAnswer($this->scene))->toStartWith(ApprovalWords::BY_AGREEMENT.' Je to hotové. Zpráva s novým časem jde těmto zákazníkům: ')
        ->and(($this->next)())->toBe(0)
        ->and($result)->toContain('Zákazníkům těchto termínů jsem podle dohody o termínech už napsala návrh nového času')->toContain('Je to vyřízené')
        // Hotová věc: o návrhu, čekání ani o kartě výsledek nemluví (živé zkoušky 24. 12. 2026, D).
        ->not->toContain('Navrhla jsem přesun')->not->toContain('nic neodešlo')->not->toContain('ať se rozhodne')->not->toContain('Id pro nástroje');
});

it('„s Novákem už jsem domluvený na pátek“: řekl něco o jednom zákazníkovi, čeká celá karta a neodejde nic ani druhému', function (string $said, array $earlier, string $words) {
    foreach ($earlier as $before) {
        TradesmanTurns::ask($this->scene, $before, [Reply::withText('Dobře.')]);
    }
    ($this->spoken)(ReplyTurns::spokenAbout(false, $words, 1));

    [$result] = ($this->turn)($said, ($this->absence)());
    [$novak, $other] = ($this->rows)();
    $subject = ($this->asked)()[0]->messages[0]->content[0]->text;

    expect(($this->cards)())->toBe([[ProposalStatus::Pending, true]])
        ->and(($this->left)())->toBe([0, 0])
        ->and(CompanyContext::run($this->scene->company->id, fn () => DB::table('absences')->count()))->toBe(1)
        ->and($result)->toContain('Navrhla jsem přesun, zatím se nic nezměnilo a zákazníkům nic neodešlo')->toContain('ať se rozhodne')
        ->toContain('Nikomu z nich sama nepíšu a celý přesun čeká na jeho ano')->toContain('Pouhé ano pošle nový čas i těm, o kterých něco řekl.')
        // Co řekl, stojí na kartě i ve výsledku přímo u jeho termínu, u druhého nic.
        ->toContain($novak)
        ->and($novak)->toContain('teď středa 11. 11. v 9:00')->toEndWith(" K tomu už tu zaznělo: „{$words}“ Pouhé ano i tak pošle tenhle nový čas.")
        ->and($other)->toContain('teď čtvrtek 12. 11. v 10:00')->not->toContain('zaznělo')
        ->and($result)
        // Čeká jeden návrh pro oba, ne jen pro jmenovaného (živá zkouška 24. 12. 2026, P1).
        ->toContain('Je to jeden návrh pro všechny tyhle termíny dohromady (celkem 2)')->toContain('nebo jeho navržený čas někdo zabere, přeskočí se jen ten')
        ->not->toContain('už napsala')
        // Volání dostalo slova řemeslníka z okna rozhovoru, i dřívější zprávu, ve které jméno padlo.
        ->and(($this->asked)())->toHaveCount(1)
        ->and($subject)->toContain($said)->toContain('"current":true')
        ->and(array_filter($earlier, fn (string $before): bool => ! str_contains($subject, $before)))->toBe([])
        ->and(str_contains($subject, '"current":false'))->toBe($earlier !== []);
})->with([
    'jméno v téže zprávě' => ['Od středy do pátku mám dovolenou, s Novákem už jsem domluvený na pátek.', [], 's Novákem už jsem domluvený na pátek'],
    'jméno v dřívější zprávě' => ['Od středy do pátku jsem pryč.', ['S Novákem jsem domluvený na pátek.'], 'S Novákem jsem domluvený na pátek.'],
]);

it('co o zákazníkovi řekl, drží u jeho termínu i karta, kterou přepočítal zápis z dalšího tahu', function (string $day) {
    ($this->spoken)(ReplyTurns::spokenAbout(false, 's Novákem už jsem domluvený', 1));
    ($this->turn)('Od středy do pátku jsem pryč, s Novákem už jsem domluvený.', ($this->absence)());

    ($this->turn)('A ještě tenhle den mám obsazeno.', Reply::withToolCall(RecordBusyTimeTool::NAME, ['date' => $day, 'all_day' => true, 'from_time' => null, 'to_time' => null, CollidingMoves::DECIDED => false], id: 'call_busy'));
    [$novak, $other] = ($this->rows)();

    expect(($this->cards)())->toBe([[ProposalStatus::Withdrawn, true], [ProposalStatus::Pending, true]])
        ->and($novak)->toContain('teď středa 11. 11. v 9:00')->toContain('K tomu už tu zaznělo: „s Novákem už jsem domluvený“')
        ->and($other)->not->toContain('zaznělo')
        ->and(($this->left)())->toBe([0, 0]);
})->with(['den navrženého času' => ['2026-11-16'], 'den jeho termínu' => ['2026-11-11']]);

it('slova, která řemeslník doslova nenapsal, karta v uvozovkách neukáže', function () {
    ($this->spoken)(ReplyTurns::spokenAbout(false, 'S Novákem je domluvený sám.', 1));

    ($this->turn)('Od středy do pátku jsem pryč, s Novákem už jsem domluvený.', ($this->absence)());

    expect(($this->rows)()[0])->toEndWith('K tomuhle zákazníkovi nebo termínu už tu něco zaznělo. Pouhé ano i tak pošle tenhle nový čas.')->not->toContain('domluvený sám');
});

it('zpráva z místnosti zákazníka: volání stranou ví, čí místnost to byla, a pokyn mu to vysvětlí', function () {
    TradesmanTurns::ask($this->scene, 'S ní už jsem domluvený na pátek.', [Reply::withText('Dobře.')], HoldTurns::room($this->scene));
    ($this->spoken)(ReplyTurns::spokenAbout(false, 'S ní už jsem domluvený na pátek.', 1));

    ($this->turn)('Od středy do pátku jsem pryč.', ($this->absence)());
    [$prompt] = ($this->asked)();
    [, $data] = explode("\n", $prompt->messages[0]->content[0]->text, 2);
    ['tradesman_said' => [$inRoom, $now]] = json_decode($data, true, flags: JSON_THROW_ON_ERROR);

    // Zákazník scény nemá jméno: pozná se podle čísla, jak ho Bára ukazuje.
    expect($inRoom)->toMatchArray(['said' => 'S ní už jsem domluvený na pátek.', 'current' => false, 'customer' => '+420 777 123 456'])
        ->and($now)->toMatchArray(['said' => 'Od středy do pátku jsem pryč.', 'current' => true])->not->toHaveKey('customer')
        ->and($data)->not->toContain('is_recipient')
        ->and($prompt->stablePrefix[0]->text)->toContain('customer má jen zpráva napsaná z místnosti nebo u karty toho zákazníka: „s ní“ nebo „jemu“ v ní bez jména znamená tohoto zákazníka.')
        ->and(($this->left)())->toBe([0, 0]);
});

it('„napiš jim, že se ozvu“: řekl něco o všech najednou, čeká celá karta', function () {
    ($this->spoken)(ReplyTurns::spokenAbout(true, 'napiš jim, že se ozvu'));

    [$result] = ($this->turn)('Od středy do pátku jsem nemocný, napiš jim, že se ozvu.', ($this->absence)());

    expect(($this->cards)())->toBe([[ProposalStatus::Pending, true]])
        ->and(($this->left)())->toBe([0, 0])
        ->and(($this->rows)())->each->toContain('K tomu už tu zaznělo: „napiš jim, že se ozvu“')
        ->and($result)->toContain('celý přesun čeká na jeho ano, protože o některém z těch zákazníků')->toContain('ať se rozhodne')->not->toContain('už napsala');
});

it('volání stranou neřekne jasné „o nikom nic neřekl“: čeká celá karta a výsledek netvrdí, že řemeslník něco řekl', function (Reply $verdict) {
    ($this->spoken)($verdict);

    [$result] = ($this->turn)('Od středy do pátku jsem pryč.', ($this->absence)());

    expect(($this->cards)())->toBe([[ProposalStatus::Pending, true]])
        ->and(($this->left)())->toBe([0, 0])
        ->and($result)->toContain('nepovedlo se mi ověřit, jestli o některém z těch zákazníků neřekl něco sám')->toContain('ať se rozhodne')
        ->not->toContain('řekl řemeslník něco sám; co')->not->toContain('zaznělo')->not->toContain('už napsala');
})->with([
    'useknutá odpověď' => [fn () => new Reply([new Text('{"about_all":')], StopReason::MaxTokens)],
    'odpověď mimo schéma' => [fn () => Reply::withText('Nevím.')],
    'verdikt jen o prvním termínu' => [fn () => Reply::withText(json_encode(['about_all' => ['reason' => 'nic', 'said_himself' => false], 'moves' => [['n' => 1, 'reason' => 'nic', 'said_himself' => false]]], JSON_THROW_ON_ERROR))],
    'dvojí verdikt o druhém termínu' => [fn () => Reply::withText(json_encode(['about_all' => ['reason' => 'nic', 'said_himself' => false], 'moves' => [['n' => 1, 'reason' => 'nic', 'said_himself' => false], ['n' => 2, 'reason' => 'nic', 'said_himself' => false], ['n' => 2, 'reason' => 'něco', 'said_himself' => true]]], JSON_THROW_ON_ERROR))],
]);

it('„S Malou už jsem domluvený na pátek, příští týden jsem pryč.“: termín zapisovaný před zápisem nechá kartu čekat a na slova se nikdo neptá', function () {
    $results = ($this->turn)('S Malou už jsem domluvený na pátek, od středy do pátku jsem pryč.', ($this->agreedElsewhere)('call_first'), ($this->absence)());

    expect(($this->cards)())->toBe([[ProposalStatus::Pending, true]])
        ->and(($this->left)())->toBe([0, 0])
        ->and(($this->asked)())->toBe([])
        ->and($results[0])->toContain('Termín se nezapsal.')
        ->and($results[1])->toContain('Nepřítomnost je zapsaná.')->toContain('ať se rozhodne')->not->toContain('už napsala')->not->toContain('Nikomu z nich sama nepíšu');
});

it('nástroj termínů za zápisem v téže odpovědi nechá kartu čekat', function () {
    $together = new Reply([...($this->absence)()->content, ...($this->agreedElsewhere)('call_after')->content], StopReason::ToolCall);

    ($this->turn)('Od středy do pátku jsem pryč, s Malou už jsem domluvený na pátek.', $together);

    expect(($this->cards)())->toBe([[ProposalStatus::Pending, true]])
        ->and(($this->left)())->toBe([0, 0])
        ->and(($this->asked)())->toBe([]);
});

it('nástroj termínů až v odpovědi po zápisu: zprávy odešly už při zápisu (známý okraj, o jeho slovech rozhodlo volání stranou)', function () {
    $results = ($this->turn)('Od středy do pátku jsem pryč, s Malou už jsem domluvený na pátek.', ($this->absence)(), ($this->agreedElsewhere)('call_after'));

    expect(($this->cards)())->toBe([[ProposalStatus::Answered, false]])
        ->and(($this->left)())->toBe([2, 2])
        ->and($results[0])->toContain('už napsala návrh nového času');
});

it('nástroj termínů v dřívějším tahu dohodu nezastaví', function () {
    ($this->turn)('S Malou jsem domluvený na pátek dvacátého.', ($this->agreedElsewhere)('call_earlier'));

    ($this->turn)('Od středy do pátku jsem pryč.', ($this->absence)());

    expect(($this->cards)())->toBe([[ProposalStatus::Answered, false]])
        ->and(($this->left)())->toBe([2, 2]);
});

it('„Příští týden jsem nemocný, napiš jim, že se ozvu.“: vlastní zpráva zákazníkovi v tahu nechá kartu čekat, i když neodešla', function () {
    $write = Reply::withToolCall(WriteCustomerTool::NAME, ['name' => 'Zákazník, kterého evidence nezná', 'text' => 'Jsem nemocný, ozvu se vám.', 'topic' => 'messages'], id: 'call_write');

    $results = ($this->turn)('Od středy do pátku jsem nemocný, napiš jim, že se ozvu.', $write, ($this->absence)());

    expect(($this->cards)())->toBe([[ProposalStatus::Pending, true]])
        ->and(($this->left)())->toBe([0, 0])
        ->and($results[1])->toContain('ať se rozhodne')->not->toContain('už napsala');
});

it('„Ano, pošli jim to a nepřítomnost zapiš.“: jeho ano na čekající kartu zákazníka nechá kartu přesunů čekat', function (bool $ofCustomer, array $cards, array $left) {
    Proposals::registerTestModules();
    // Karta čeká z dřívějška: zpráva zákazníkovi nad jeho místností, nebo věc, která žádného zákazníka nemá.
    $card = $ofCustomer
        ? Proposals::approval($this->scene->company, Proposals::room($this->scene->company, '+420603444555'), text: 'Zákazníkům bych napsala, že se ozveš.')
        : Proposals::id(Proposals::raise($this->scene->company, 'approval', ['text' => 'Mám to zapsat?', 'command' => ['type' => 'test_command', 'input' => []]], $this->scene->workerId, subjectType: 'conversation'));
    Turns::drainEvents();
    Outbound::at('2026-11-09 10:05');
    $said = 'Ano, pošli jim to a nepřítomnost zapiš.';
    $answer = Reply::withToolCall(AnswerCardTool::NAME, ['proposal_id' => $card, 'said' => 'Ano, pošli jim to', 'answer' => ['decision' => 'approve']], id: 'call_answer');

    $results = ($this->turn)($said, $answer, ($this->absence)());

    expect(Proposals::load($this->scene->company, $card)->status)->toBe(ProposalStatus::Answered)
        ->and(($this->cards)())->toBe($cards)
        ->and(($this->left)())->toBe($left)
        ->and(str_contains($results[1], 'ať se rozhodne'))->toBe($ofCustomer)
        ->and(str_contains($results[1], 'už napsala návrh nového času'))->toBe(! $ofCustomer);
})->with([
    'karta zákazníka' => [true, [[ProposalStatus::Pending, true]], [0, 0]],
    'karta bez zákazníka' => [false, [[ProposalStatus::Answered, false]], [2, 2]],
]);

it('v noci zprávy čekají na ráno a výsledek zápisu řekne, kdy odejdou, ne že je Bára už napsala', function () {
    Outbound::at('2026-11-09 22:30');

    [$result] = ($this->turn)('Od středy do pátku jsem pryč.', ($this->absence)());

    expect(($this->cards)())->toBe([[ProposalStatus::Answered, false]])
        ->and(($this->left)()[1])->toBe(2)
        ->and($result)->toContain('připravila zprávu s návrhem nového času, odejde v úterý 10. listopadu v 8:00 (teď je mimo dobu, kdy zákazníkům píšu)')
        ->toContain('navrhla jsem pondělí 16. 11. v 8:00')->toContain('řekni mu, komu jsem jaký čas navrhla a kdy zprávy odejdou.')
        ->not->toContain('už napsala')->not->toContain('ať se rozhodne');
});

it('„Ve čtvrtek nemůžu, zatím jim nepiš.“ bez zápisu: nic se nezapsalo, karta nevznikla a nic neodešlo', function () {
    ($this->turn)('Ve čtvrtek nemůžu, zatím jim nepiš.');

    expect(($this->cards)())->toBe([])
        ->and(($this->left)())->toBe([0, 0])
        ->and(CompanyContext::run($this->scene->company->id, fn () => DB::table('absences')->count() + DB::table('busy_times')->count()))->toBe(0);
});

it('nástroje termínů a zápisu času jsou nástroje řemeslníka se značkou z katalogu, ne ruční seznam', function () {
    $marked = fn (string $marker): array => array_values(array_map(fn (TurnTool $tool): string => $tool->name(), array_filter(app(TurnTools::class)->forMode(AssistantMode::Tradesman), fn (TurnTool $tool): bool => $tool instanceof $marker)));

    expect($marked(ChangesAppointments::class))->toEqualCanonicalizing([
        RecordAgreedAppointmentTool::NAME, RecordAgreedRescheduleTool::NAME, RescheduleAppointmentTool::NAME,
        CancelAppointmentTool::NAME, CancelMistakenAppointmentTool::NAME, OfferAppointmentTool::NAME,
    ])->and($marked(RecordsTakenTime::class))->toEqualCanonicalizing([RecordAbsenceTool::NAME, RecordBusyTimeTool::NAME]);
});
