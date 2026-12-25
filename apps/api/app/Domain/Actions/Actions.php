<?php

namespace App\Domain\Actions;

use App\Domain\Actions\Internal\InvocationLog;
use App\Domain\Actions\Internal\MissingAggregate;
use App\Domain\Actions\Internal\Owner;
use App\Domain\Actions\Internal\WriteGuard;
use App\Domain\Actions\Risk\RiskPolicy;
use App\Domain\Events\EventLog;
use App\Support\Database\NulInJsonb;
use App\Support\Database\Transaction;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Jediný vstup pro zápis dat firmy (ADR 0013, 0035, 0038).
 *
 * Pevné hranice, ověření podpisu, idempotence, transakce, záznam příkazu a doménové
 * události jsou jen tady, takže je žádná akce, kanál ani AI nástroj nemůže obejít.
 */
final class Actions
{
    /** Odmítnutí bez platného potvrzení v telefonu; stejně ho říká i rozhodnutí o návrhu. */
    public const string CONFIRM_IN_PHONE = 'Tohle musíš potvrdit Face ID nebo kódem telefonu.';

    /**
     * @param  iterable<HardLimit>  $hardLimits
     */
    public function __construct(
        private readonly iterable $hardLimits,
        private readonly SignatureVerifier $signatures,
        private readonly EventLog $events,
        private readonly RiskPolicy $risk,
        private readonly ActiveMembers $members,
        private readonly InvocationTrail $trail,
    ) {}

    // Cizí nebo neexistující agregát vyhodí `ModelNotFoundException` (404) až po zápisu odmítnutí
    // do záznamu příkazu ({@see MissingAggregate}), jako {@see RejectedMissingAggregate} se zapsaným
    // odmítnutím. Ne `@throws`: Scramble by ho dal do kontraktu.
    public function run(Actor $actor, Action $action, ?string $idempotencyKey = null, ?string $signature = null): Result
    {
        if (($actor->kind === ActorKind::User) !== ($action instanceof UserAction)) {
            throw new \LogicException('Vlastník akce neodpovídá druhu agregátu.');
        }
        $run = function () use ($actor, $action, $idempotencyKey, $signature) {
            $opened = false;

            try {
                WriteGuard::open($actor->ownerKey(), $actor->kind === ActorKind::Tradesman ? $actor->id : null, $idempotencyKey);
                $opened = true;
                $result = $this->execute($actor, $action, $idempotencyKey, $signature);
            } catch (Throwable $e) {
                if ($opened) {
                    WriteGuard::abandon();
                }

                throw $e;
            }

            WriteGuard::close();

            return $result;
        };

        try {
            $result = $this->asOwner($actor, $run);
        } catch (NulInJsonb) {
            // Až po rollbacku transakce akce, aby se vrátily i zápisy před výsledkem nebo událostí.
            return self::rejectNul();
        }

        // Až po commitu: výjimka uvnitř by vrátila i zapsané odmítnutí.
        if (! $result instanceof Result) {
            throw $result;
        }
        if ($result->invocationId !== null) {
            $this->trail->record($result->invocationId, $result->replayed);
        }

        return $result;
    }

    /**
     * Úspěšný výsledek příkazu typu `$type`, který aktér pod klíčem `$idempotencyKey` už provedl,
     * nebo `null`. Nic neprovede ani nezapíše. Je slabší než přehrání v {@see self::run()}: vstup
     * příkazu neporovná (přehrání s jiným vstupem by skončilo `IdempotencyKeyConflict`) a zámek
     * klíče nebere, porovná jen vlastníka, klíč, typ příkazu a aktéra. Volat ji smí jen ten, komu
     * klíč patří celý: jedno volání s vlastním klíčem, které se při obnově opakuje se stejným
     * vstupem (volání nástroje parťáka, `TurnKey::call`). Slouží volání, které před akcí kontroluje
     * stav, jenž akce sama mění: obnova kontrolu přeskočí a vezme původní výsledek (nástroj
     * podržení termínu, review #401, B1).
     *
     * @param  class-string<Action>  $type
     */
    public function completed(Actor $actor, string $type, string $idempotencyKey): ?Result
    {
        $result = $this->asOwner($actor, fn () => InvocationLog::completed($actor, $type, $idempotencyKey));
        if ($result?->invocationId !== null) {
            $this->trail->record($result->invocationId, true);
        }

        return $result;
    }

    /**
     * Jak dopadl příkaz `$invocationId` firmy aktéra (i odmítnutý), ze záznamu příkazu; `null`, když takový
     * není nebo se ještě provádí. Nic neprovede ani nezapíše.
     */
    public function outcomeOf(Actor $actor, string $invocationId): ?Result
    {
        return $this->asOwner($actor, fn () => InvocationLog::find($actor, $invocationId));
    }

    /**
     * Konečný výsledek příkazu typu `$type` (úspěch nebo konflikt verze), který aktér pod
     * `$idempotencyKey` provedl a jehož vstup obsahuje `$input`, nebo `null`, když není hotový
     * ani neexistuje. Nic neprovede ani nezapíše a zámek klíče nebere. Na rozdíl od {@see self::completed()} vstup
     * porovná: klíč, který patří jinému příkazu, je `IdempotencyKeyConflict` jako při přehrání
     * v {@see self::run()}. Slouží požadavku z telefonu, který před akcí čeká na něco mimo
     * (registr firem): opakování hotové akce vrátí uložený výsledek, aniž by se ptalo ven (#414).
     * Vstup s NUL vrátí výsledek `Rejected` s `invocationId = null`.
     *
     * @param  class-string<Action>  $type
     * @param  array<string, mixed>  $input
     * @param  array<string, list<mixed>>  $oneOf  pole vstupu, kde stačí shoda s jednou z hodnot (místnost po přesměrování)
     *
     * @throws IdempotencyKeyConflict
     */
    public function completedWith(Actor $actor, string $type, string $idempotencyKey, array $input, array $oneOf = []): ?Result
    {
        try {
            return $this->asOwner($actor, fn () => InvocationLog::completedWith($actor, $type, $idempotencyKey, $input, $oneOf));
        } catch (NulInJsonb) {
            return self::rejectNul();
        }
    }

    /**
     * Poslední odmítnutí příkazu typu `$type`, který aktér pod `$idempotencyKey` poslal a jehož
     * vstup obsahuje `$input`, nebo `null`, když žádné není. Porovnává jako {@see self::completedWith()}.
     * Odmítnutí jinak konečné není a po nápravě se stejný příkaz provede znovu; tohle je pro
     * požadavek, kde stejný klíč dá vždy stejný výsledek (Píšu sám, #771).
     *
     * @param  class-string<Action>  $type
     * @param  array<string, mixed>  $input
     * @param  array<string, list<mixed>>  $oneOf  pole vstupu, kde stačí shoda s jednou z hodnot
     *
     * @throws IdempotencyKeyConflict
     */
    public function rejectedWith(Actor $actor, string $type, string $idempotencyKey, array $input, array $oneOf = []): ?Result
    {
        try {
            // Uložené `not_found` je při opakování zase 404 (#756 A7).
            return MissingAggregate::replay($this->asOwner($actor, fn () => InvocationLog::rejectedWith($actor, $type, $idempotencyKey, $input, $oneOf)));
        } catch (NulInJsonb) {
            return self::rejectNul();
        }
    }

    private static function rejectNul(): Result
    {
        return new Result(Outcome::Rejected, null, ['code' => NulInJsonb::CODE], NulInJsonb::REASON);
    }

    /**
     * Spustí `$work` v kontextu vlastníka aktéra: firmy, nebo uživatele u akce uživatele.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     *
     * @param-immediately-invoked-callable $work
     */
    private function asOwner(Actor $actor, Closure $work): mixed
    {
        if ($actor->companyId === null) {
            return UserContext::run($actor->id ?? throw new \LogicException('Uživatelská akce potřebuje ID.'), $work);
        }

        return CompanyContext::run($actor->companyId, $work);
    }

    private function execute(Actor $actor, Action $action, ?string $idempotencyKey, ?string $signature): Result|RejectedMissingAggregate
    {
        $createsOwner = $action instanceof CreatesOwner;
        if (! $createsOwner) {
            $this->requireOwner($actor);
        }
        $invocation = InvocationLog::start($actor, $action, $idempotencyKey);

        if ($invocation instanceof Result) {
            return $invocation;
        }

        try {
            return InvocationInput::forgetRefused($actor, $action, $this->attempt($actor, $action, $invocation, $signature, $createsOwner));
        } catch (ModelNotFoundException $e) {
            // Zákazník akce pod stropem i agregát v akci: cizí ID je odmítnutí jako ostatní (#756 A7).
            return new RejectedMissingAggregate(InvocationInput::forgetRefused($actor, $action, $this->finish($actor, $invocation, Outcome::Rejected, ['code' => MissingAggregate::CODE], MissingAggregate::REASON, $createsOwner)), $e);
        }
    }

    private function attempt(Actor $actor, Action $action, string $invocation, ?string $signature, bool $createsOwner): Result
    {
        if (($refusal = $this->memberRefusal($actor) ?? $this->riskRefusal($actor, $action)) !== null) {
            return $this->rejected($actor, $invocation, $refusal, $createsOwner);
        }

        foreach ($this->hardLimits as $limit) {
            if (($reason = $limit->check($actor, $action)) !== null) {
                return $this->finish($actor, $invocation, Outcome::RejectedHardLimit, reason: $reason, createsOwner: $createsOwner);
            }
        }

        $verifiedSignature = $signedBy = null;
        if ($action instanceof RequiresSignature && ! $this->grantReplacesSignature($actor, $action)) {
            if (($signedBy = $this->signatures->verify($actor, $action, $signature)) === null) {
                return $this->finish($actor, $invocation, Outcome::RejectedSignature, reason: self::CONFIRM_IN_PHONE, createsOwner: $createsOwner);
            }
            $verifiedSignature = $signature;
        }

        try {
            $data = Transaction::run(fn () => $action->handle(new ActionContext($actor, $invocation, $this->events, $verifiedSignature, $signedBy)));
        } catch (ConflictException $e) {
            return $this->finish($actor, $invocation, Outcome::Conflict, reason: $e->getMessage(), createsOwner: $createsOwner);
        } catch (Rejection $e) {
            return $this->rejected($actor, $invocation, $e, $createsOwner);
        }

        return $this->finish($actor, $invocation, Outcome::Ok, $data, createsOwner: $createsOwner);
    }

    private function rejected(Actor $actor, string $invocation, Rejection $rejection, bool $createsOwner): Result
    {
        $rejected = Result::rejected($rejection);

        return $this->finish($actor, $invocation, $rejected->outcome, $rejected->data, $rejected->reason, createsOwner: $createsOwner);
    }

    /**
     * Třída rizika typu akce (ADR 0041), dřív než pevné hranice a podpis: co aktér nesmí nikdy
     * (zákazník přes odkaz ani přes text zprávy nezmění pravidla, ceník ani cizí data), skončí
     * odmítnutím. Návrh místo provedení dělá brána nástrojů, ne tady; strop verdiktu aktéra (#344)
     * ale odmítne akci přísnější, než brána pustila, nebo jiného zákazníka, než pro kterého
     * rozhodla. Schválený odložený příkaz má strop výslovně, aktér bez stropu jen odmítnutí třídy.
     * Akce uživatele mění jen jeho vlastní data a třídu rizika nemají.
     */
    private function riskRefusal(Actor $actor, Action $action): ?Rejection
    {
        return $action instanceof UserAction ? null : $this->risk->refusal($actor, $action::class) ?? $this->risk->ceilingRefusal($actor, $action);
    }

    /**
     * Nahradí podpis povolení oblasti? Jen parťákovi za uživatele u akce, která to deklaruje
     * ({@see GrantReplacesSignature}): strop verdiktu výš ověřil, že povolení platí pro typ i
     * zákazníka akce. Podpis se pak neověřuje a akce ho nedostane.
     */
    private function grantReplacesSignature(Actor $actor, RequiresSignature $action): bool
    {
        return $action instanceof GrantReplacesSignature && $actor->assistsUser() && $actor->actsWithGrant();
    }

    /**
     * Parťák jedná jen za aktivního člena firmy (#212): tah běží asynchronně a člena mohli
     * odebrat, než se volání nástroje nebo odložený krok provede. Řemeslníka ověří HTTP vrstva.
     */
    private function memberRefusal(Actor $actor): ?Rejection
    {
        return $actor->assistsUser() && ! $this->members->isActive((string) $actor->id)
            ? new Rejection('not_a_member', 'Parťák jedná jen za aktivního člena firmy.')
            : null;
    }

    /** Zámek brání výmazu vlastníka před koncem akce; logovací spojení jej sdílí. */
    private function requireOwner(Actor $actor): void
    {
        $owner = Owner::of($actor);
        $row = DB::selectOne("select id from {$owner->table} where id = ? for key share", [$owner->id]);
        if ($row === null) {
            throw new RuntimeException("Vlastník příkazu {$actor->ownerKey()} neexistuje.");
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function finish(Actor $actor, string $invocation, Outcome $outcome, array $data = [], ?string $reason = null, bool $createsOwner = false): Result
    {
        if ($createsOwner) {
            $owner = Owner::of($actor);
            if (DB::scalar("select exists(select 1 from {$owner->table} where id = ?)", [$owner->id]) !== true) {
                if ($outcome === Outcome::Ok) {
                    throw new RuntimeException("Výsledek příkazu nejde zapsat, vlastník {$actor->ownerKey()} neexistuje ({$outcome->value}).");
                }

                // Odmítnuté založení vlastníka se nezapisuje (ADR 0035): záznam by patřil
                // neexistujícímu vlastníkovi. Volající dostane odmítnutí, rozpracovaný záznam zmizí.
                return InvocationLog::discard($actor, $invocation, $outcome, $data, $reason);
            }
        }

        return InvocationLog::finish($actor, $invocation, $outcome, $data, $reason);
    }
}
