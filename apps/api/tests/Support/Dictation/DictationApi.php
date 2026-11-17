<?php

namespace Tests\Support\Dictation;

use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Http\IdempotencyKey;
use Tests\TestCase;

/**
 * Diktát přes API tak, jak ho posílá gateway hlasu (#108): začátek, okna s narůstajícím `seq`
 * a všemi finálními segmenty diktátu, konec a odpovědi na otázky po domluvení.
 */
final class DictationApi
{
    public const string WINDOW = '/companies/{company}/dictations/{dictation}/windows';

    public const string FINISH = '/companies/{company}/dictations/{dictation}/finish';

    public const string START = '/companies/{company}/dictations';

    public const string ANSWERS = '/companies/{company}/dictations/{dictation}/answers';

    /** @return TestResponse<Response> */
    public static function start(TestCase $test, string $token, string $company): TestResponse
    {
        return $test->withToken($token)->postJson("/api/companies/{$company}/dictations", [], IdempotencyKey::header());
    }

    /** Začne diktát a vrátí jeho ID. */
    public static function started(TestCase $test, string $token, string $company): string
    {
        return (string) self::start($test, $token, $company)->assertOk()->json('id');
    }

    /**
     * @param  list<string>  $texts  finální segmenty diktátu až po toto okno (`s1`, `s2`… v pořadí)
     * @return TestResponse<Response>
     */
    public static function window(TestCase $test, string $token, string $company, string $dictation, int $seq, array $texts): TestResponse
    {
        return $test->withToken($token)->postJson("/api/companies/{$company}/dictations/{$dictation}/windows", ['seq' => $seq, 'segments' => self::segments($texts)]);
    }

    /** @return TestResponse<Response> */
    public static function finish(TestCase $test, string $token, string $company, string $dictation): TestResponse
    {
        return $test->withToken($token)->postJson("/api/companies/{$company}/dictations/{$dictation}/finish");
    }

    /**
     * Odpověď na otázku po domluvení `$question` (tak, jak ji vrátil stav diktátu): `slot` a `value`.
     *
     * @param  array<string, mixed>  $question
     * @param  array<string, mixed>|null  $value
     * @param  array<string, string>|null  $key  hlavička `Idempotency-Key`; bez ní nový klíč
     * @return TestResponse<Response>
     */
    public static function answer(TestCase $test, string $token, string $company, string $dictation, array $question, ?string $slot, ?array $value = null, ?array $key = null): TestResponse
    {
        return $test->withToken($token)->postJson(
            "/api/companies/{$company}/dictations/{$dictation}/answers",
            ['slots' => $question['slots'], 'correction' => $question['correction'], 'slot' => $slot, 'value' => $value],
            $key ?? IdempotencyKey::header(),
        );
    }

    /**
     * Segmenty `s1`, `s2`… s texty v pořadí, po sekundě řeči.
     *
     * @param  list<string>  $texts
     * @return list<array{segment_id: string, text: string, start_ms: int, end_ms: int}>
     */
    public static function segments(array $texts): array
    {
        return array_map(fn (int $i) => ['segment_id' => 's'.($i + 1), 'text' => $texts[$i], 'start_ms' => $i * 1000, 'end_ms' => $i * 1000 + 900], array_keys($texts));
    }
}
