<?php

namespace App\Domain\Actions;

use App\Domain\Actions\Internal\Owner;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Vstup záznamu příkazu, který se má skutečně zapomenout (#284, zakladatel 9. 11. 2026: „Paměť
 * a vstup příkazu“): záznam příkazu drží veřejné vlastnosti akce, tedy i text, který akce
 * zapsala. Jediné místo, kudy ho smí vyprázdnit jiný modul; do tabulky záznamů sám nesahá.
 * Jde to jen u akcí se značkou {@see ForgettableInput}.
 *
 * Vyprázdní se vstup záznamu, jeho dalších pokusů se stejným idempotenčním klíčem (klíč patří
 * jednomu příkazu, nesou stejný vstup) a všech odmítnutých pokusů téhož typu u téhož vlastníka:
 * odmítnutý pokus nic neprovedl, takže z něj nejde poznat, čí text nese, a auditní stopa se
 * neztratí (záznam, výsledek i důvod zůstávají). Opakování původního příkazu se stejným klíčem
 * pak skončí `IdempotencyKeyConflict` (vstup už nesedí), takže se zapomenuté znovu nezapíše.
 */
final class InvocationInput
{
    private const array REJECTED = [Outcome::Rejected, Outcome::RejectedHardLimit, Outcome::RejectedSignature];

    /**
     * Volá se uvnitř akce (`$context`) vlastníka, kterému záznam patří. Záznam jiného typu než
     * `$type` nechá být.
     *
     * @param  class-string<Action>  $type
     *
     * @throws LogicException typ nenese {@see ForgettableInput}
     */
    public static function clear(ActionContext $context, string $invocationId, string $type): void
    {
        if (! is_a($type, ForgettableInput::class, true)) {
            throw new LogicException("Vstup příkazu {$type} vyprázdnit nejde: akce nenese ForgettableInput.");
        }
        $owner = Owner::of($context->actor);
        $attempts = fn (): Builder => DB::table($owner->invocationTable)->where($owner->column, $owner->id)->where('command_type', $type);
        $key = $attempts()->where('id', $invocationId)->value('idempotency_key');

        // Už vyprázdněné záznamy nechá být: další zapomenutí jim nepřepisuje `updated_at`.
        $attempts()
            ->whereRaw("input <> '{}'::jsonb")
            ->where(function (Builder $attempt) use ($invocationId, $key): void {
                $attempt->where('id', $invocationId)->orWhereIn('outcome', array_map(fn (Outcome $outcome) => $outcome->value, self::REJECTED));
                if (is_string($key)) {
                    $attempt->orWhere('idempotency_key', $key);
                }
            })
            ->update(['input' => '{}', 'updated_at' => now()]);
    }
}
