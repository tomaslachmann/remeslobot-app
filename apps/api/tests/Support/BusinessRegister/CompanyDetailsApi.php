<?php

namespace Tests\Support\BusinessRegister;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Users\AccessTokens;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Actions\RunStatement;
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
     * Dá firmě IČO a plátcovství DPH, jaké by měla po podepsané kartě; trasy API je samy nezmění (#1498).
     * Verzi firmy nemění.
     */
    public static function identified(string $company, ?string $ico, bool $vatPayer): void
    {
        app(Actions::class)->run(Actor::system($company), new RunStatement(
            'update companies set ico = ?, vat_payer = ?, dic = ? where id = ?',
            [$ico, $vatPayer ? 'true' : 'false', $vatPayer ? 'CZ7801011234' : null, $company],
        ));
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
