<?php

namespace Tests\Support\Evals;

use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Společná příprava testů `evals:run`: vlastní složka reportů a testovací databáze jako
 * databáze evalu (`ai.evals.database`; příkaz jinou odmítne).
 */
final class EvalRuns
{
    private const string CALLS = '.model-calls.json';

    private const string JUDGMENTS = '.judgments.json';

    /** Nastaví složku reportů a databázi evalu; vrátí složku reportů (test ji na konci smaže). */
    public static function prepare(): string
    {
        $reports = TestDirectories::unique('evals');
        config(['ai.evals.reports' => $reports, 'ai.evals.database' => DB::scalar('select current_database()')]);

        return $reports;
    }

    /**
     * Report jediného běhu příkazu ve složce `$dir`.
     *
     * @return array<string, mixed>
     */
    public static function report(string $dir): array
    {
        return self::single($dir, fn (string $file) => ! str_ends_with($file, self::CALLS) && ! str_ends_with($file, self::JUDGMENTS));
    }

    /**
     * Export volání modelu (vedle reportu) jediného běhu příkazu ve složce `$dir`.
     *
     * @return array<string, mixed>
     */
    public static function calls(string $dir): array
    {
        return self::single($dir, fn (string $file) => str_ends_with($file, self::CALLS));
    }

    /** @return array<string, mixed> */
    public static function judgments(string $dir): array
    {
        return self::single($dir, fn (string $file) => str_ends_with($file, self::JUDGMENTS));
    }

    /**
     * @param  Closure(string): bool  $which
     * @return array<string, mixed>
     */
    private static function single(string $dir, Closure $which): array
    {
        $files = array_values(array_filter(glob($dir.'/*.json') ?: [], $which));
        expect($files)->toHaveCount(1);

        return json_decode((string) file_get_contents($files[0]), true, flags: JSON_THROW_ON_ERROR);
    }
}
