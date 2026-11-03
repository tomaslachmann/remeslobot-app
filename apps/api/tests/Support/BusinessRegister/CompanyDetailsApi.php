<?php

namespace Tests\Support\BusinessRegister;

use App\Domain\Users\AccessTokens;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Users\SignIns;
use Tests\TestCase;

/** Vlastník s firmou z registrace a čtení údajů firmy pro testy přes API. */
final class CompanyDetailsApi
{
    /** @return array{token: string, company: string, user: User} */
    public static function owner(TestCase $test): array
    {
        $token = SignIns::newUser($test);
        $user = new User;
        $user->id = (string) app(AccessTokens::class)->userId($token);

        return ['token' => $token, 'company' => (string) $test->withToken($token)->getJson('/api/me')->json('companies.0.id'), 'user' => $user];
    }

    /**
     * Hledání v registru tak, jak ho posílá mobil i seznámení: POST s JSON tělem.
     *
     * @param  array<string, mixed>  $body
     * @return TestResponse<Response>
     */
    public static function search(TestCase $test, string $token, string $company, array $body): TestResponse
    {
        return $test->withToken($token)->postJson("/api/companies/{$company}/business-register/search", $body);
    }

    public static function version(TestCase $test, string $token, string $company): int
    {
        return (int) $test->withToken($token)->getJson("/api/companies/{$company}/details")->assertOk()->json('version');
    }

    /** @return list<array{type: string, payload: array<string, mixed>}> */
    public static function events(string $company): array
    {
        return CompanyContext::run($company, fn () => DB::table('domain_events')
            ->where('type', 'company.details_confirmed')->orderBy('seq')->get(['type', 'payload'])
            ->map(fn (object $event) => ['type' => $event->type, 'payload' => json_decode($event->payload, true)])->all());
    }
}
