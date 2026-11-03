<?php

namespace Tests\Support\Evals;

use Illuminate\Support\Facades\DB;

/**
 * Společná příprava testů `evals:run`: vlastní složka reportů a testovací databáze jako
 * databáze evalu (`ai.evals.database`; příkaz jinou odmítne).
 */
final class EvalRuns
{
    /** Nastaví složku reportů a databázi evalu; vrátí složku reportů (test ji na konci smaže). */
    public static function prepare(): string
    {
        $reports = storage_path('framework/testing/evals-'.uniqid());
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
        $files = glob($dir.'/*.json') ?: [];
        expect($files)->toHaveCount(1);

        return json_decode((string) file_get_contents($files[0]), true, flags: JSON_THROW_ON_ERROR);
    }
}
