<?php

namespace App\Domain\Ai\Calls;

use App\Domain\Ai\Canonical\Codec;
use App\Domain\Ai\Canonical\UnsupportedFormatVersion;
use App\Domain\Ai\Internal\Recording\ModelCall;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Log;

/**
 * Čtení záznamů volání modelu (`model_calls`) kodekem. Čte se hlavním spojením pod RLS, tedy
 * v `CompanyContext::run()` firmy, které záznamy patří.
 *
 * Záznam jiné verze kanonického formátu se nemigruje. Obnova tahu ho nepřeskočí (vynechaný krok
 * by znamenal znovu provedené nástroje), ale selže a tah skončí zálohou podle režimu; admin
 * pohled a export do eval sady ho přeskočí s varováním.
 */
final class ModelCalls
{
    /**
     * Záznam pro obnovu tahu.
     *
     * @throws UnsupportedFormatVersion když je záznam v jiné verzi formátu
     * @throws ModelNotFoundException když záznam neexistuje nebo patří jiné firmě
     */
    public static function restore(string $id): RecordedCall
    {
        return self::decode(ModelCall::query()->findOrFail($id));
    }

    /**
     * Záznamy pro admin pohled a export do eval sady, od nejstaršího. Záznamy jiné verze
     * formátu vynechá a zapíše varování.
     *
     * @return list<RecordedCall>
     */
    public static function readable(string ...$ids): array
    {
        $calls = [];

        foreach (ModelCall::query()->whereIn('id', $ids)->orderBy('created_at')->orderBy('id')->get() as $row) {
            try {
                $calls[] = self::decode($row);
            } catch (UnsupportedFormatVersion $e) {
                Log::warning('Záznam volání modelu je v jiné verzi formátu, přeskočen.', ['model_call_id' => $row->id, 'reason' => $e->getMessage()]);
            }
        }

        return $calls;
    }

    private static function decode(ModelCall $row): RecordedCall
    {
        return new RecordedCall(
            $row->id,
            $row->model,
            Codec::promptFromCanonical($row->request),
            $row->response === null ? null : Codec::replyFromCanonical($row->response)->recordedAs($row->id),
        );
    }
}
