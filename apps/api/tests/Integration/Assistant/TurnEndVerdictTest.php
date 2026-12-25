<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\Kinds\ConversationAnswer\ConversationAnswerCheck;
use App\Domain\Assistant\Internal\RestoredTurn;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Outgoing\Draft;
use App\Domain\Assistant\Outgoing\Limits;
use App\Domain\Assistant\Outgoing\Malformed;
use App\Domain\Assistant\Outgoing\OutgoingChannel;
use App\Domain\Assistant\Outgoing\OutgoingText;
use App\Domain\Assistant\Outgoing\Tally;
use App\Domain\Assistant\Outgoing\TurnEndVerdict;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Tools\AttemptFailure;
use App\Domain\Assistant\TurnEnd;
use App\Domain\Assistant\TurnFinish;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Outbound;

/*
 * Text na konci tahu přes šev odchozího textu (#1717): verdikt nad koncem tahu, ne nad voláním nástroje, převedený
 * na to, co potřebuje režim ({@see TurnEndVerdict}), s kanálem testu a počtem vrácených odpovědí `$returned`:
 *
 * | Situace | Režim dostane |
 * |---|---|
 * | kontrola nic nenajde | text návrhu |
 * | nález s dalším pokusem | vrácení odpovědi s výtkou kanálu |
 * | poslední nález | zálohu kanálu |
 * | tah už vrátil dvě odpovědi z jiného důvodu | kontrola běží: bez nálezu text návrhu, s nálezem zálohu kanálu |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Turns::registerTestModules();
    Queue::fake();
    $company = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($company);
    $this->turn = app(TurnJournal::class)->start($company->id, AssistantMode::Customer, RoomTurnSubject::NAME, $customer['room'], null, $customer['input'], 'test')
        ?? throw new LogicException('Tah nevznikl.');
});

afterEach(fn () => Turns::repairInserts());

/** Kanál testu: nálezy 2, pokusy jsou vrácené odpovědi tahu `$returned`. */
function turnEndChannel(int $returned): OutgoingChannel
{
    return new readonly class($returned) implements OutgoingChannel
    {
        public function __construct(private int $returned) {}

        public function name(): string
        {
            return 'test_turn_end';
        }

        public function checkKind(): string
        {
            return ConversationAnswerCheck::NAME;
        }

        public function limits(): Limits
        {
            return new Limits(2, 1, '', endsTurn: true);
        }

        public function tally(): Tally
        {
            return new readonly class($this->returned) implements Tally
            {
                public function __construct(private int $returned) {}

                public function count(AssistantTurn $turn, AttemptFailure $failure): int
                {
                    return $failure === AttemptFailure::Finding ? $this->returned : 0;
                }
            };
        }

        public function unsent(): string
        {
            return 'Odpověď neodešla';
        }

        public function finding(string $listed): Malformed
        {
            return new Malformed("Výtka: {$listed}");
        }

        public function replayed(): string
        {
            return 'Přehráno.';
        }

        public function checks(RestoredTurn $restored, Draft $draft): bool
        {
            return true;
        }

        public function evidence(RestoredTurn $restored, Draft $draft): array
        {
            return ['text' => $draft->text];
        }

        public function fallback(AssistantTurn $turn, Draft $draft): string
        {
            return 'Záloha kanálu.';
        }
    };
}

function turnEndVerdict(AssistantTurn $turn, int $returned): string|TurnFinish
{
    $end = new TurnEnd($turn, new TurnInputs([], null), Reply::withText('Dluží ti 9 000 Kč.'), $returned);
    $channel = turnEndChannel($returned);
    $draft = new Draft('Dluží ti 9 000 Kč.', 'Dluží ti 9 000 Kč.');

    return TurnEndVerdict::of(app(OutgoingText::class)->judge($channel, $end, fn () => $draft));
}

it('kontrola nic nenajde: režim dostane text návrhu', function () {
    $model = FakeModel::swap([ReplyTurns::checkPasses()]);

    expect(turnEndVerdict($this->turn, 0))->toBe('Dluží ti 9 000 Kč.')
        ->and(array_column($model->prompts(), 'purpose'))->toBe([ConversationAnswerCheck::NAME])
        ->and(ReplyTurns::checkInput($model->prompts()[0]))->toBe(['text' => 'Dluží ti 9 000 Kč.']);
});

it('nález s dalším pokusem: odpověď se vrátí Báře s výtkou kanálu', function () {
    FakeModel::swap([ReplyTurns::checkFinds('9 000 Kč')]);

    $finish = turnEndVerdict($this->turn, 0);

    expect($finish)->toBeInstanceOf(TurnFinish::class)
        ->and($finish->retry)->toStartWith('Výtka: „9 000 Kč“');
});

it('poslední nález: režim dostane zálohu kanálu', function () {
    FakeModel::swap([ReplyTurns::checkFinds('9 000 Kč')]);

    expect(turnEndVerdict($this->turn, 1))->toBe('Záloha kanálu.');
});

it('po dvou vrácených odpovědích z jiného důvodu se návrh pořád kontroluje: bez nálezu odejde, s nálezem záloha', function (bool $found, string $expected) {
    $model = FakeModel::swap([$found ? ReplyTurns::checkFinds('9 000 Kč') : ReplyTurns::checkPasses()]);

    expect(turnEndVerdict($this->turn, 2))->toBe($expected)
        ->and(array_column($model->prompts(), 'purpose'))->toBe([ConversationAnswerCheck::NAME]);
})->with(['bez nálezu' => [false, 'Dluží ti 9 000 Kč.'], 's nálezem' => [true, 'Záloha kanálu.']]);
