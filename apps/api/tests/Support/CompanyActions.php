<?php

namespace Tests\Support;

use App\Domain\Actions\Action;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;

/**
 * Společné čtení a volání akcí v testech: akce za firmu přes `Actions::run` a čtení
 * v jejím kontextu. Modulové harnessy (`People`, `Jobs`) si nechávají jen své továrny.
 */
final class CompanyActions
{
    /** Bez aktéra běží akce jako systém firmy. */
    public static function run(Company $company, Action $action, ?string $key = null, ?Actor $actor = null): Result
    {
        return app(Actions::class)->run($actor ?? Actor::system($company->id), $action, $key);
    }

    public static function count(Company $company, string $table): int
    {
        return CompanyContext::run($company->id, fn () => DB::table($table)->count());
    }

    /**
     * @return list<array{type: string, aggregate_id: string, payload: array<string, mixed>}>
     */
    public static function events(Company $company, string $prefix): array
    {
        return CompanyContext::run($company->id, fn () => DB::table('domain_events')
            ->where('type', 'like', $prefix.'%')
            ->orderBy('seq')
            ->get(['type', 'aggregate_id', 'payload'])
            ->map(fn (object $event) => ['type' => $event->type, 'aggregate_id' => $event->aggregate_id, 'payload' => json_decode($event->payload, true)])
            ->all());
    }

    public static function string(mixed $value, string $message): string
    {
        return is_string($value) ? $value : throw new \UnexpectedValueException($message);
    }
}
