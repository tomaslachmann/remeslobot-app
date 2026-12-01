<?php

namespace Tests\Support;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Memories\Actions\ForgetMemory;
use App\Domain\Memories\Actions\RememberMemory;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Harness pro testy paměti: zápis, oprava a zapomenutí přes `Actions::run` za řemeslníka a čtení
 * v kontextu firmy.
 */
final class Memories
{
    /** Tabulky, kam zápis paměti sahá: paměť sama, záznam příkazu a log událostí. */
    private const array TRACES = ['memories', 'action_invocations', 'domain_events'];

    public static function remember(
        Company $company,
        string $text,
        string $subjectType = 'none',
        ?string $subjectId = null,
        string $kind = 'fact',
        string $origin = 'said',
        ?string $supersedes = null,
        ?Actor $actor = null,
        ?string $key = null,
        bool $aboutMoney = false,
    ): Result {
        return CompanyActions::run($company, new RememberMemory($subjectType, $subjectId, $kind, $text, $origin, supersedes: $supersedes, aboutMoney: $aboutMoney), $key, $actor ?? self::tradesman($company));
    }

    public static function forget(Company $company, string $memoryId, ?Actor $actor = null): Result
    {
        return CompanyActions::run($company, new ForgetMemory($memoryId), actor: $actor ?? self::tradesman($company));
    }

    /** ID paměti z výsledku akce; odmítnutí shodí test se jménem důvodu. */
    public static function id(Result $result): string
    {
        return CompanyActions::string($result->data['memory_id'] ?? null, 'Akce paměť nezapsala: '.json_encode($result->data));
    }

    public static function tradesman(Company $company): Actor
    {
        return Actor::tradesman($company->id, (string) Str::uuid7());
    }

    /**
     * Uložený řádek paměti, jak je v databázi.
     *
     * @return array<string, mixed>
     */
    public static function stored(Company $company, string $id): array
    {
        return (array) CompanyContext::run($company->id, fn () => DB::table('memories')->where('id', $id)->first());
    }

    /**
     * Paměti firmy, jak jsou v databázi, od nejstarší.
     *
     * @return list<array<string, mixed>>
     */
    public static function all(Company $company): array
    {
        return CompanyContext::run($company->id, fn () => DB::table('memories')->orderBy('id')->get()->map(fn (object $row) => (array) $row)->all());
    }

    /**
     * Surový řádek paměti pro zápis mimo akci paměti (testy databázových pojistek).
     *
     * @param  array<string, mixed>  $columns
     * @return array<string, mixed>
     */
    public static function row(Company $company, array $columns = []): array
    {
        return $columns + [
            'id' => (string) Str::uuid7(), 'company_id' => $company->id, 'subject_type' => 'none', 'kind' => 'fact',
            'text' => 'Zvonit dvakrát.', 'origin' => 'said', 'created_at' => now(), 'updated_at' => now(),
        ];
    }

    /**
     * Vstupy všech záznamů příkazů daného typu ve firmě, od nejstaršího.
     *
     * @param  class-string  $type
     * @return list<mixed>
     */
    public static function inputs(Company $company, string $type): array
    {
        return CompanyContext::run($company->id, fn () => DB::table('action_invocations')->where('command_type', $type)->orderBy('id')->pluck('input')
            ->map(fn (mixed $input) => json_decode(CompanyActions::string($input, 'Záznam příkazu nemá vstup.'), true))->all());
    }

    /** Vstup záznamu příkazu, který paměť zapsal. */
    public static function writeInput(Company $company, string $memoryId): mixed
    {
        $invocationId = self::stored($company, $memoryId)['invocation_id'] ?? null;
        $input = CompanyContext::run($company->id, fn () => DB::table('action_invocations')->where('id', $invocationId)->value('input'));

        return json_decode(CompanyActions::string($input, 'Paměť nemá záznam příkazu.'), true);
    }

    /** Všechno, co firma po zápisech paměti drží v paměti, záznamech příkazů a událostech, jako jeden text. */
    public static function traces(Company $company): string
    {
        return CompanyContext::run($company->id, fn () => (string) json_encode(
            array_map(fn (string $table) => DB::table($table)->get()->all(), self::TRACES),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        ));
    }

    public static function count(Company $company): int
    {
        return CompanyActions::count($company, 'memories');
    }
}
