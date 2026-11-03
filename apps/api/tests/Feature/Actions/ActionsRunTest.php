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
use Tests\Support\Akce\Pocitadlo;
use Tests\Support\Akce\SmazVJineFirme;
use Tests\Support\Akce\VlozRadek;
use Tests\Support\Akce\VratData;
use Tests\Support\Akce\ZapisDoJineFirmy;
use Tests\Support\Firmy;

beforeEach(fn () => Pocitadlo::$provedeno = 0);

function zaznamy(Company $firma): array
{
    return CompanyContext::run($firma->id, fn () => DB::table('action_invocations')
        ->where('command_type', '!=', 'App\Domain\Company\Actions\CreateCompany')
        ->get(['outcome', 'reason', 'idempotency_key'])
        ->map(fn ($r) => (array) $r)
        ->all());
}

it('stejný příkaz se stejným klíčem se provede jednou a podruhé vrátí uložený výsledek', function () {
    [$a] = Firmy::dve();
    $actions = app(Actions::class);

    $prvni = $actions->run(Actor::system($a->id), new Pocitadlo, 'klic-1');
    $druhy = $actions->run(Actor::system($a->id), new Pocitadlo, 'klic-1');

    expect(Pocitadlo::$provedeno)->toBe(1)
        ->and($prvni->data)->toBe(['poradi' => 1])
        ->and($druhy->data)->toBe(['poradi' => 1])
        ->and($druhy->replayed)->toBeTrue()
        ->and($druhy->invocationId)->toBe($prvni->invocationId)
        ->and(zaznamy($a))->toHaveCount(1);
});

it('stejný klíč u jiné firmy je jiný příkaz', function () {
    [$a, $b] = Firmy::dve();
    $actions = app(Actions::class);

    $actions->run(Actor::system($a->id), new Pocitadlo, 'klic-1');
    $actions->run(Actor::system($b->id), new Pocitadlo, 'klic-1');

    expect(Pocitadlo::$provedeno)->toBe(2);
});

it('klíč nejde použít pro jiný příkaz', function () {
    [$a] = Firmy::dve();
    $actions = app(Actions::class);

    $actions->run(Actor::system($a->id), new RenameCompany('Hájek a syn', expectedVersion: 1), 'klic-x');

    expect(fn () => $actions->run(Actor::system($a->id), new RenameCompany('Jiné jméno', expectedVersion: 2), 'klic-x'))
        ->toThrow(IdempotencyKeyConflict::class);
});

it('odmítnutý příkaz se stejným klíčem po nápravě provede', function () {
    $stav = new stdClass;
    $stav->povoleno = false;
    app()->bind('test.limit', fn () => new class($stav) implements HardLimit
    {
        public function __construct(private stdClass $stav) {}

        public function check(Actor $actor, Action $action): ?string
        {
            return $action instanceof Pocitadlo && ! $this->stav->povoleno ? 'Teď ne.' : null;
        }
    });
    app()->tag('test.limit', ActionsServiceProvider::HARD_LIMITS);

    [$a] = Firmy::dve();
    $actions = app(Actions::class);

    $prvni = $actions->run(Actor::assistant($a->id), new Pocitadlo, 'klic-r');
    $stav->povoleno = true;
    $druhy = $actions->run(Actor::assistant($a->id), new Pocitadlo, 'klic-r');

    expect($prvni->outcome)->toBe(Outcome::RejectedHardLimit)
        ->and($druhy->outcome)->toBe(Outcome::Ok)
        ->and($druhy->invocationId)->not->toBe($prvni->invocationId)
        ->and(Pocitadlo::$provedeno)->toBe(1)
        ->and(array_column(zaznamy($a), 'outcome'))->toBe(['rejected_hard_limit', 'ok']);
});

it('příkaz za neexistující firmu selže uvnitř akce, ne až při commitu', function () {
    expect(fn () => app(Actions::class)->run(Actor::system((string) Str::uuid7()), new Pocitadlo))
        ->toThrow(RuntimeException::class, 'neexistuje');
});

it('konflikt verze je konečný a se stejným klíčem se přehraje', function () {
    [$a] = Firmy::dve();
    $actions = app(Actions::class);
    $actions->run(Actor::system($a->id), new RenameCompany('Hájek a syn', expectedVersion: 1));

    $prvni = $actions->run(Actor::system($a->id), new RenameCompany('Zastaralé', expectedVersion: 1), 'klic-k');
    $druhy = $actions->run(Actor::system($a->id), new RenameCompany('Zastaralé', expectedVersion: 1), 'klic-k');

    expect($prvni->outcome)->toBe(Outcome::Conflict)
        ->and($druhy->outcome)->toBe(Outcome::Conflict)
        ->and($druhy->replayed)->toBeTrue()
        ->and($druhy->invocationId)->toBe($prvni->invocationId);
});

it('aktér se stejným UUID jinou velikostí písmen je tentýž', function () {
    [$a] = Firmy::dve();
    $uzivatel = strtoupper((string) Str::uuid7());
    $actions = app(Actions::class);

    $actions->run(Actor::tradesman($a->id, $uzivatel), new Pocitadlo, 'klic-u');
    $znovu = $actions->run(Actor::tradesman($a->id, $uzivatel), new Pocitadlo, 'klic-u');

    expect($znovu->replayed)->toBeTrue()->and(Pocitadlo::$provedeno)->toBe(1);
});

it('po selhání nastavení příznaku zápis v procesu dál funguje', function () {
    [$a] = Firmy::dve();
    $selhat = true;
    DB::beforeExecuting(function (string $sql) use (&$selhat) {
        if ($selhat && str_contains($sql, "set_config('app.in_action'")) {
            $selhat = false;

            throw new RuntimeException('spojení spadlo');
        }
    });

    expect(fn () => app(Actions::class)->run(Actor::system($a->id), new Pocitadlo))->toThrow(RuntimeException::class);

    expect(app(Actions::class)->run(Actor::system($a->id), new VlozRadek('memberships', [
        'id' => (string) Str::uuid7(),
        'company_id' => $a->id,
        'user_id' => Firmy::user()->id,
        'role' => 'member',
    ]))->ok())->toBeTrue();
});

it('příkaz se starší verzí agregátu vrátí konflikt a nic nezapíše', function () {
    [$a] = Firmy::dve();
    $actions = app(Actions::class);

    $ok = $actions->run(Actor::system($a->id), new RenameCompany('Hájek a syn', expectedVersion: 1));
    $stary = $actions->run(Actor::system($a->id), new RenameCompany('Zastaralé jméno', expectedVersion: 1));

    $firma = CompanyContext::run($a->id, fn () => Company::query()->findOrFail($a->id));

    expect($ok->outcome)->toBe(Outcome::Ok)
        ->and($stary->outcome)->toBe(Outcome::Conflict)
        ->and($firma->name)->toBe('Hájek a syn')
        ->and($firma->getAttribute('version'))->toBe(2);
});

it('příkaz odmítnutý pevnou hranicí zůstane v záznamu příkazů a neprovede se', function () {
    app()->bind('test.limit', fn () => new class implements HardLimit
    {
        public function check(Actor $actor, Action $action): ?string
        {
            return $action instanceof Pocitadlo ? 'Parťák tohle nesmí.' : null;
        }
    });
    app()->tag('test.limit', ActionsServiceProvider::HARD_LIMITS);

    [$a] = Firmy::dve();
    $vysledek = app(Actions::class)->run(Actor::assistant($a->id), new Pocitadlo);

    expect($vysledek->outcome)->toBe(Outcome::RejectedHardLimit)
        ->and(Pocitadlo::$provedeno)->toBe(0)
        ->and(zaznamy($a))->toBe([['outcome' => 'rejected_hard_limit', 'reason' => 'Parťák tohle nesmí.', 'idempotency_key' => null]]);
});

it('akce s podpisem se bez ověření podpisu neprovede', function () {
    [$a] = Firmy::dve();
    $penize = new class implements RequiresSignature
    {
        public static bool $provedeno = false;

        public function signedMessage(Actor $actor): string
        {
            return 'penize';
        }

        public function handle(ActionContext $context): array
        {
            self::$provedeno = true;

            return [];
        }
    };

    $vysledek = app(Actions::class)->run(Actor::tradesman($a->id, (string) str()->uuid()), $penize, signature: 'cokoli');

    expect($vysledek->outcome)->toBe(Outcome::RejectedSignature)
        ->and($penize::$provedeno)->toBeFalse();
});

it('po chybě uvnitř akce nezůstane povolený zápis ani kontext firmy', function () {
    [$a] = Firmy::dve();
    $chyba = new class implements Action, Free
    {
        public function handle(ActionContext $context): array
        {
            throw new RuntimeException('selhalo');
        }
    };

    expect(fn () => app(Actions::class)->run(Actor::system($a->id), $chyba))->toThrow(RuntimeException::class);

    expect(DB::scalar("select current_setting('app.in_action', true)"))->toBeIn(['', null])
        ->and(CompanyContext::current())->toBeNull();

    // Proces po chybě dál zapisuje (WriteGuard se srovnal).
    expect(app(Actions::class)->run(Actor::system($a->id), new RenameCompany('Po chybě', expectedVersion: 1))->ok())->toBeTrue();
});

it('akce za firmu A nepřepne CompanyContext na firmu B', function () {
    [$a, $b] = Firmy::dve();
    $prepni = new readonly class($b->id) implements Action, Free
    {
        public function __construct(private string $jinaFirma) {}

        public function handle(ActionContext $context): array
        {
            return ['clenu' => CompanyContext::run($this->jinaFirma, fn () => DB::table('memberships')->count())];
        }
    };

    expect(fn () => app(Actions::class)->run(Actor::system($a->id), $prepni))->toThrow(LogicException::class, 'přepnout nejde');
});

it('akce za firmu A nezapíše do firmy B ani přepnutím app.company_id', function () {
    [$a, $b] = Firmy::dve();
    $prepni = new ZapisDoJineFirmy($b->id, Firmy::user()->id);

    expect(fn () => app(Actions::class)->run(Actor::system($a->id), $prepni))->toThrow(QueryException::class);
});

it('akce za firmu A nesmaže nic ve firmě B ani přepnutím app.company_id a dozví se to', function () {
    [$a, $b] = Firmy::dve();
    Firmy::clen($b, Firmy::user());

    expect(fn () => app(Actions::class)->run(Actor::system($a->id), new SmazVJineFirme($b->id)))
        ->toThrow(QueryException::class, 'Actions::run')
        ->and(CompanyContext::run($b->id, fn () => DB::table('memberships')->count()))->toBe(1);
});

it('úspěšný příkaz se přehraje, i když je s klíčem novější odmítnutý pokus', function () {
    [$a] = Firmy::dve();
    $actions = app(Actions::class);
    $prvni = $actions->run(Actor::system($a->id), new Pocitadlo, 'klic-s');

    // Odmítnutí zapsané se stejnou sekundou nebo s rozjetými hodinami serveru.
    CompanyContext::run($a->id, function () use ($a) {
        DB::select("select set_config('app.in_action', ?, true)", [$a->id]);
        DB::table('action_invocations')->insert([
            'id' => 'ffffffff-ffff-7fff-bfff-ffffffffffff',
            'company_id' => $a->id,
            'actor_kind' => 'system',
            'actor_id' => null,
            'command_type' => Pocitadlo::class,
            'input' => json_encode(get_object_vars(new Pocitadlo)),
            'idempotency_key' => 'klic-s',
            'outcome' => Outcome::RejectedHardLimit->value,
            'reason' => 'Teď ne.',
            'created_at' => now()->addHour(),
            'updated_at' => now()->addHour(),
        ]);
        DB::select("select set_config('app.in_action', '', true)");
    });

    $druhy = $actions->run(Actor::system($a->id), new Pocitadlo, 'klic-s');

    expect($druhy->outcome)->toBe(Outcome::Ok)
        ->and($druhy->replayed)->toBeTrue()
        ->and($druhy->invocationId)->toBe($prvni->invocationId)
        ->and(Pocitadlo::$provedeno)->toBe(1);
});

it('přehrání vrátí data ve stejném tvaru jako první běh', function () {
    [$a] = Firmy::dve();
    $actions = app(Actions::class);

    $prvni = $actions->run(Actor::system($a->id), new VratData, 'klic-t');
    $druhy = $actions->run(Actor::system($a->id), new VratData, 'klic-t');

    expect($druhy->replayed)->toBeTrue()
        ->and($druhy->data)->toBe($prvni->data);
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

    [$a] = Firmy::dve();
    $actions = app(Actions::class);
    $actions->run(Actor::system($a->id), new RenameCompany('X', expectedVersion: 1), 'klic-p');

    expect(fn () => $actions->run(Actor::system($a->id), new Pocitadlo, 'klic-p'))->toThrow(IdempotencyKeyConflict::class);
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

    expect(fn () => app(Actions::class)->run(Actor::system((string) Str::uuid7()), new Pocitadlo))
        ->toThrow(RuntimeException::class, 'neexistuje');
});

it('anonymní akce s klíčem neprojde', function () {
    [$a] = Firmy::dve();
    $anonymni = new class implements Action, Free
    {
        public function handle(ActionContext $context): array
        {
            return [];
        }
    };

    expect(fn () => app(Actions::class)->run(Actor::system($a->id), $anonymni, 'klic-a'))->toThrow(LogicException::class);
});
