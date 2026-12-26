<?php

namespace App\Http\Controllers\Voice;

use App\Domain\Ai\Spending\SpeechSpend;
use DateTimeImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Interní výkaz služby voice (#2446). Token telefonu neopravňuje k zápisu útraty. */
final class SpeechSpendController
{
    public function __invoke(Request $request, SpeechSpend $spend): Response
    {
        $secret = config('services.voice.spend_secret');
        if (! is_string($secret) || strlen(trim($secret)) < 32 || ! hash_equals('Bearer '.$secret, $request->header('Authorization') ?? '')) {
            return response()->noContent(401);
        }

        $data = $request->json()->all();
        $company = $data['company_id'] ?? null;
        $call = $data['call_id'] ?? null;
        $at = $data['occurred_at'] ?? null;
        $model = $data['model'] ?? null;
        $input = $data['input_tokens'] ?? null;
        $output = $data['output_tokens'] ?? null;
        if (! $request->isJson() || count($data) !== 6
            || ! is_string($company) || ! Str::isUuid($company)
            || ! is_string($call) || ! Str::isUuid($call)
            || ! is_int($at) || abs(time() - $at) > 600
            || ! is_string($model) || ! is_int($input) || ! is_int($output)
            || $input > 1_000_000 || $output > 1_000_000) {
            return response()->noContent(422);
        }

        try {
            $spend->record($company, $call, new DateTimeImmutable('@'.$at), $model, $input, $output);
        } catch (InvalidArgumentException) {
            return response()->noContent(422);
        }

        return response()->noContent();
    }
}
