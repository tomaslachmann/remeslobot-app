<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\ProposeAccountDeletion\ProposeAccountDeletionTool;
use App\Domain\Company\CompanyMode;
use App\Domain\Exports\Actions\FinishExport;
use App\Domain\Exports\Actions\StartExport;
use App\Domain\Exports\AnnounceExport;
use App\Domain\Exports\BuildExport;
use App\Domain\Exports\CompanyExport;
use App\Domain\Proposals\Commands\AccountDeletion\RaiseCardAfterExport;
use App\Domain\Proposals\DeviceSignature;
use App\Domain\Proposals\ProposalSignature;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Users\Actions\RestoreAccount;
use App\Domain\Users\Deletion\AccountDeletion;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\CardInResults;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Proposals;
use Tests\Support\Signatures\DeviceKey;

/*
 * Smazání účtu přes Báru (#323, story #72) šev tahu s fake modelem: `propose_account_deletion` založí kartu s podpisem
 * a po souhlasu je účet ke smazání. Že Bára napřed vysvětlí, co smazání znamená, a nabídne export, je porozumění modelu
 * a měří ho eval (TODO(#1638)). Přihlášení v lhůtě, úsporný režim, e-mail a API ověřuje `AccountDeletionTest`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „chci smazat účet, data nechci“ | karta s podpisem; do souhlasu se nic nezmění |
 * | souhlas s podpisem | účet ke smazání za 30 dní, všechna zařízení odhlášená, i to, které podepsalo |
 * | karta odmítnutá, souhlas bez podpisu nebo s cizím podpisem | nic se nezmění |
 * | data chce a export ještě není | export se spustí, karta vznikne, až jdou data stáhnout |
 * | data nechce, ale export už běží | karta na něj taky počká |
 * | karta čeká a řemeslník si o data řekne dodatečně | karta se stáhne a po exportu přijde nová |
 * | karta čeká a export se spustí ze Šuplíku | souhlas účet nesmaže a karta přijde po exportu znovu |
 * | karta čeká z jiného dne | nahradí ji karta s dnešním datem |
 * | export se nepodařil | karta nevznikne, přijde oznámení |
 * | data chce a hotový export ještě jde stáhnout | nový se nespustí, karta vznikne hned |
 * | totéž podruhé | druhá karta nevznikne |
 * | účet už ke smazání je | karta „Obnovit účet?“ bez podpisu; po lhůtě nic |
 */

uses(CleanDatabase::class);

const DELETE_ACCOUNT_TEXT = 'Smazat účet? Hned tě odhlásím ze všech zařízení a 22. ledna se smaže všechno: zakázky, zákazníci, zprávy, nabídky i faktury. '
    .'Do té doby účet obnovíš tím, že se přihlásíš a potvrdíš obnovení. Firma, ve které je ještě někdo další, zůstane a smaže se jen tvůj přístup.';

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-23 10:00', 'Europe/Prague'));
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    Turns::drainEvents();
    $this->phone = DeviceKey::registeredFor($this->scene->workerId);
    $this->tablet = DeviceKey::registeredFor($this->scene->workerId);
    // Řemeslník napíše větu a Bára zavolá nástroj; vrátí výsledek nástroje [text, chyba].
    $this->propose = function (bool $export = false): array {
        $model = TradesmanTurns::ask($this->scene, 'Chci smazat účet.', [
            Reply::withToolCall(ProposeAccountDeletionTool::NAME, ['with_export' => $export], id: 'call_delete'),
            Reply::withText('Dobře.'),
        ]);
        [$result] = ReplyTurns::results($model);

        return [explode("\n\nV tomto tahu", $result[0])[0], $result[1]];
    };
    $this->cards = fn (): array => CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->where('type', 'approval')->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (object $card) => ['id' => $card->id, 'outcome' => $card->outcome, 'signed' => $card->requires_signature, 'hash' => $card->payload_hash, 'payload' => json_decode($card->payload, true)])->all());
    // Řemeslník odpoví na poslední kartu, s podpisem klíčem `$key`, nebo bez něj.
    $this->answer = function (?DeviceKey $key, string $decision = 'approve'): void {
        $card = array_last(($this->cards)());
        $signature = $key?->sign(ProposalSignature::message($this->scene->company->id, $card['id'], $card['hash'], ['decision' => $decision]));
        Proposals::answer($this->scene->company, $this->scene->workerId, $card['id'], ['decision' => $decision], $signature === null ? null : new DeviceSignature($card['hash'], $signature));
        Turns::drainEvents();
    };
    $this->devices = fn (): int => UserContext::run($this->scene->workerId, fn () => DB::table('devices')->where('user_id', $this->scene->workerId)->count());
    $this->exports = fn (): array => CompanyContext::run($this->scene->company->id, fn () => CompanyExport::query()->pluck('state', 'id')->all());
    // Úloha, která na export čeká, se podívá, jak na tom je.
    $this->look = function (): RaiseCardAfterExport {
        $job = Queue::pushed(RaiseCardAfterExport::class)->last()->withFakeQueueInteractions();
        app()->call([$job, 'handle']);

        return $job;
    };
});

afterEach(fn () => Turns::repairInserts());

it('karta s podpisem; do souhlasu se nic nezmění', function () {
    $result = ($this->propose)();
    [$card] = ($this->cards)();

    expect($card['payload']['text'])->toBe(DELETE_ACCOUNT_TEXT)
        ->and($card['signed'])->toBeTrue()
        ->and($result)->toBe([CardInResults::said(DELETE_ACCOUNT_TEXT), false])
        ->and(AccountDeletion::of($this->scene->workerId))->toBeNull()
        ->and(($this->devices)())->toBe(2);
});

it('po souhlasu s podpisem je účet ke smazání za 30 dní a odhlášená jsou všechna zařízení, i to, které podepsalo', function () {
    ($this->propose)();

    ($this->answer)($this->phone);

    expect(($this->cards)()[0]['outcome'])->toBe(SettlementOutcome::Approved->value)
        ->and(AccountDeletion::of($this->scene->workerId)?->stamp())->toBe('2027-01-22T09:00:00Z')
        ->and(($this->devices)())->toBe(0)
        ->and(Companies::find($this->scene->company->id)->mode)->toBe(CompanyMode::Reduced);
});

it('odmítnutá karta, souhlas bez podpisu ani s cizím podpisem nic nezmění', function (Closure $answer) {
    ($this->propose)();

    $answer->call($this);

    expect(AccountDeletion::of($this->scene->workerId))->toBeNull()
        ->and(($this->devices)())->toBe(2);
})->with([
    'odmítnutá' => [function () {
        ($this->answer)(null, 'decline');
    }],
    'bez podpisu' => [function () {
        ($this->answer)(null);
    }],
    'cizí podpis' => [function () {
        ($this->answer)(DeviceKey::registeredFor(Companies::user()->id));
    }],
]);

it('data chce stáhnout: export se spustí a karta vznikne, až jdou data stáhnout, jen jedna', function () {
    Queue::fake([BuildExport::class, RaiseCardAfterExport::class]);

    $result = ($this->propose)(true);
    ($this->propose)(true);
    [$exportId] = array_keys(($this->exports)());

    expect($result)->toBe([ProposeAccountDeletionTool::WAITS_FOR_EXPORT, false])
        ->and(($this->exports)())->toHaveCount(1);
    ($this->look)()->assertReleased(RaiseCardAfterExport::LOOK_AGAIN_SECONDS);
    expect(($this->cards)())->toBe([]);

    CompanyActions::run($this->scene->company, new FinishExport($exportId, CarbonImmutable::now()->addDay()));
    ($this->look)()->assertNotReleased();
    ($this->look)();

    expect(array_map(fn (array $card) => $card['payload']['text'], ($this->cards)()))->toBe([DELETE_ACCOUNT_TEXT]);
});

it('data nechce, ale export firmy už běží: karta počká na něj', function () {
    Queue::fake([BuildExport::class, RaiseCardAfterExport::class]);
    ($this->propose)(true);

    expect(($this->propose)(false))->toBe([ProposeAccountDeletionTool::WAITS_FOR_EXPORT, false])
        ->and(($this->cards)())->toBe([]);
});

it('data chce až dodatečně: čekající karta se stáhne, nejde podepsat a po exportu přijde jedna nová', function () {
    Queue::fake([BuildExport::class, RaiseCardAfterExport::class]);
    ($this->propose)();

    expect(($this->propose)(true)[0])->toBe(ProposeAccountDeletionTool::WAITS_FOR_EXPORT);
    ($this->answer)($this->phone);

    expect(AccountDeletion::of($this->scene->workerId))->toBeNull()
        ->and(array_column(($this->cards)(), 'outcome'))->toBe([SettlementOutcome::Withdrawn->value]);

    CompanyActions::run($this->scene->company, new FinishExport(array_key_first(($this->exports)()), CarbonImmutable::now()->addDay()));
    ($this->look)();
    ($this->answer)($this->phone);

    expect(array_column(($this->cards)(), 'outcome'))->toBe([SettlementOutcome::Withdrawn->value, SettlementOutcome::Approved->value])
        ->and(AccountDeletion::of($this->scene->workerId))->not->toBeNull();
});

it('export spuštěný ze Šuplíku při čekající kartě: souhlas účet nesmaže a karta přijde po exportu znovu', function () {
    Queue::fake([BuildExport::class, RaiseCardAfterExport::class]);
    ($this->propose)();
    app(Actions::class)->run(Actor::tradesman($this->scene->company->id, $this->scene->workerId), new StartExport);

    ($this->answer)($this->phone);

    expect(($this->cards)()[0]['outcome'])->toBe(SettlementOutcome::Failed->value)
        ->and(AccountDeletion::of($this->scene->workerId))->toBeNull()
        ->and(($this->devices)())->toBe(2);

    CompanyActions::run($this->scene->company, new FinishExport(array_key_first(($this->exports)()), CarbonImmutable::now()->addDay()));
    ($this->look)();

    expect(array_column(($this->cards)(), 'outcome'))->toBe([SettlementOutcome::Failed->value, null]);
});

it('export se nepodařil: karta nevznikne, dál se nečeká a řemeslník to dostane oznámením', function () {
    Queue::fake([BuildExport::class, RaiseCardAfterExport::class]);
    ($this->propose)(true);
    (new BuildExport($this->scene->company->id, array_key_first(($this->exports)())))->failed(new RuntimeException('disk'));
    app()->call([new BuildExport($this->scene->company->id, array_key_first(($this->exports)())), 'handle']);

    ($this->look)()->assertNotReleased();

    expect(($this->cards)())->toBe([])
        ->and(CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->where('type', 'notice')->where('subject_type', 'company_export')->pluck('payload')->map(fn (string $payload) => json_decode($payload, true)['text'])->all()))->toBe([AnnounceExport::FAILED]);
});

it('data chce a hotový export ještě jde stáhnout: karta hned; po vypršení se spustí nový', function () {
    Queue::fake([BuildExport::class, RaiseCardAfterExport::class]);
    ($this->propose)(true);
    CompanyActions::run($this->scene->company, new FinishExport(array_key_first(($this->exports)()), CarbonImmutable::now()->addDay()));

    ($this->propose)(true);

    expect(($this->cards)())->toHaveCount(1)
        ->and(($this->exports)())->toHaveCount(1);

    $this->travel(25)->hours();
    expect(($this->propose)(true)[0])->toBe(ProposeAccountDeletionTool::WAITS_FOR_EXPORT)
        ->and(($this->exports)())->toHaveCount(2);
});

it('totéž podruhé kartu nezdvojí', function () {
    ($this->propose)();
    ($this->propose)();

    expect(($this->cards)())->toHaveCount(1);
});

it('kartu z jiného dne nahradí karta s dnešním datem', function () {
    ($this->propose)();
    $this->travel(2)->days();

    ($this->propose)();
    Turns::drainEvents();

    expect(array_column(($this->cards)(), 'outcome'))->toBe([SettlementOutcome::Withdrawn->value, null])
        ->and(($this->cards)()[1]['payload']['text'])->toContain('a 24. ledna se smaže všechno');
});

it('účet už ke smazání je: karta obnovení bez podpisu a po souhlasu je všechno jako dřív; po lhůtě nic', function () {
    ($this->propose)();
    ($this->answer)($this->phone);

    ($this->propose)(true);
    $card = ($this->cards)()[1];

    expect($card['payload']['text'])->toBe('Účet se smaže 22. ledna i se vším, co v něm je. Obnovit ho? Všechno zůstane, jak bylo.')
        ->and($card['signed'])->toBeFalse();

    $this->travelTo(CarbonImmutable::parse('2027-01-22 10:00', 'Europe/Prague'));
    ($this->answer)(null);
    expect(AccountDeletion::of($this->scene->workerId))->not->toBeNull()
        ->and(($this->cards)()[1]['outcome'])->toBe(SettlementOutcome::Failed->value)
        ->and(($this->propose)())->toBe(['Nic se nenavrhlo: '.RestoreAccount::tooLate()->getMessage(), true]);
});
