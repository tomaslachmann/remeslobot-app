<?php

namespace Tests\Support\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Internal\InvocationLog;
use App\Domain\Actions\Outcome;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * Ruční řádek záznamu příkazu firmy (`action_invocations`) pro stav, který `Actions::run` sám
 * nevytvoří: rozpracovaný pokus, odmítnutí s posunutým časem. Zapisuje jako uvnitř akce
 * ({@see InsideAction}) a vstup ukládá ve tvaru {@see InvocationLog::input()}.
 */
final class InvocationRows
{
    /** @param  array<string, mixed>  $columns  sloupce, které se liší od výchozích (`id`, `reason`, časy…) */
    public static function insert(Actor $actor, Action $action, string $idempotencyKey, Outcome $outcome, array $columns = []): void
    {
        $company = $actor->companyId ?? throw new LogicException('Záznam příkazu firmy potřebuje aktéra firmy.');
        InsideAction::run($company, fn () => DB::table('action_invocations')->insert($columns + [
            'id' => (string) Str::uuid7(), 'company_id' => $company,
            'actor_kind' => $actor->kind->value, 'actor_id' => $actor->id,
            'command_type' => $action::class, 'input' => InvocationLog::input($action),
            'idempotency_key' => $idempotencyKey, 'outcome' => $outcome->value,
            'created_at' => now(), 'updated_at' => now(),
        ]));
    }
}
