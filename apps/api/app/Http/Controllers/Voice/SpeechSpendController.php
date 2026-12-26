<?php

namespace App\Http\Controllers\Voice;

use App\Domain\Ai\Spending\SpeechSpend;
use DateTimeImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;

/** Interní výkaz služby voice (#2446) za jedno čtení nahlas. Cenu nikdy nepřijímá, jen spotřebu. */
final class SpeechSpendController
{
    /** Výkaz přijde hned po čtení; starší nebo budoucí čas by zapsal útratu do jiného dne. */
    private const int MAX_AGE_SECONDS = 600;

    private const array RULES = [
        'company_id' => ['required', 'uuid'],
        'call_id' => ['required', 'uuid'],
        // Začátek syntézy v unixových sekundách.
        'occurred_at' => ['required', 'integer:strict'],
        'model' => ['required', 'string', 'max:100'],
        'input_tokens' => ['required', 'integer:strict', 'between:0,1000000'],
        // Nula znamená, že poskytovatel zvukové tokeny neohlásil (přerušené čtení).
        'output_tokens' => ['required', 'integer:strict', 'between:0,1000000'],
        // Délka zvuku přijatého od poskytovatele v milisekundách, nejvýš hodina.
        'audio_ms' => ['sometimes', 'integer:strict', 'between:0,3600000'],
    ];

    public function __invoke(Request $request, SpeechSpend $spend): Response
    {
        $report = $request->isJson() ? $request->json()->all() : [];
        if (array_diff_key($report, self::RULES) !== [] || Validator::make($report, self::RULES)->fails()) {
            return response()->noContent(422);
        }

        /** @var array{company_id: string, call_id: string, occurred_at: int, model: string, input_tokens: int, output_tokens: int, audio_ms?: int} $report tvar zaručila validace */
        if (abs(time() - $report['occurred_at']) > self::MAX_AGE_SECONDS) {
            return response()->noContent(422);
        }

        try {
            $kept = $spend->record(
                $report['company_id'],
                $report['call_id'],
                new DateTimeImmutable('@'.$report['occurred_at']),
                $report['model'],
                $report['input_tokens'],
                $report['output_tokens'],
                $report['audio_ms'] ?? 0,
            );
        } catch (InvalidArgumentException) {
            return response()->noContent(422);
        }

        // 5xx voice opakuje se stejným ID, útrata se tak nepřičte dvakrát.
        return response()->noContent($kept ? 204 : 503);
    }
}
