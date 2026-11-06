<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actions;
use App\Domain\Actions\ActionsServiceProvider;
use App\Domain\Actions\Actor;
use App\Domain\Actions\HardLimit;
use App\Domain\Actions\IdempotencyKeyConflict;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\RequiresSignature;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Company\Actions\RenameCompany;
use App\Domain\Company\Company;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\Counter;
use Tests\Support\Actions\DeleteInOtherCompany;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Actions\InvocationRows;
use Tests\Support\Actions\ReturnData;
use Tests\Support\Actions\WriteToOtherCompany;
use Tests\Support\Companies;

beforeEach(fn () => Counter::$executed = 0);

function auditRows(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('action_invocations')
        ->where('command_type', '!=', 'App\Domain\Company\Actions\CreateCompany')
        ->get(['outcome', 'reason', 'idempotency_key'])
        ->map(fn ($r) => (array) $r)
        ->all());
}

it('stejný příkaz se stejným klíčem se provede jednou a podruhé vrátí uložený výsledek', function () {
    [$a] = Companies::two();
    $actions = app(Actions::class);

    $first = $actions->run(Actor::system($a->id), new Counter, 'klic-1');
    $second = $actions->run(Actor::system($a->id), new Counter, 'klic-1');

    expect(Counter::$executed)->toBe(1)
        ->and($first->data)->toBe(['sequence' => 1])
        ->and($second->data)->toBe(['sequence' => 1])
        ->and($second->replayed)->toBeTrue()
        ->and($second->invocationId)->toBe($first->invocationId)
        ->and(auditRows($a))->toHaveCount(1);
});

it('stejný klíč u jiné firmy je jiný příkaz', function () {
    [$a, $b] = Companies::two();
    $actions = app(Actions::class);

    $actions->run(Actor::system($a->id), new Counter, 'klic-1');
    $actions->run(Actor::system($b->id), new Counter, 'klic-1');

    expect(Counter::$executed)->toBe(2);
});

it('klíč nejde použít pro jiný příkaz', function () {
    [$a] = Companies::two();
    $actions = app(Actions::class);

    $actions->run(Actor::system($a->id), new RenameCompany('Hájek a syn', expectedVersion: 1), 'klic-x');

    expect(fn () => $actions->run(Actor::system($a->id), new RenameCompany('Jiné jméno', expectedVersion: 2), 'klic-x'))
        ->toThrow(IdempotencyKeyConflict::class);
});

it('odmítnutý příkaz se stejným klíčem po nápravě provede', function () {
    $state = new stdClass;
    $state->allowed = false;
    app()->bind('test.limit', fn () => new class($state) implements HardLimit
    {
        public function __construct(private stdClass $state) {}

        public function check(Actor $actor, Action $action): ?string
        {
            return $action instanceof Counter && ! $this->state->allowed ? 'Teď ne.' : null;
        }
    });
    app()->tag('test.limit', ActionsServiceProvider::HARD_LIMITS);

    [$a] = Companies::two();
    $actions = app(Actions::class);

    $first = $actions->run(Actor::assistant($a->id), new Counter, 'klic-r');
    $state->allowed = true;
    $second = $actions->run(Actor::assistant($a->id), new Counter, 'klic-r');

    expect($first->outcome)->toBe(Outcome::RejectedHardLimit)
        ->and($second->outcome)->toBe(Outcome::Ok)
        ->and($second->invocationId)->not->toBe($first->invocationId)
        ->and(Counter::$executed)->toBe(1)
        ->and(array_column(auditRows($a), 'outcome'))->toBe(['rejected_hard_limit', 'ok']);
});

it('příkaz za neexistující firmu selže uvnitř akce, ne až při commitu', function () {
    expect(fn () => app(Actions::class)->run(Actor::system((string) Str::uuid7()), new Counter))
        ->toThrow(RuntimeException::class, 'neexistuje');
});

it('konflikt verze je konečný a se stejným klíčem se přehraje', function () {
    [$a] = Companies::two();
    $actions = app(Actions::class);
    $actions->run(Actor::system($a->id), new RenameCompany('Hájek a syn', expectedVersion: 1));

    $first = $actions->run(Actor::system($a->id), new RenameCompany('Zastaralé', expectedVersion: 1), 'klic-k');
    $second = $actions->run(Actor::system($a->id), new RenameCompany('Zastaralé', expectedVersion: 1), 'klic-k');

    expect($first->outcome)->toBe(Outcome::Conflict)
        ->and($second->outcome)->toBe(Outcome::Conflict)
        ->and($second->replayed)->toBeTrue()
        ->and($second->invocationId)->toBe($first->invocationId);
});

it('aktér se stejným UUID jinou velikostí písmen je tentýž', function () {
    [$a] = Companies::two();
    $user = strtoupper((string) Str::uuid7());
    $actions = app(Actions::class);

    $actions->run(Actor::tradesman($a->id, $user), new Counter, 'klic-u');
    $again = $actions->run(Actor::tradesman($a->id, $user), new Counter, 'klic-u');

    expect($again->replayed)->toBeTrue()->and(Counter::$executed)->toBe(1);
});

it('po selhání nastavení příznaku zápis v procesu dál funguje', function () {
    [$a] = Companies::two();
    $fail = true;
    DB::beforeExecuting(function (string $sql) use (&$fail) {
        if ($fail && str_contains($sql, "set_config('app.in_action'")) {
            $fail = false;

            throw new RuntimeException('spojení spadlo');
        }
    });

    expect(fn () => app(Actions::class)->run(Actor::system($a->id), new Counter))->toThrow(RuntimeException::class);

    expect(app(Actions::class)->run(Actor::system($a->id), new InsertRow('memberships', [
        'id' => (string) Str::uuid7(),
        'company_id' => $a->id,
        'user_id' => Companies::user()->id,
        'role' => 'member',
    ]))->ok())->toBeTrue();
});

it('příkaz se starší verzí agregátu vrátí konflikt a nic nezapíše', function () {
    [$a] = Companies::two();
    $actions = app(Actions::class);

    $ok = $actions->run(Actor::system($a->id), new RenameCompany('Hájek a syn', expectedVersion: 1));
    $old = $actions->run(Actor::system($a->id), new RenameCompany('Zastaralé jméno', expectedVersion: 1));

    $company = CompanyContext::run($a->id, fn () => Company::query()->findOrFail($a->id));

    expect($ok->outcome)->toBe(Outcome::Ok)
        ->and($old->outcome)->toBe(Outcome::Conflict)
        ->and($company->name)->toBe('Hájek a syn')
        ->and($company->getAttribute('version'))->toBe(2);
});

it('příkaz odmítnutý pevnou hranicí zůstane v záznamu příkazů a neprovede se', function () {
    app()->bind('test.limit', fn () => new class implements HardLimit
    {
        public function check(Actor $actor, Action $action): ?string
        {
            return $action instanceof Counter ? 'Parťák tohle nesmí.' : null;
        }
    });
    app()->tag('test.limit', ActionsServiceProvider::HARD_LIMITS);

    [$a] = Companies::two();
    $result = app(Actions::class)->run(Actor::assistant($a->id), new Counter);

    expect($result->outcome)->toBe(Outcome::RejectedHardLimit)
        ->and(Counter::$executed)->toBe(0)
        ->and(auditRows($a))->toBe([['outcome' => 'rejected_hard_limit', 'reason' => 'Parťák tohle nesmí.', 'idempotency_key' => null]]);
});

it('akce s podpisem se bez ověření podpisu neprovede', function () {
    [$a] = Companies::two();
    $money = new class implements RequiresSignature
    {
        public static bool $executed = false;

        public function signedMessage(Actor $actor): string
        {
            return 'penize';
        }

        public function handle(ActionContext $context): array
        {
            self::$executed = true;

            return [];
        }
    };

    $result = app(Actions::class)->run(Actor::tradesman($a->id, (string) str()->uuid()), $money, signature: 'cokoli');

    expect($result->outcome)->toBe(Outcome::RejectedSignature)
        ->and($money::$executed)->toBeFalse();
});

it('po chybě uvnitř akce nezůstane povolený zápis ani kontext firmy', function () {
    [$a] = Companies::two();
    $error = new class implements Action, Free
    {
        public function handle(ActionContext $context): array
        {
            throw new RuntimeException('selhalo');
        }
    };

    expect(fn () => app(Actions::class)->run(Actor::system($a->id), $error))->toThrow(RuntimeException::class);

    expect(DB::scalar("select current_setting('app.in_action', true)"))->toBeIn(['', null])
        ->and(CompanyContext::current())->toBeNull();

    // Proces po chybě dál zapisuje (WriteGuard se srovnal).
    expect(app(Actions::class)->run(Actor::system($a->id), new RenameCompany('Po chybě', expectedVersion: 1))->ok())->toBeTrue();
});

it('akce za firmu A nepřepne CompanyContext na firmu B', function () {
    [$a, $b] = Companies::two();
    $switchCompany = new readonly class($b->id) implements Action, Free
    {
        public function __construct(private string $otherCompany) {}

        public function handle(ActionContext $context): array
        {
            return ['members' => CompanyContext::run($this->otherCompany, fn () => DB::table('memberships')->count())];
        }
    };

    expect(fn () => app(Actions::class)->run(Actor::system($a->id), $switchCompany))->toThrow(LogicException::class, 'přepnout nejde');
});

it('akce za firmu A nezapíše do firmy B ani přepnutím app.company_id', function () {
    [$a, $b] = Companies::two();
    $switchCompany = new WriteToOtherCompany($b->id, Companies::user()->id);

    expect(fn () => app(Actions::class)->run(Actor::system($a->id), $switchCompany))->toThrow(QueryException::class);
});

it('akce za firmu A nesmaže nic ve firmě B ani přepnutím app.company_id a dozví se to', function () {
    [$a, $b] = Companies::two();
    Companies::addMember($b, Companies::user());

    expect(fn () => app(Actions::class)->run(Actor::system($a->id), new DeleteInOtherCompany($b->id)))
        ->toThrow(QueryException::class, 'Actions::run')
        ->and(CompanyContext::run($b->id, fn () => DB::table('memberships')->count()))->toBe(1);
});

it('úspěšný příkaz se přehraje, i když je s klíčem novější odmítnutý pokus', function () {
    [$a] = Companies::two();
    $actions = app(Actions::class);
    $first = $actions->run(Actor::system($a->id), new Counter, 'klic-s');

    // Odmítnutí zapsané se stejnou sekundou nebo s rozjetými hodinami serveru.
    InvocationRows::insert(Actor::system($a->id), new Counter, 'klic-s', Outcome::RejectedHardLimit, [
        'id' => 'ffffffff-ffff-7fff-bfff-ffffffffffff', 'reason' => 'Teď ne.', 'created_at' => now()->addHour(), 'updated_at' => now()->addHour(),
    ]);

    $second = $actions->run(Actor::system($a->id), new Counter, 'klic-s');

    expect($second->outcome)->toBe(Outcome::Ok)
        ->and($second->replayed)->toBeTrue()
        ->and($second->invocationId)->toBe($first->invocationId)
        ->and(Counter::$executed)->toBe(1);
});

it('přehrání vrátí data ve stejném tvaru jako první běh', function () {
    [$a] = Companies::two();
    $actions = app(Actions::class);

    $first = $actions->run(Actor::system($a->id), new ReturnData, 'klic-t');
    $second = $actions->run(Actor::system($a->id), new ReturnData, 'klic-t');

    expect($second->replayed)->toBeTrue()
        ->and($second->data)->toBe($first->data);
});

it('klíč nejde použít pro jiný příkaz ani po odmítnutí', function () {
    app()->bind('test.limit', fn () => new class implements HardLimit
    {
        public function check(Actor $actor, Action $action): ?string
        {
            return $action instanceof RenameCompany ? 'Teď ne.' : null;
        }
    });
    app()->tag('test.limit', ActionsServiceProvider::HARD_LIMITS);

    [$a] = Companies::two();
    $actions = app(Actions::class);
    $actions->run(Actor::system($a->id), new RenameCompany('X', expectedVersion: 1), 'klic-p');

    expect(fn () => $actions->run(Actor::system($a->id), new Counter, 'klic-p'))->toThrow(IdempotencyKeyConflict::class);
});

it('odmítnutý příkaz za neexistující firmu selže uvnitř akce', function () {
    app()->bind('test.limit', fn () => new class implements HardLimit
    {
        public function check(Actor $actor, Action $action): ?string
        {
            return 'Teď ne.';
        }
    });
    app()->tag('test.limit', ActionsServiceProvider::HARD_LIMITS);

    expect(fn () => app(Actions::class)->run(Actor::system((string) Str::uuid7()), new Counter))
        ->toThrow(RuntimeException::class, 'neexistuje');
});

it('anonymní akce s klíčem neprojde', function () {
    [$a] = Companies::two();
    $anonymous = new class implements Action, Free
    {
        public function handle(ActionContext $context): array
        {
            return [];
        }
    };

    expect(fn () => app(Actions::class)->run(Actor::system($a->id), $anonymous, 'klic-a'))->toThrow(LogicException::class);
});
