<?php

namespace App\Domain\Memories\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\InvocationInput;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Memories\Events\MemoryForgotten;
use App\Domain\Memories\Memory;
use App\Domain\Memories\Traces\MemoryTrace;
use App\Domain\Memories\Traces\MemoryTraces;
use Carbon\CarbonImmutable;

/**
 * „Tohle zapomeň“ (CONTEXT: Paměť; návrh §4.3, #284): Bára to opravdu zapomene. Text paměti
 * zmizí (`text` i generovaný `text_tsv`) a zbude kostra: `forgotten_at`, subjekt a `kind`.
 * Zapomene se celá věc, tedy i starší znění, která tahle paměť opravila; jinak by po „klíče
 * jsou u sousedky, ne pod rohožkou“ a „tohle zapomeň“ zůstalo v řádku to o rohožce.
 *
 * Text nezůstane ani ve vstupu příkazu, který paměť zapsal ({@see InvocationInput}; zakladatel
 * 9. 11. 2026: „Paměť a vstup příkazu“), ani ve vstupu odmítnutých pokusů o zápis paměti: ty
 * nic nezapsaly, takže z nich nejde poznat, čí text nesou, a vyprázdní se ve firmě všechny. Události a výsledky akcí paměti text nenesly nikdy.
 * Slova zmizí i odtud, odkud je Bára má, když to místo má stopu ({@see MemoryTrace}): u poznámky
 * od zákazníka z otázky řemeslníkovi a ze vstupu příkazu, který otázku založil (#907).
 * Věta v rozhovoru zůstává a záznam volání modelu vyprší retencí 30 dní (ADR 0040).
 *
 * Opakované zapomenutí nic nezmění a nezapíše událost. Zapomíná, kdo jedná za řemeslníka;
 * zákazník paměť nezmění (`CustomerNever`).
 *
 * Volá ji nástroj `forget_memory` v režimu `tradesman` (#905).
 */
final readonly class ForgetMemory implements Action, CustomerNever, FreeForUser
{
    public function __construct(public string $memoryId) {}

    public function handle(ActionContext $context): array
    {
        $now = CarbonImmutable::now();
        $emptied = [];
        $next = $this->memoryId;

        // Od zapomínané paměti zpět po opravách až k první; zámky se berou vždy tímto směrem.
        while ($next !== null) {
            $memory = LockedAggregate::find(Memory::class, $next);
            $next = $memory->supersedes_id;
            if ($memory->text === null) {
                continue;
            }
            $memory->update(['text' => null, 'forgotten_at' => $memory->forgotten_at ?? $now]);
            if ($memory->invocation_id !== null) {
                InvocationInput::clear($context, $memory->invocation_id, RememberMemory::class);
            }
            $trace = $memory->origin_ref === null ? [] : app(MemoryTraces::class)->find($memory->origin->value)?->erase($memory->origin_ref) ?? [];
            foreach ($trace as $record) {
                InvocationInput::clearRecord($context, $record['invocation'], $record['type'], $record['result']);
            }
            $context->record(MemoryForgotten::class, $memory->id, ['requested' => $memory->id === strtolower($this->memoryId)]);
            $emptied[] = $memory->id;
        }

        return ['memory_id' => strtolower($this->memoryId), 'emptied_ids' => $emptied];
    }
}
