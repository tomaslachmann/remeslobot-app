<?php

namespace App\Domain\Ai\Internal\Viewing;

use App\Domain\Ai\Calls\CallOverview;
use App\Domain\Ai\Calls\MicroUsd;
use App\Domain\Ai\Calls\ModelCalls;
use App\Domain\Ai\Calls\Secrets;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Prohlížení záznamů volání modelu v lokálním stacku (#411). Jen čte, nic nemaže.
 *
 * Přehled napříč firmami ukazuje jen technické údaje (úzká funkce, {@see ModelCalls::overview()}).
 * Obsah jednoho volání (zprávy, nástroje, odpověď: osobní údaje) čte aplikační rolí pod RLS
 * v kontextu firmy, které záznam patří; záznam evalu bez firmy aplikace nevidí. Klíče ani
 * hlavičky autorizace výstup neukáže ({@see Secrets}).
 */
final class ModelCallsCommand extends Command
{
    protected $signature = 'model:calls
        {id? : ID záznamu; ukáže jedno volání celé}
        {--purpose= : jen volání s tímto účelem (např. turn, eval)}
        {--company= : jen volání této firmy (UUID)}
        {--limit=20 : kolik posledních volání vypsat (nejvýš 500)}';

    protected $description = 'Poslední volání modelu (čas, účel, model, tokeny, útrata, firma), nebo jedno volání celé. Jen čte.';

    public function handle(): int
    {
        try {
            $company = self::uuid($this->option('company'), '--company');
            $id = self::uuid($this->argument('id'), 'ID záznamu');
        } catch (InvalidArgumentException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        return $id === null ? $this->list($company) : $this->show($id, $company);
    }

    private function list(?string $company): int
    {
        $purpose = $this->option('purpose');
        $calls = ModelCalls::overview(is_string($purpose) && $purpose !== '' ? $purpose : null, $company, max(1, (int) $this->option('limit')));

        $this->table(
            ['Čas', 'ID', 'Účel', 'Model', 'Stav', 'Tokeny vstup/výstup', 'Útrata USD', 'Firma'],
            array_map(fn (CallOverview $call) => [
                $call->createdAt, $call->id, $call->purpose, $call->model, $call->status,
                "{$call->inputTokens}/{$call->outputTokens}",
                $call->costMicroUsd === null ? '?' : MicroUsd::format($call->costMicroUsd),
                $call->companyId ?? 'eval',
            ], $calls),
        );

        return self::SUCCESS;
    }

    private function show(string $id, ?string $company): int
    {
        $call = ModelCalls::overview(companyId: $company, limit: 1, id: $id)[0] ?? null;

        if ($call === null) {
            $this->components->error("Volání {$id} neexistuje".($company === null ? '.' : " u firmy {$company}."));

            return self::FAILURE;
        }
        if ($call->companyId === null) {
            $this->components->error("Volání {$id} je eval bez firmy: aplikace ho pod RLS nečte. Volání evalu jsou v artefaktu eval-report vedle reportu.");

            return self::FAILURE;
        }
        $companyId = $call->companyId;
        $record = CompanyContext::run($companyId, fn () => ModelCalls::stored($id));

        if ($record === null) {
            $this->components->error("Volání {$id} firma {$companyId} pod RLS nevidí.");

            return self::FAILURE;
        }
        foreach (Transcript::of($record) as $line) {
            $this->line($line);
        }

        return self::SUCCESS;
    }

    /**
     * @throws InvalidArgumentException když hodnota není UUID
     */
    private static function uuid(mixed $value, string $name): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return is_string($value) && Str::isUuid($value) ? $value : throw new InvalidArgumentException("{$name} má být UUID.");
    }
}
