<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\Kinds\CustomerReply\CustomerReplyCheck;
use App\Domain\Assistant\Decisions\Execute\ExecuteDecision;
use App\Domain\Assistant\Gate\GateVerdict;
use App\Domain\Assistant\Internal\RestoredTurn;
use App\Domain\Assistant\Internal\ToolStepJournal;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Outgoing\Draft;
use App\Domain\Assistant\Outgoing\Limits;
use App\Domain\Assistant\Outgoing\Malformed;
use App\Domain\Assistant\Outgoing\OutgoingChannel;
use App\Domain\Assistant\Outgoing\OutgoingText;
use App\Domain\Assistant\Outgoing\Tally;
use App\Domain\Assistant\Outgoing\Verdict;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Tools\AttemptFailure;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKind;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKinds;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\TurnEnd;
use App\Domain\Units\Money\StatesMoney;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Outbound;

/*
 * Šev odchozího textu (#1737) přes jeho rozhraní, s kanálem testu a počítadlem pokusů v paměti:
 *
 * | Situace | Verdikt |
 * |---|---|
 * | kontrola nic nenajde | projde návrh, kontrola dostane podklady kanálu pod jeho druhem |
 * | nález, který opakování kontroly nepotvrdí (#2381) | projde návrh, i na poslední pokus |
 * | nález u textu o penězích (#2381) | neprojde, kontrola se neopakuje |
 * | nález, který opakování potvrdí (#2381) | neprojde; obě volání dostala týž vstup a platí verdikt druhého |
 * | opakování kontroly selže (#2381) | výjimka jako u první kontroly, nic neodejde |
 * | kanál kontrolu nechce | projde bez kontroly |
 * | nález s dalším pokusem | chyba se slovy kanálu a novým čtením, druh nález |
 * | formální chyba | chyba s výzvou cesty, druh formální, kontrola se nevolá |
 * | strop brány | nález bez kontroly |
 * | poslední nález | vyčerpané pokusy s důvodem, bez výzvy, konec tahu podle kanálu, záloha kanálu |
 * | pokusy už došly | návrh se neskládá, vyčerpané pokusy |
 * | obnovený tah přehrává volání s výsledkem | návrh se neskládá ani nekontroluje, další pokus |
 * | odmítnutí cesty | projde beze změny, do pokusů se nepočítá |
 * | hotový text nástroje s nevyplněným místem `{klíč:n}` (#2168) | formální chyba se slovy kanálu a místem, kontrola se nevolá; text na konci tahu a návrh nad stropem brány se tím neřídí |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Turns::registerTestModules();
    Queue::fake();
    $company = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($company);
    $this->turn = app(TurnJournal::class)->start($company->id, AssistantMode::Customer, RoomTurnSubject::NAME, $customer['room'], null, $customer['input'], 'test')
        ?? throw new LogicException('Tah nevznikl.');
    $this->run = new ToolRun($this->turn, "turn:{$this->turn->id}:1:0", Actor::assistant($company->id));
});

afterEach(fn () => Turns::repairInserts());

/**
 * Kanál testu: nálezy 2, formální 3, počítadlo v paměti s počty `$spent`.
 *
 * @param  array<string, int>  $spent  počet neúspěchů podle druhu ({@see AttemptFailure})
 */
function outgoingChannel(array $spent = [], bool $endsTurn = true, bool $checks = true): OutgoingChannel
{
    return new readonly class($spent, $endsTurn, $checks) implements OutgoingChannel
    {
        /** @param  array<string, int>  $spent */
        public function __construct(private array $spent, private bool $endsTurn, private bool $checks) {}

        public function name(): string
        {
            return 'test_channel';
        }

        public function checkKind(): string
        {
            return CustomerReplyCheck::NAME;
        }

        public function limits(): Limits
        {
            return new Limits(2, 3, 'Pokusy došly.', $this->endsTurn);
        }

        public function tally(): Tally
        {
            return new readonly class($this->spent) implements Tally
            {
                /** @param  array<string, int>  $spent */
                public function __construct(private array $spent) {}

                public function count(AssistantTurn $turn, AttemptFailure $failure): int
                {
                    return $this->spent[$failure->value] ?? 0;
                }
            };
        }

        public function unsent(): string
        {
            return 'Zpráva neodešla';
        }

        public function finding(string $listed): Malformed
        {
            return OutgoingText::reread('Zpráva neodešla', $listed);
        }

        public function replayed(): string
        {
            return OutgoingText::rewrite('Zpráva neodešla');
        }

        public function checks(RestoredTurn $restored, Draft $draft): bool
        {
            return $this->checks;
        }

        public function evidence(RestoredTurn $restored, Draft $draft): array
        {
            return ['reply' => $draft->written, ...$draft->basis];
        }

        public function fallback(AssistantTurn $turn, Draft $draft): string
        {
            return 'Záloha kanálu.';
        }
    };
}

function outgoingDraft(bool $aboveGate = false, bool $money = false): Draft
{
    return new Draft('Přijedeme ve středu.', 'Přijedeme {claim:1}.', [['kind' => 'slot']], ['facts' => []], $aboveGate, $money);
}

function outgoingJudge(ToolRun $run, OutgoingChannel $channel, Malformed|Closure $draft): Verdict
{
    return app(OutgoingText::class)->judge($channel, $run, $draft);
}

it('kontrola nic nenajde: návrh projde a kontrola dostala podklady kanálu pod jeho druhem', function () {
    $model = FakeModel::swap([ReplyTurns::checkPasses()]);
    $draft = outgoingDraft();

    $verdict = outgoingJudge($this->run, outgoingChannel(), fn () => $draft);

    expect($verdict->draft)->toBe($draft)
        ->and($verdict->outcome)->toBeNull()
        ->and(ReplyTurns::checkCalls($model))->toHaveCount(1)
        ->and(ReplyTurns::checkInput(ReplyTurns::checkCalls($model)[0]))->toBe(['reply' => 'Přijedeme {claim:1}.', 'facts' => []]);
});

it('nález, který nezávislé opakování kontroly nepotvrdí: návrh projde, i když je to poslední pokus (#2381)', function () {
    BlindFake::scriptedRepeats();
    $model = FakeModel::swap([ReplyTurns::checkFinds('Přijedeme'), ReplyTurns::checkPasses()]);
    $draft = outgoingDraft();

    $verdict = outgoingJudge($this->run, outgoingChannel(['finding' => 1]), fn () => $draft);

    expect($verdict->draft)->toBe($draft)
        ->and($verdict->outcome)->toBeNull()
        ->and($model->remaining())->toBe(0);
});

it('text o penězích: nález platí rovnou, kontrola se neopakuje a návrh neprojde (#2381)', function () {
    BlindFake::scriptedRepeats();
    $model = FakeModel::swap([ReplyTurns::checkFinds('Přijedeme'), ReplyTurns::checkPasses()]);

    $verdict = outgoingJudge($this->run, outgoingChannel(), fn () => outgoingDraft(money: true));

    expect($verdict->draft)->toBeNull()
        ->and($verdict->outcome()->failure)->toBe(AttemptFailure::Finding)
        ->and($verdict->outcome()->text)->toStartWith('Zpráva neodešla, tohle v ní nemá oporu: „Přijedeme“')
        ->and($model->remaining())->toBe(1);
});

it('o penězích mluví tvrzení o ceně, nabídce, faktuře a předané slevě (#2381)', function () {
    $money = array_filter(app(ClaimKinds::class)->all(), fn (ClaimKind $kind): bool => $kind instanceof StatesMoney);

    expect(array_values(array_map(fn (ClaimKind $kind): string => $kind->name(), $money)))
        ->toEqualCanonicalizing(['price', 'quote', 'invoice', 'invoice_lines', 'relayed_discount']);
});

it('nález, který opakování potvrdí: návrh neprojde, opakování dostalo totéž co první kontrola a výtka je z něj (#2381)', function () {
    BlindFake::scriptedRepeats();
    $model = FakeModel::swap([ReplyTurns::checkFinds('Přijedeme'), ReplyTurns::checkFinds('ve středu'), ReplyTurns::checkPasses()]);

    $verdict = outgoingJudge($this->run, outgoingChannel(), fn () => outgoingDraft());
    [$first, $repeat] = ReplyTurns::checkCalls($model);

    expect($verdict->draft)->toBeNull()
        ->and($verdict->outcome()->failure)->toBe(AttemptFailure::Finding)
        ->and($verdict->outcome()->text)->toStartWith('Zpráva neodešla, tohle v ní nemá oporu: „ve středu“')
        ->and($verdict->outcome()->text)->not->toContain('„Přijedeme“')
        ->and($repeat)->toEqual($first)
        // Opakování je nejvýš jedno: třetí verdikt nikdo nevyzvedl.
        ->and($model->remaining())->toBe(1);
});

it('opakování kontroly selže: výjimka jako u první kontroly, nic neprojde (#2381)', function () {
    BlindFake::scriptedRepeats();
    FakeModel::swap([ReplyTurns::checkFinds('Přijedeme'), fn () => throw ModelFailed::because('Výpadek poskytovatele.')]);

    expect(fn () => outgoingJudge($this->run, outgoingChannel(), fn () => outgoingDraft()))->toThrow(ModelFailed::class);
});

it('kanál kontrolu nechce: návrh projde bez kontrolního volání', function () {
    $model = FakeModel::swap([]);

    $verdict = outgoingJudge($this->run, outgoingChannel(checks: false), fn () => outgoingDraft());

    expect($verdict->draft)->not->toBeNull()
        ->and($model->prompts())->toBe([]);
});

it('nález s dalším pokusem: chyba začíná slovy kanálu, vede k novému čtení a nese druh nález', function () {
    FakeModel::swap([ReplyTurns::checkFinds('Přijedeme')]);

    $outcome = outgoingJudge($this->run, outgoingChannel(), fn () => outgoingDraft())->outcome();

    expect($outcome->isError)->toBeTrue()
        ->and($outcome->endsTurn)->toBeFalse()
        ->and($outcome->failure)->toBe(AttemptFailure::Finding)
        ->and($outcome->text)->toStartWith('Zpráva neodešla, tohle v ní nemá oporu: „Přijedeme“')
        ->and($outcome->text)->toEndWith(OutgoingText::REREAD);
});

it('formální chyba předem i ze skládání: výzva cesty, druh formální, kontrola se nevolá', function (bool $lazy) {
    $model = FakeModel::swap([]);
    $malformed = new Malformed('Oprav zástupná místa.', 'Zástupná místa nesedí.');

    $outcome = outgoingJudge($this->run, outgoingChannel(['finding' => 1]), $lazy ? fn () => $malformed : $malformed)->outcome();

    expect($outcome->text)->toBe('Oprav zástupná místa.')
        ->and($outcome->failure)->toBe(AttemptFailure::Formal)
        ->and($outcome->endsTurn)->toBeFalse()
        ->and($model->prompts())->toBe([]);
})->with(['předem' => [false], 'ze skládání' => [true]]);

it('strop brány je nález bez kontrolního volání', function () {
    $model = FakeModel::swap([]);

    $outcome = outgoingJudge($this->run, outgoingChannel(), fn () => outgoingDraft(aboveGate: true))->outcome();

    expect($outcome->text)->toBe('Zpráva neodešla'.OutgoingText::REWRITE)
        ->and($outcome->failure)->toBe(AttemptFailure::Finding)
        ->and($model->prompts())->toBe([]);
});

it('posledním nálezem pokusy došly: věta kanálu s důvodem bez výzvy, konec tahu podle kanálu a záloha kanálu', function (bool $endsTurn) {
    FakeModel::swap([ReplyTurns::checkFinds('Přijedeme')]);

    $verdict = outgoingJudge($this->run, outgoingChannel(['finding' => 1], $endsTurn), fn () => outgoingDraft());

    expect($verdict->outcome()->text)->toStartWith('Pokusy došly. Zpráva neodešla, tohle v ní nemá oporu')
        ->and($verdict->outcome()->text)->not->toContain('zavolej')
        ->and($verdict->outcome()->isError)->toBeTrue()
        ->and($verdict->outcome()->endsTurn)->toBe($endsTurn)
        ->and($verdict->outcome()->failure)->toBe(AttemptFailure::Finding)
        ->and($verdict->fallback)->toBe('Záloha kanálu.');
})->with(['tah končí' => [true], 'tah jde dál' => [false]]);

it('posledním formálním neúspěchem pokusy došly: věta kanálu s důvodem, bez zálohy', function () {
    $verdict = outgoingJudge($this->run, outgoingChannel(['formal' => 2]), new Malformed('Oprav to.', 'Nesedí to.'));

    expect($verdict->outcome()->text)->toBe('Pokusy došly. Nesedí to.')
        ->and($verdict->outcome()->endsTurn)->toBeTrue()
        ->and($verdict->outcome()->failure)->toBe(AttemptFailure::Formal)
        ->and($verdict->fallback)->toBeNull();
});

it('pokusy jednoho druhu už došly: návrh se neskládá a Bára dostane jen větu o vyčerpaných pokusech', function (string $kind, int $count) {
    $model = FakeModel::swap([]);

    $verdict = outgoingJudge($this->run, outgoingChannel([$kind => $count], endsTurn: false), fn () => throw new LogicException('Návrh se skládat nemá.'));

    expect($verdict->outcome()->text)->toBe('Pokusy došly.')
        ->and($verdict->outcome()->endsTurn)->toBeFalse()
        ->and($model->prompts())->toBe([]);
})->with(['nálezy' => ['finding', 2], 'formální' => ['formal', 3]]);

it('obnovený tah přehrává volání, které výsledek už má: návrh se neskládá ani nekontroluje a Bára má další pokus', function () {
    $model = FakeModel::swap([]);
    $call = new ToolCall('call_reply', 'reply_customer', json_encode(['text' => 'Přijedeme.'], JSON_THROW_ON_ERROR));
    $steps = app(ToolStepJournal::class);
    $steps->recordVerdict($this->turn, 1, 0, $call, new GateVerdict(ExecuteDecision::NAME));
    $steps->recordResult($this->turn, 1, 0, $call, ToolOutcome::error('Zpráva neodešla.')->failedAs(AttemptFailure::Finding), 0);

    $outcome = outgoingJudge($this->run, outgoingChannel(['finding' => 1]), fn () => throw new LogicException('Návrh se skládat nemá.'))->outcome();

    expect($outcome->text)->toBe('Zpráva neodešla'.OutgoingText::REWRITE)
        ->and($outcome->failure)->toBeNull()
        ->and($model->prompts())->toBe([]);
});

it('obnovený tah přehrává formální chybu známou předem: nepočítá se znovu, Bára má další pokus', function () {
    $call = new ToolCall('call_reply', 'reply_customer', json_encode(['text' => 'Přijedeme.'], JSON_THROW_ON_ERROR));
    $steps = app(ToolStepJournal::class);
    $steps->recordVerdict($this->turn, 1, 0, $call, new GateVerdict(ExecuteDecision::NAME));
    $steps->recordResult($this->turn, 1, 0, $call, ToolOutcome::error('Oprav to.')->failedAs(AttemptFailure::Formal), 0);

    // Počítadlo už to volání má: druhá formální chyba z tří; započítat ho znovu by pokusy vyčerpalo.
    $outcome = outgoingJudge($this->run, outgoingChannel(['formal' => 2]), new Malformed('Oprav to.', 'Nesedí to.'))->outcome();

    expect($outcome->text)->toBe('Zpráva neodešla'.OutgoingText::REWRITE)
        ->and($outcome->endsTurn)->toBeFalse()
        ->and($outcome->failure)->toBeNull();
});

it('posledním nálezem stropu brány pokusy došly: záloha kanálu nejde, text má nedoplněná zástupná místa', function () {
    $verdict = outgoingJudge($this->run, outgoingChannel(['finding' => 1]), fn () => outgoingDraft(aboveGate: true));

    expect($verdict->outcome()->text)->toBe('Pokusy došly. Zpráva neodešla.')
        ->and($verdict->fallback)->toBeNull();
});

it('výsledek cesty projde beze změny; bez druhu je nález, odmítnutí nese svůj druh (#2051)', function (?AttemptFailure $kind, AttemptFailure $counted) {
    $outcome = ToolOutcome::error('Tady není zákazník.');
    $outcome = $kind === null ? $outcome : $outcome->failedAs($kind);

    $verdict = outgoingJudge($this->run, outgoingChannel(), fn () => $outcome);

    expect($verdict->outcome())->toBe($outcome)
        ->and(AttemptFailure::of($verdict->outcome()->failure?->value))->toBe($counted);
})->with([
    'bez druhu' => [null, AttemptFailure::Finding],
    'odmítnutí' => [AttemptFailure::Refusal, AttemptFailure::Refusal],
    'formální' => [AttemptFailure::Formal, AttemptFailure::Formal],
]);

it('nevyplněné místo v hotovém textu nástroje: formální chyba se slovy kanálu, kontrola se nevolá a po posledním pokusu zbude důvod', function (string $place) {
    $model = FakeModel::swap([]);
    $draft = fn () => new Draft("Pan Hájek přijde {$place}.", "Pan Hájek přijde {$place}.");

    $outcome = outgoingJudge($this->run, outgoingChannel(), $draft)->outcome();
    $last = outgoingJudge($this->run, outgoingChannel(['formal' => 2]), $draft);

    expect($outcome->text)->toBe("Zpráva neodešla: v textu zůstalo místo {$place}, které tenhle nástroj nevyplňuje, a člověk by ho dostal doslova. Napiš text bez něj, podle popisu nástroje, a zavolej nástroj znovu.")
        ->and($outcome->failure)->toBe(AttemptFailure::Formal)
        ->and($last->outcome()->text)->toBe("Pokusy došly. Zpráva neodešla: v textu zůstalo nevyplněné místo {$place}.")
        ->and($last->fallback)->toBeNull()
        ->and($model->prompts())->toBe([]);
})->with([
    'čas' => ['{time:1}'], 'tvrzení' => ['{claim:2}'], 'součet' => ['{total:10}'],
    // Nepřesný tvar cizího klíče by zákazník dostal doslova stejně (review #2168 S1).
    'bez čísla' => ['{time}'], 'mezera před číslem' => ['{time: 1}'], 'mezery u závorek' => ['{ time : 1 }'], 'nula' => ['{time:0}'],
    'dvojtečka bez čísla' => ['{time:}'], 'n z popisu nástroje' => ['{claim:n}'], 'číslo v klíči' => ['{time_1}'], 'česky' => ['{čas:1}'], 'česky bez čísla' => ['{čas}'],
]);

it('složené závorky, které tvar místa nemají, jsou běžný text a zpráva projde', function (string $braces) {
    FakeModel::swap([]);

    expect(outgoingJudge($this->run, outgoingChannel(checks: false), fn () => new Draft("Deska {$braces} je skladem.", ''))->draft)->not->toBeNull();
})->with([
    'víc slov' => ['{viz příloha}'], 'výčet' => ['{bílá, šedá}'], 'rozměr' => ['{120 x 60}'], 'číslo' => ['{2}'], 'hodina' => ['{8:00}'],
    'slovo za dvojtečkou' => ['{barva: bílá}'], 'prázdné' => ['{}'], 'kulaté závorky' => ['(time:1)'],
]);

it('místa hlídá šev jen v textu nástroje: text na konci tahu a návrh nad stropem brány se tím neřídí', function () {
    FakeModel::swap([]);
    $channel = outgoingChannel(checks: false);
    $end = new TurnEnd($this->turn, new TurnInputs([], null), Reply::withText('Napsala jsem jí „{time:1}“.'), 0);

    expect(app(OutgoingText::class)->judge($channel, $end, fn () => new Draft('Napsala jsem jí „{time:1}“.', ''))->draft)->not->toBeNull()
        // Návrh nad stropem brány má místa nedoplněná záměrně a zůstává nálezem, ne formální chybou.
        ->and(outgoingJudge($this->run, $channel, fn () => new Draft('Přijedeme {claim:1}.', 'Přijedeme {claim:1}.', aboveGate: true))->outcome()->failure)->toBe(AttemptFailure::Finding);
});
