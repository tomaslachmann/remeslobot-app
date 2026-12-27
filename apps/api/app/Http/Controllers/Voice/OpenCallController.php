<?php

namespace App\Http\Controllers\Voice;

use App\Domain\Actions\Rejection;
use App\Domain\PhoneCalls\PhoneCalls;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Začátek hovoru od služby voice (#255) podle kontraktu `packages/contracts/phone/open-call.json`. */
final class OpenCallController
{
    private const string PHONE = '/^\+[1-9][0-9]{6,14}\z/';

    /** Všechna pole požadavku; jiná kontrakt nemá. */
    private const array FIELDS = [
        'call_id' => '/^[A-Za-z0-9_-]{1,255}\z/',
        'called_number' => self::PHONE,
        'caller_number' => self::PHONE,
        'started_at' => '/^[1-9]\d{3}-\d{2}-\d{2}T([01]\d|2[0-3]):[0-5]\d:[0-5]\d(\.\d+)?Z\z/',
    ];

    /** @throws Rejection `invalid_request`, `unknown_number` */
    public function __invoke(Request $request, PhoneCalls $calls): JsonResponse
    {
        // Syrové tělo: `$request->json()` už má ořezané texty a z prázdného `null`, takže by prošlo i skryté číslo jako "".
        $call = json_decode($request->getContent(), true);
        if (! is_array($call) || ! self::valid($call)) {
            throw new Rejection('invalid_request', 'Požadavek neodpovídá kontraktu.');
        }

        /** @var array{call_id: string, called_number: string, caller_number: string|null, started_at: string} $call tvar zaručila kontrola */
        return response()->json($calls->open($call['call_id'], $call['called_number'], $call['caller_number'], CarbonImmutable::parse($call['started_at'])));
    }

    /** @param  array<mixed>  $call */
    private static function valid(array $call): bool
    {
        if (array_diff_key($call, self::FIELDS) !== [] || array_diff_key(self::FIELDS, $call) !== []) {
            return false;
        }
        foreach (self::FIELDS as $field => $pattern) {
            $value = $call[$field];
            if (! ($field === 'caller_number' && $value === null) && ! (is_string($value) && preg_match($pattern, $value) === 1)) {
                return false;
            }
        }

        // Den, který v kalendáři není (30. února), je jen varování.
        return is_string($call['started_at']) && date_parse($call['started_at'])['warning_count'] === 0;
    }
}
