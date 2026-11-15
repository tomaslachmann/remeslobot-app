<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionsServiceProvider;
use App\Domain\Actions\Actor;
use App\Domain\Actions\HardLimit;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\TurnFailed;
use App\Domain\Steps\AssistantStep;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTestMode;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WriteNote;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Rooms;

/*
 * Šev 1 (#291): příkaz, který Bára v tahu poslala a `Actions::run` ho odmítl, je v deníku krok „zahodila“
 * (zakladatel 10. 11. 2026: „Krok při odmítnutí“). Krok má místo v rozhovoru toho, za koho Bára v tahu
 * jednala, takže ho vidí jen on; bez člena (rozhovor se zákazníkem) jedná za vlastníka firmy. Tah s fake
 * modelem jde skutečným jádrem, kroky tahu se zapisují mimo transakci testu, proto čistá databáze.
 */
uses(CleanDatabase::class);

beforeEach(function () {
    Turns::registerTestModules();
    ['token' => $this->token, 'company' => $this->company] = CompanyDetailsApi::owner($this);
    $this->firm = Companies::find($this->company);
    ['token' => $this->colleagueToken, 'user' => $this->colleague] = CompanyDetailsApi::owner($this);
    Companies::addMember($this->firm, $this->colleague, 'member');
    // Testovací režim řemeslníka bere vstupy z kanálu `phone` (vzkaz z hovoru), zákazník je tam taky.
    $this->room = (string) Rooms::hiddenCall($this->firm, 'call-1', 'Vzkaz: kape mi baterie.')->roomId;
});

afterEach(fn () => Turns::repairInserts());

/** @return list<array<string, mixed>> */
function rejectedCallRows(mixed $test, ?string $token = null, ?string $company = null): array
{
    return $test->withToken($token ?? $test->token)->getJson('/api/companies/'.($company ?? $test->company).'/drawer/steps')->assertOk()->json('items');
}

/** Pevná hranice odmítne každý zápis poznámky. */
function refuseNoteWrites(): void
{
    $limit = new class implements HardLimit
    {
        public function check(Actor $actor, Action $action): ?string
        {
            return $action instanceof WriteNote ? 'Poznámky teď ne.' : null;
        }
    };
    app()->bind('test.note_limit', fn () => $limit);
    app()->tag('test.note_limit', ActionsServiceProvider::HARD_LIMITS);
}

/**
 * Místa kroků v rozhovorech firmy (čte vlastník schématu, mimo RLS): čí rozhovor a tah, který záznam zapsal.
 *
 * @return list<array{string, string|null}>
 */
function rejectedCallEntries(mixed $test): array
{
    return DB::connection(Connections::OWNER)->table('conversation_entries')->where('company_id', $test->firm->id)->where('kind', 'step_ref')
        ->get()->map(fn (object $entry) => [$entry->user_id, $entry->turn_id])->all();
}

/**
 * Tah, ve kterém Bára zavolá zápis poznámky s textem `$note`. Vynucenou odpověď (#1070) dostane jen vynucovaný
 * režim ({@see ReplyTurns::forcedFailsFor()}); kdyby ji chtěl tah řemeslníka, scénář modelu dojde a test spadne.
 */
function rejectedCallTurn(mixed $test, string $note, AssistantMode $mode): void
{
    FakeModel::swap([Reply::withToolCall('write_note', ['text' => $note], id: 'call_note'), Reply::withText('Dám vědět.'), ...ReplyTurns::forcedFailsFor($mode)]);
    Turns::run($test->firm, $test->room, $mode);
}

it('odmítnutý příkaz z tahu kolegy je „zahodila“ s výsledkem příkazu jen v jeho deníku', function () {
    TradesmanTestMode::$actsFor = $this->colleague->id;

    rejectedCallTurn($this, WriteNote::REJECTED, AssistantMode::Tradesman);
    $rows = rejectedCallRows($this, $this->colleagueToken);
    $step = CompanyContext::run($this->firm->id, fn () => AssistantStep::query()->sole());

    expect($rows)->toHaveCount(1)
        ->and($rows[0])->toMatchArray(['kind' => 'discarded', 'command' => null, 'command_outcome' => 'rejected', 'proposal' => null, 'message' => null])
        ->and($step->result)->toEqual(['outcome' => 'rejected', 'reason' => 'Poznámku teď nejde zapsat.', 'tool' => 'write_note'])
        ->and($step->turn_id)->toBe(Turns::all($this->firm)[0]->id)
        // Místo v rozhovoru kolegy nese jeho tah: záznam v aplikaci nahradí průběžný text toho tahu.
        ->and(rejectedCallEntries($this))->toBe([[$this->colleague->id, Turns::all($this->firm)[0]->id]])
        ->and(rejectedCallRows($this))->toBe([]);
});

it('odmítnutý příkaz z rozhovoru se zákazníkem vidí vlastník, za kterého Bára jedná; kolega ani jiná firma ne', function () {
    ['token' => $otherToken, 'company' => $other] = CompanyDetailsApi::owner($this);

    $this->room = (string) Rooms::sms($this->firm, '+420777123456', 'Kape mi baterie.')->roomId;

    rejectedCallTurn($this, WriteNote::REJECTED, AssistantMode::Customer);

    $entries = rejectedCallEntries($this);

    // Vlastník v tom tahu nemluvil: místo kroku v jeho rozhovoru tah nemá.
    expect(array_column(rejectedCallRows($this), 'command_outcome'))->toBe(['rejected'])
        ->and($entries)->toHaveCount(1)
        ->and($entries[0][1])->toBeNull()
        ->and($entries[0][0])->not->toBe($this->colleague->id)
        ->and(rejectedCallRows($this, $this->colleagueToken))->toBe([])
        ->and(rejectedCallRows($this, $otherToken, $other))->toBe([]);
});

it('provedený příkaz krok „zahodila“ nemá', function () {
    TradesmanTestMode::$actsFor = $this->colleague->id;

    rejectedCallTurn($this, 'Zavolat kvůli kotli', AssistantMode::Tradesman);

    expect(WriteNote::$executed)->toBe(['Zavolat kvůli kotli'])
        ->and(rejectedCallRows($this, $this->colleagueToken))->toBe([]);
});

it('příkaz odmítnutý pevnou hranicí je „zahodila“ s výsledkem rejected_hard_limit', function () {
    TradesmanTestMode::$actsFor = $this->colleague->id;
    refuseNoteWrites();

    rejectedCallTurn($this, 'Zavolat kvůli kotli', AssistantMode::Tradesman);
    $step = CompanyContext::run($this->firm->id, fn () => AssistantStep::query()->sole());

    expect(WriteNote::$executed)->toBe([])
        ->and($step->result)->toEqual(['outcome' => 'rejected_hard_limit', 'reason' => 'Poznámky teď ne.', 'tool' => 'write_note'])
        ->and(array_column(rejectedCallRows($this, $this->colleagueToken), 'command_outcome'))->toBe(['rejected_hard_limit']);
});

it('obnovený tah po pádu před zápisem výsledku krok nezdvojí ani nespadne na klíči: zůstane první odmítnutí a tah doběhne', function () {
    TradesmanTestMode::$actsFor = $this->colleague->id;
    $model = FakeModel::swap([Reply::withToolCall('write_note', ['text' => WriteNote::REJECTED], id: 'call_note'), Reply::withText('Dám vědět.')]);
    Turns::breakInserts('assistant_turn_steps', 'tool_result');

    expect(fn () => Turns::run($this->firm, $this->room, AssistantMode::Tradesman))->toThrow(TurnFailed::class);
    $first = CompanyContext::run($this->firm->id, fn () => AssistantStep::query()->sole());

    Turns::repairInserts();
    // Krok najde klíč, ne pojistka `report`: obnova žádnou chybu nehlásí.
    Exceptions::fake();
    Turns::run($this->firm, $this->room, AssistantMode::Tradesman);
    $steps = CompanyContext::run($this->firm->id, fn () => AssistantStep::query()->get()->all());

    Exceptions::assertNothingReported();
    expect($steps)->toHaveCount(1)
        ->and($steps[0]->id)->toBe($first->id)
        ->and($steps[0]->action_invocation_id)->toBe($first->action_invocation_id)
        ->and(Turns::all($this->firm)[0]->state)->toBe('done')
        ->and($model->remaining())->toBe(0)
        ->and(array_column(rejectedCallRows($this, $this->colleagueToken), 'id'))->toBe([$first->id]);
});

it('selhání zápisu kroku tah nezastaví: chyba se nahlásí a tah doběhne bez kroku', function () {
    TradesmanTestMode::$actsFor = $this->colleague->id;
    Turns::breakInserts('assistant_steps', 'discarded');
    Exceptions::fake();

    rejectedCallTurn($this, WriteNote::REJECTED, AssistantMode::Tradesman);

    Exceptions::assertReported(QueryException::class);
    expect(Turns::all($this->firm)[0]->state)->toBe('done')
        ->and(CompanyContext::run($this->firm->id, fn () => AssistantStep::query()->count()))->toBe(0);
});
