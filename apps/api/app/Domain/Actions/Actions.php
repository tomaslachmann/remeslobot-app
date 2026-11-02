<?php

namespace App\Domain\Actions;

use App\Domain\Actions\Internal\InvocationLog;
use App\Domain\Actions\Internal\WriteGuard;
use App\Domain\Events\EventLog;
use App\Support\Tenancy\CompanyContext;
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
    /**
     * @param  iterable<HardLimit>  $hardLimits
     */
    public function __construct(
        private readonly iterable $hardLimits,
        private readonly SignatureVerifier $signatures,
        private readonly EventLog $events,
    ) {}

    public function run(Actor $actor, Action $action, ?string $idempotencyKey = null, ?string $signature = null): Result
    {
        return CompanyContext::run($actor->companyId, function () use ($actor, $action, $idempotencyKey, $signature) {
            $opened = false;

            try {
                WriteGuard::open(strtolower($actor->companyId));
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
        });
    }

    private function execute(Actor $actor, Action $action, ?string $idempotencyKey, ?string $signature): Result
    {
        $invocation = InvocationLog::start($actor, $action, $idempotencyKey);

        if ($invocation instanceof Result) {
            return $invocation;
        }

        foreach ($this->hardLimits as $limit) {
            if (($reason = $limit->check($actor, $action)) !== null) {
                return $this->finish($actor, $invocation, Outcome::RejectedHardLimit, reason: $reason);
            }
        }

        if ($action instanceof RequiresSignature && ! $this->signatures->verify($actor, $action, $signature)) {
            return $this->finish($actor, $invocation, Outcome::RejectedSignature, reason: 'Chybí platný podpis zařízení.');
        }

        try {
            $data = DB::transaction(fn () => $action->handle(new ActionContext($actor, $invocation, $this->events)));
        } catch (ConflictException $e) {
            return $this->finish($actor, $invocation, Outcome::Conflict, reason: $e->getMessage());
        } catch (Rejection $e) {
            return $this->finish($actor, $invocation, Outcome::Rejected, ['code' => $e->reasonCode, ...$e->data], $e->getMessage());
        }

        return $this->finish($actor, $invocation, Outcome::Ok, $data);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function finish(Actor $actor, string $invocation, Outcome $outcome, array $data = [], ?string $reason = null): Result
    {
        // Cizí klíč záznamu příkazu na firmu je odložený (CreateCompany zakládá firmu až
        // v akci). Existenci firmy proto ověříme před každým zapsaným výsledkem, aby
        // chyba vznikla uvnitř akce i při vnoření, a ne až při commitu.
        if (DB::scalar('select exists(select 1 from companies where id = ?)', [$actor->companyId]) !== true) {
            // Typicky odmítnutá CreateCompany: odmítnutí nejde zapsat, firma ještě neexistuje.
            throw new RuntimeException("Výsledek příkazu nejde zapsat, firma {$actor->companyId} neexistuje ({$outcome->value}).");
        }

        return InvocationLog::finish($invocation, $outcome, $data, $reason);
    }
}
