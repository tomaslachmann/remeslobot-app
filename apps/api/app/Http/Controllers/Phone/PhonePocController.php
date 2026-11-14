<?php

namespace App\Http\Controllers\Phone;

use App\Domain\Assistant\PhonePoc\PhoneCalls;
use App\Domain\Demo\DemoGuard;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Str;

/**
 * Spike #1006 (dočasné, do `main` nepatří): interní endpointy pro PoC hlasu `spikes/voice-s2s`.
 * Jen místně se stejnou pojistkou jako simulátor zákazníka ({@see DemoGuard}: `APP_ENV=local`
 * a falešné SMS) a jen pro firmu z konfigurace `phone_poc.company_id`: firma se nebere z požadavku.
 * Produkční kontrakt s podpisem HMAC staví #45.
 */
final class PhonePocController extends Controller
{
    public function __construct(private readonly PhoneCalls $calls) {}

    public function open(Request $request): JsonResponse
    {
        $from = $request->input('from');

        return $this->timed(fn (string $company) => $this->calls->open($company, $request->string('call_id')->toString(), is_string($from) && $from !== '' ? $from : null));
    }

    public function heard(Request $request, string $call): JsonResponse
    {
        return $this->timed(fn (string $company) => ['message_id' => $this->calls->heard($company, $call, $request->integer('seq'), $request->string('text')->toString())]);
    }

    public function said(Request $request, string $call): JsonResponse
    {
        return $this->timed(fn (string $company) => ['message_id' => $this->calls->said($company, $call, $request->integer('seq'), $request->string('text')->toString())]);
    }

    public function tool(Request $request, string $call, string $name): JsonResponse
    {
        return $this->timed(fn (string $company) => $this->calls->tool(
            $company, $call, $request->string('tool_call_id')->toString(), $name, self::inputJson($request),
        ));
    }

    public function handOff(string $call): JsonResponse
    {
        return $this->timed(fn (string $company) => ['proposal_id' => $this->calls->handOff($company, $call)]);
    }

    public function end(string $call): JsonResponse
    {
        return $this->timed(function (string $company) use ($call) {
            $this->calls->end($company, $call);

            return [];
        });
    }

    /** Vstup nástroje tak, jak ho poslal model: objekt zůstane objektem i prázdný, seznam seznamem. */
    private static function inputJson(Request $request): string
    {
        $body = json_decode($request->getContent(), false, 64, JSON_THROW_ON_ERROR);
        $input = is_object($body) && is_object($body->input ?? null) ? $body->input : new \stdClass;

        return json_encode($input, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param  callable(string): array<string, mixed>  $work
     */
    private function timed(callable $work): JsonResponse
    {
        $company = Config::get('phone_poc.company_id');
        abort_unless(DemoGuard::allows() && is_string($company) && Str::isUuid($company), 404);
        $started = hrtime(true);
        $data = $work($company);

        return response()->json([...$data, 'backend_ms' => (int) round((hrtime(true) - $started) / 1_000_000)]);
    }
}
