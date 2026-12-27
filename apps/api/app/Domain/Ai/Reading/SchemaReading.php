<?php

namespace App\Domain\Ai\Reading;

use App\Domain\Ai\ConfiguredModel;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\StopReason;
use App\Support\Tenancy\CompanyContext;
use Closure;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use UnexpectedValueException;

/**
 * Přečtení fotky modelem do výstupního schématu: jedno volání bez nástrojů a převod odpovědi (účtenka #504 a její položky
 * #1463, ceník z fotky #63). Pokyn, schéma a ověření polí patří čtenáři, tady je jen společné volání a jeho selhání.
 *
 * Selhání nikdy neskončí výjimkou: výpadek modelu, odmítnutí, uříznutá odpověď i výstup mimo schéma jsou `null` a jdou do
 * logu bez obsahu fotky. Neplatná konfigurace modelu selhání čtení není, tu odmítne už start aplikace (`StartupCheck`).
 */
final class SchemaReading
{
    /**
     * @template T of object|array
     *
     * @param  Closure(array<string, mixed>): ?T  $parse  ověří pole odpovědi; `null`, když ji nejde použít
     * @return T|null
     */
    public static function read(ConfiguredModel $model, Prompt $prompt, Closure $parse): object|array|null
    {
        // Volání bez firmy odmítne už port (záznam volání).
        $context = ['company_id' => CompanyContext::current(), 'purpose' => $prompt->purpose];

        try {
            $reply = $model->port()->reply($prompt);
            $reading = $reply->stopReason === StopReason::EndTurn ? $parse($reply->outputObject()) : null;
        } catch (ModelFailed|InvalidArgumentException|UnexpectedValueException $e) {
            Log::warning('Fotku se nepodařilo přečíst.', [...$context, 'exception' => $e]);

            return null;
        }
        if ($reading === null) {
            Log::warning('Čtení fotky vrátilo odpověď, kterou nejde použít.', [...$context, 'stop_reason' => $reply->stopReason->value]);
        }

        return $reading;
    }
}
