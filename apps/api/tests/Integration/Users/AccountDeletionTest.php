<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Company\Actions\SwitchReducedMode;
use App\Domain\Company\CompanyMode;
use App\Domain\Company\ReducedMode\Reasons\PaymentFailed\PaymentFailedReason;
use App\Domain\Email\Drivers\EmailDriver;
use App\Domain\Email\Drivers\Fake\FakeEmailSender;
use App\Domain\Email\EmailMessage;
use App\Domain\Exports\Actions\FinishExport;
use App\Domain\Exports\Actions\StartExport;
use App\Domain\Exports\BuildExport;
use App\Domain\Exports\CompanyExport;
use App\Domain\Proposals\Commands\AccountDeletion\RaiseCardAfterExport;
use App\Domain\Proposals\ProposalSignature;
use App\Domain\Rooms\Channels\DispatchResult;
use App\Domain\Subscriptions\Actions\RecordPeriodPayment;
use App\Domain\Subscriptions\Gateways\Fake\FakeGateway;
use App\Domain\Subscriptions\Periods\Month\MonthlyBilling;
use App\Domain\Users\AccessTokens;
use App\Domain\Users\Actions\RegisterSigningKey;
use App\Domain\Users\Deletion\AccountDeletion;
use App\Domain\Users\Deletion\AccountDeletionChanged;
use App\Domain\Users\Deletion\EmailAccountDeletion;
use App\Domain\Users\Devices\OwnDevices;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use App\Support\Tenancy\UserContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AppProcess;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\Proposals;
use Tests\Support\Signatures\DeviceKey;
use Tests\Support\Subscriptions;
use Tests\Support\Users\SignIns;

/*
 * Smazání účtu z obrazovky Účet a ochranná lhůta (#323, story #72) přes API: karta, žádost s podpisem, e-mail s datem,
 * úsporný režim firmy a obnovení po přihlášení. Kartu od Báry a čekání na export ověřuje `ProposeAccountDeletionToolTest`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „Smazat účet“ v Účtu | tatáž karta jako od Báry; opakovaně jedna |
 * | „Smazat účet“ s daty ke stažení | karta zatím není, export běží |
 * | souhlas s podpisem | token neplatí, e-mail s datem, firma v úsporném režimu |
 * | přihlášení v lhůtě | karta „Obnovit účet?“ s datem a `erase_at` v `/me` |
 * | souhlas s obnovením | účet i firma jako dřív, další přihlášení nic nenabídne |
 * | odmítnuté obnovení | účet zůstává ke smazání, další přihlášení kartu nabídne znovu |
 * | přihlášení po lhůtě | karta obnovení nevznikne |
 * | e-mail poskytovatel nepřijal, nebo se neví | úloha se zopakuje |
 * | přihlášení souběžné se žádostí | odhlásí se s ostatními, nebo počká a nabídne obnovení |
 * | ve firmě je ještě někdo další | firma běží dál; když požádá i on, úsporný režim, a když jeden obnoví, zase běží |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-23 10:00', 'Europe/Prague'));
    $this->phone = SignIns::freshPhone();
    $this->device = SignIns::device();
    $this->token = (string) SignIns::phone($this, $this->phone, device: $this->device)->assertCreated()->json('token');
    $this->userId = (string) app(AccessTokens::class)->userId($this->token);
    $this->company = Companies::find((string) $this->withToken($this->token)->getJson('/api/me')->json('companies.0.id'));
    $this->open = fn (bool $export = false) => $this->withToken($this->token)
        ->postJson("/api/companies/{$this->company->id}/account-deletion", ['with_export' => $export], IdempotencyKey::header());
    $this->cards = fn (string $command): array => CompanyContext::run($this->company->id, fn () => DB::table('proposals')
        ->whereRaw("payload->'command'->>'type' = ?", [$command])->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (object $card) => ['id' => $card->id, 'text' => json_decode($card->payload, true)['text'], 'outcome' => $card->outcome])->all());
    // Uživatel `$userId` požádá o smazání: karta ze strany aplikace a souhlas s podpisem.
    $this->delete = function (): void {
        $proposalId = (string) ($this->open)()->assertOk()->json('proposal_id');
        $key = DeviceKey::generate($this->device['id']);
        app(Actions::class)->run(Actor::user($this->userId), new RegisterSigningKey($this->device['id'], 'ios', null, $key->public));
        $hash = Proposals::load($this->company, $proposalId)->payload_hash;
        $this->withToken($this->token)->postJson("/api/companies/{$this->company->id}/proposals/{$proposalId}/answer", [
            'answer' => ['decision' => 'approve'], 'payload_hash' => $hash,
            'signature' => $key->sign(ProposalSignature::message($this->company->id, $proposalId, $hash, ['decision' => 'approve'])),
        ], IdempotencyKey::header())->assertOk();
        Turns::drainEvents();
    };
    $this->signIn = function (): void {
        $this->token = (string) SignIns::phone($this, $this->phone, [], $this->device)->assertOk()->json('token');
    };
    $this->restore = function (string $decision): void {
        Proposals::answer($this->company, $this->userId, array_last(($this->cards)('restore_account'))['id'], ['decision' => $decision]);
        Turns::drainEvents();
    };
    $this->mode = fn (): array => [Companies::find($this->company->id)->mode, Companies::find($this->company->id)->mode_reason];
    // Neprošlá platba po lhůtách (#320) a přijatá platba měsíce; vrátí, jestli platba firmu pustila z úsporného režimu.
    $this->unpaid = function (): void {
        Subscriptions::payments();
        CompanyActions::run($this->company, SwitchReducedMode::enter(PaymentFailedReason::NAME));
    };
    $this->pay = fn (): bool => CompanyActions::run($this->company, new RecordPeriodPayment(
        Subscriptions::of($this->company)->id, FakeGateway::NAME, MonthlyBilling::NAME, 60_379, 'CZK', now()->toIso8601String(),
    ))->data['restored'];
    $this->emails = function (): array {
        $driver = app(EmailDriver::class);
        assert($driver instanceof FakeEmailSender);

        return array_values(array_filter(array_map(fn (EmailMessage $email) => [$email->to, $email->subject, $email->text], $driver->sent()), fn (array $email) => $email[1] === 'Účet v Remeslobotovi se smaže'));
    };
});

it('„Smazat účet“ v Účtu otevře tutéž kartu jako Bára, opakovaně jednu, a nic nemaže', function () {
    $first = ($this->open)()->assertOk()->json('proposal_id');
    $second = ($this->open)()->assertOk()->json('proposal_id');

    expect(($this->cards)('delete_account'))->toHaveCount(1)
        ->and([$first, $second])->each->toBe(($this->cards)('delete_account')[0]['id'])
        ->and(AccountDeletion::of($this->userId))->toBeNull();
    $this->withToken($this->token)->getJson('/api/me')->assertOk()->assertJsonPath('erase_at', null);
});

it('kartu z jiného dne nahradí v Účtu karta s dnešním datem', function () {
    ($this->open)()->assertOk();
    $this->travel(2)->days();

    $second = ($this->open)()->assertOk()->json('proposal_id');
    Turns::drainEvents();

    expect(array_column(($this->cards)('delete_account'), 'outcome'))->toBe(['withdrawn', null])
        ->and(($this->cards)('delete_account')[1]['id'])->toBe($second);
});

it('s daty ke stažení karta počká na export', function () {
    Queue::fake([BuildExport::class, RaiseCardAfterExport::class]);

    ($this->open)(true)->assertOk()->assertExactJson(['proposal_id' => null]);

    expect(($this->cards)('delete_account'))->toBe([]);
    Queue::assertPushed(RaiseCardAfterExport::class, 1);
    // Čeká déle, než může export trvat: ve frontě a pak při skládání (#1622).
    $longest = CarbonImmutable::now()->addHours(CompanyExport::QUEUED_AT_MOST_HOURS + CompanyExport::STUCK_AFTER_HOURS);
    Queue::assertPushed(RaiseCardAfterExport::class, fn (RaiseCardAfterExport $job): bool => $job->retryUntil()->greaterThan($longest));
});

it('dva lidé z firmy čekají na tentýž export: kartu dostane každý', function () {
    Queue::fake([BuildExport::class]);
    $other = Companies::user();
    Companies::addMember($this->company, $other);
    app(Actions::class)->run(Actor::tradesman($this->company->id, $this->userId), new StartExport);
    $exportId = CompanyContext::run($this->company->id, fn () => CompanyExport::newest()->id);
    CompanyActions::run($this->company, new FinishExport($exportId, CarbonImmutable::now()->addDay()));

    foreach ([$this->userId, $other->id] as $userId) {
        app()->call([new RaiseCardAfterExport($this->company->id, $userId, $exportId), 'handle']);
    }

    expect(($this->cards)('delete_account'))->toHaveCount(2);
});

it('cizí firma je 404 a bez volby exportu nic nevznikne', function () {
    $foreign = Companies::create('Novák instalace');

    $this->withToken($this->token)->postJson("/api/companies/{$foreign->id}/account-deletion", ['with_export' => false], IdempotencyKey::header())->assertNotFound();
    $this->withToken($this->token)->postJson("/api/companies/{$this->company->id}/account-deletion", [], IdempotencyKey::header())->assertUnprocessable();

    expect(($this->cards)('delete_account'))->toBe([]);
});

it('po souhlasu token neplatí, přijde jeden e-mail s datem a firma je v úsporném režimu', function () {
    ($this->delete)();

    $this->app['auth']->forgetGuards();
    $this->withToken($this->token)->getJson('/api/me')->assertUnauthorized();
    expect(($this->emails)())->toBe([['jana.hajkova@example.cz', 'Účet v Remeslobotovi se smaže',
        "Účet v Remeslobotovi se smaže 22. ledna i se vším, co v něm je.\n\nDo té doby ho můžeš obnovit: přihlas se do aplikace a potvrď obnovení.\n\nJestli o smazání účtu nevíš, přihlas se a obnov ho co nejdřív."]])
        ->and(($this->mode)())->toBe([CompanyMode::Reduced, 'account_deletion']);
});

it('uživatel bez e-mailu: žádost projde a e-mail se neposílá', function () {
    DB::connection('pgsql_owner')->table('user_emails')->where('user_id', $this->userId)->delete();

    ($this->delete)();

    expect(($this->emails)())->toBe([])
        ->and(AccountDeletion::of($this->userId))->not->toBeNull();
});

it('e-mail, který poskytovatel nepřijal nebo o něm neví, se zkusí znovu', function (DispatchResult $result) {
    ($this->delete)();
    app()->instance(EmailDriver::class, new readonly class($result) implements EmailDriver
    {
        public function __construct(private DispatchResult $result) {}

        public function name(): string
        {
            return 'stub';
        }

        public function send(EmailMessage $message): DispatchResult
        {
            return $this->result;
        }

        public function delivers(): bool
        {
            return true;
        }

        public function senderAddress(string $companyId): ?string
        {
            return null;
        }
    });

    expect(fn () => app(EmailAccountDeletion::class)->handle(new AccountDeletionChanged($this->userId)))->toThrow(RuntimeException::class);
})->with(['odmítnutý' => [fn () => DispatchResult::failed('provider_sending_paused')], 'neví se' => [fn () => DispatchResult::unknown()]]);

it('e-mail s datem přečká hodiny výpadku poskytovatele', function () {
    Queue::fake([CallQueuedListener::class]);

    event(new AccountDeletionChanged($this->userId));

    $job = Queue::pushed(CallQueuedListener::class, fn (CallQueuedListener $job) => $job->class === EmailAccountDeletion::class)->sole();
    $waits = array_map(fn (int $retry) => $job->backoff[$retry] ?? array_last($job->backoff), range(0, $job->tries - 2));
    expect(array_sum($waits))->toBeGreaterThan(4 * 60 * 60);
});

it('přihlášení souběžné se žádostí na ni počká a nabídne obnovení', function () {
    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    $owner->select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [TransactionLock::key(OwnDevices::LOCK, $this->userId)]);
    $signIn = AppProcess::start(<<<'PHP'
        DB::statement("set application_name = 'sign-in'");
        App\Support\Tenancy\UserContext::run($argv[1], fn () => app(App\Domain\Users\AccessTokens::class)->issue($argv[1], new App\Domain\Users\DeviceInfo($argv[2], 'ios')));
        PHP, [$this->userId, SignIns::device()['id']]);
    AppProcess::waitUntilBlocked('sign-in', 1, [$signIn]);
    $owner->table('account_deletions')->insert(['user_id' => $this->userId, 'requested_at' => now(), 'erase_at' => now()->addYears(5)]);
    $owner->commit();
    $signIn->wait();

    expect(AppProcess::output($signIn))->toBe('')
        ->and(($this->cards)('restore_account'))->toHaveCount(1);
});

it('žádost drží přihlášení uživatele dřív, než přečte jeho zařízení', function () {
    $queries = [];
    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = in_array(TransactionLock::key(OwnDevices::LOCK, $this->userId), $query->bindings, true) ? 'lock'
            : (str_contains($query->sql, 'as last_used_at') ? 'devices' : null);
    });

    ($this->delete)();

    expect(array_values(array_filter($queries)))->toBe(['lock', 'devices']);
});

it('obnovení mezi čtením účtů a přepnutím firmu v úsporném režimu nenechá', function () {
    [$before] = ($this->mode)();
    $restored = false;
    DB::listen(function (QueryExecuted $query) use (&$restored): void {
        if (! $restored && str_starts_with($query->sql, 'update "companies"')) {
            $restored = true;
            DB::connection(Connections::OWNER)->table('account_deletions')->where('user_id', $this->userId)->delete();
        }
    });

    ($this->delete)();

    expect($restored)->toBeTrue()
        ->and(($this->mode)())->toBe([$before, null]);
});

it('e-mail zpracovaný až po obnovení účtu neodejde a úloha neskončí chybou', function () {
    // Volá se přímo: chybu úlohy z fronty by zpracování událostí v testu spolklo.
    app(EmailAccountDeletion::class)->handle(new AccountDeletionChanged($this->userId));

    expect(($this->emails)())->toBe([]);
});

it('přihlášení v lhůtě nabídne obnovení a po souhlasu je všechno jako dřív, bez dalšího e-mailu', function () {
    [$before] = ($this->mode)();
    ($this->delete)();
    ($this->signIn)();
    ($this->signIn)();

    expect(array_column(($this->cards)('restore_account'), 'text'))->toBe(['Účet se smaže 22. ledna i se vším, co v něm je. Obnovit ho? Všechno zůstane, jak bylo.']);
    $this->withToken($this->token)->getJson('/api/me')->assertOk()->assertJsonPath('erase_at', '2027-01-22T09:00:00Z');

    ($this->restore)('approve');
    ($this->signIn)();

    expect(AccountDeletion::of($this->userId))->toBeNull()
        ->and(($this->mode)())->toBe([$before, null])
        ->and(($this->cards)('restore_account'))->toHaveCount(1)
        ->and(($this->emails)())->toHaveCount(1);
});

it('nezaplacená firma po obnovení účtu nejede naplno, pustí ji až platba', function () {
    ($this->unpaid)();
    ($this->delete)();
    expect(($this->mode)())->toBe([CompanyMode::Reduced, 'account_deletion']);

    ($this->signIn)();
    ($this->restore)('approve');
    expect(($this->mode)())->toBe([CompanyMode::Reduced, 'payment_failed'])
        ->and(($this->pay)())->toBeTrue()
        ->and(($this->mode)())->toBe([CompanyMode::Active, null]);
});

it('platba v ochranné lhůtě firmu z úsporného režimu nepustí, obnovení účtu pak ano', function () {
    ($this->delete)();
    ($this->unpaid)();
    expect(($this->mode)())->toBe([CompanyMode::Reduced, 'payment_failed'])
        ->and(($this->pay)())->toBeFalse()
        ->and(($this->mode)())->toBe([CompanyMode::Reduced, 'account_deletion']);

    ($this->signIn)();
    ($this->restore)('approve');
    // Zaplaceno, takže mezi platící.
    expect(($this->mode)())->toBe([CompanyMode::Active, null]);
});

it('odmítnuté obnovení nechá účet ke smazání a další přihlášení kartu nabídne znovu', function () {
    ($this->delete)();
    ($this->signIn)();

    ($this->restore)('decline');
    ($this->signIn)();

    expect(AccountDeletion::of($this->userId))->not->toBeNull()
        ->and(array_column(($this->cards)('restore_account'), 'outcome'))->toBe(['declined', null]);
});

it('po lhůtě přihlášení obnovení nenabídne', function () {
    ($this->delete)();
    $this->travelTo(CarbonImmutable::parse('2027-01-22 10:00', 'Europe/Prague'));

    ($this->signIn)();

    expect(($this->cards)('restore_account'))->toBe([]);
});

it('firma, ve které je ještě někdo další, běží dál; úsporný režim až s posledním a končí, když se jeden vrátí', function () {
    $other = Companies::user();
    Companies::addMember($this->company, $other);
    [$before] = ($this->mode)();
    ($this->delete)();
    expect(($this->mode)())->toBe([$before, null]);

    // Kolega požádá svou kartou v rozhovoru.
    $card = Proposals::raise($this->company, 'approval', ['command' => ['type' => 'delete_account', 'input' => ['erase_on' => '2027-01-22']]], $other->id, requiresSignature: true, subjectType: 'conversation');
    Proposals::approveSigned($this->company, $other->id, Proposals::id($card));
    Turns::drainEvents();
    expect(($this->mode)())->toBe([CompanyMode::Reduced, 'account_deletion']);

    ($this->signIn)();
    ($this->restore)('approve');
    expect(($this->mode)())->toBe([$before, null])
        ->and(AccountDeletion::of($other->id))->not->toBeNull();
});

it('žádost vidí jen její uživatel', function () {
    ($this->delete)();
    $stranger = Companies::user();

    expect(UserContext::run($stranger->id, fn () => DB::table('account_deletions')->count()))->toBe(0)
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('account_deletions')->count()))->toBe(0);
});
