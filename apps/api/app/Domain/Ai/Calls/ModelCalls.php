<?php

namespace App\Domain\Ai\Calls;

use App\Domain\Ai\Canonical\Codec;
use App\Domain\Ai\Canonical\UnsupportedFormatVersion;
use App\Domain\Ai\Internal\Recording\ModelCall;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Čtení záznamů volání modelu (`model_calls`) kodekem. Čte se hlavním spojením pod RLS, tedy
 * v `CompanyContext::run()` firmy, které záznamy patří.
 *
 * Záznam jiné verze kanonického formátu se nemigruje. Obnova tahu ho nepřeskočí (vynechaný krok
 * by znamenal znovu provedené nástroje), ale selže a tah skončí zálohou podle režimu; admin
 * pohled a export do eval sady ho přeskočí s varováním. Totéž platí pro záznam, který kodek
 * nepřečte kvůli tvaru (porušený invariant bez nové verze formátu, ručně upravený řádek).
 *
 * @phpstan-import-type Row from CallOverview
 */
final class ModelCalls
{
    /**
     * Záznam pro obnovu tahu.
     *
     * @throws UnsupportedFormatVersion když je záznam v jiné verzi formátu
     * @throws InvalidArgumentException když záznam nemá kanonický tvar
     * @throws ModelNotFoundException když záznam neexistuje nebo patří jiné firmě
     */
    public static function restore(string $id): RecordedCall
    {
        return self::decode(ModelCall::query()->findOrFail($id));
    }

    /**
     * Záznamy pro admin pohled a export do eval sady, od nejstaršího. Záznamy jiné verze
     * formátu nebo nečitelného tvaru vynechá a zapíše varování.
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
            } catch (InvalidArgumentException $e) {
                Log::warning('Záznam volání modelu nemá kanonický tvar, přeskočen.', ['model_call_id' => $row->id, 'reason' => $e->getMessage()]);
            }
        }

        return $calls;
    }

    /**
     * Přehled záznamů od nejnovějšího napříč firmami, bez obsahu: jen čas, firma, účel, model,
     * stav, tokeny a útrata (úzká funkce `model_call_overview`, ADR 0038). Obsah se čte
     * {@see self::stored()} v kontextu firmy záznamu.
     *
     * @return list<CallOverview>
     */
    public static function overview(?string $purpose = null, ?string $companyId = null, int $limit = 20, ?string $id = null): array
    {
        /** @var list<Row> $rows */
        $rows = DB::select('select * from model_call_overview(?, ?, ?, ?)', [$id, $purpose, $companyId, $limit]);

        return array_map(CallOverview::of(...), $rows);
    }

    /**
     * Celý záznam ke čtení ({@see CallRecord::readable()}) pod RLS: jen záznam firmy z
     * `CompanyContext::run()`, jinak `null`.
     *
     * @return array<string, mixed>|null
     */
    public static function stored(string $id): ?array
    {
        $row = ModelCall::query()->find($id);

        return $row === null ? null : CallRecord::readable($row->getAttributes());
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
