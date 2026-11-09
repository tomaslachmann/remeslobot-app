<?php

namespace App\Domain\Actions;

use App\Domain\Actions\Internal\Owner;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Vstup záznamu příkazu, který se má skutečně zapomenout (#284, zakladatel 9. 11. 2026: „Paměť
 * a vstup příkazu“): záznam příkazu drží veřejné vlastnosti akce, tedy i text, který akce
 * zapsala. Jediné místo, kudy ho smí vyprázdnit jiný modul; do tabulky záznamů sám nesahá.
 *
 * Vyprázdní se vstup všech pokusů téhož příkazu: i odmítnutých pokusů se stejným idempotenčním
 * klíčem, protože klíč patří jednomu příkazu a nesou stejný vstup. Záznam, výsledek i důvod
 * zůstávají. Opakování původního příkazu se stejným klíčem pak skončí `IdempotencyKeyConflict`
 * (vstup už nesedí), takže se zapomenuté znovu nezapíše.
 */
final class InvocationInput
{
    /**
     * Volá se uvnitř akce (`$context`) vlastníka, kterému záznam patří. Záznam jiného typu než
     * `$type` nechá být: modul smí vyprázdnit jen vstup vlastních akcí.
     *
     * @param  class-string<Action>  $type
     */
    public static function clear(ActionContext $context, string $invocationId, string $type): void
    {
        $owner = Owner::of($context->actor);
        $attempts = fn (): Builder => DB::table($owner->invocationTable)->where($owner->column, $owner->id)->where('command_type', $type);
        $key = $attempts()->where('id', $invocationId)->value('idempotency_key');

        $attempts()
            ->where(fn (Builder $attempt) => is_string($key)
                ? $attempt->where('id', $invocationId)->orWhere('idempotency_key', $key)
                : $attempt->where('id', $invocationId))
            ->update(['input' => '{}', 'updated_at' => now()]);
    }
}
