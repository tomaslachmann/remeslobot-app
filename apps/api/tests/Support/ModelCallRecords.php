<?php

namespace Tests\Support;

use App\Domain\Ai\Message;
use App\Domain\Ai\Model;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Company\Company;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/**
 * Volání modelu a čtení jeho záznamů (`model_calls`) pro testy záznamu, izolace a retence.
 * Všechny záznamy včetně evalů (bez firmy) čte retenční role.
 */
final class ModelCallRecords
{
    public const string QUESTION = 'Kolik stojí výměna baterie?';

    public static function prompt(string $text = self::QUESTION, string $purpose = 'test'): Prompt
    {
        return new Prompt(system: 'Jsi parťák řemeslníka.', messages: [Message::user($text)], purpose: $purpose);
    }

    public static function callFor(Company $company, string $text = self::QUESTION): Reply
    {
        return callModelFor($company, self::prompt($text));
    }

    public static function callEval(string $text = self::QUESTION): Reply
    {
        return app(Model::class)->reply(self::prompt($text, Prompt::PURPOSE_EVAL));
    }

    /**
     * @return Collection<int, stdClass>
     */
    public static function all(): Collection
    {
        return DB::connection(Connections::RETENTION)->table('model_calls')->orderBy('id')->get();
    }

    /**
     * Text dotazu (první zprávy) v každém záznamu.
     *
     * @param  Collection<int, mixed>  $records
     * @return list<string|null>
     */
    public static function questions(Collection $records): array
    {
        return $records->map(fn (object $record) => (is_string($record->request) ? json_decode($record->request, true) : $record->request)['messages'][0]['content'][0]['text'])->values()->all();
    }

    /**
     * Kolik sekund drží záznam: `retain_until - created_at`.
     */
    public static function retentionSeconds(): int
    {
        return (int) DB::connection(Connections::RETENTION)->scalar('select extract(epoch from retain_until - created_at) from model_calls');
    }

    /**
     * Řádek záznamu pro přímý zápis do tabulky.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function row(?string $companyId, array $overrides = []): array
    {
        return [
            'id' => (string) Str::uuid7(),
            'company_id' => $companyId,
            'purpose' => 'test',
            'provider' => 'fake',
            'model' => 'fake',
            'status' => 'ok',
            'request' => '{}',
            'latency_ms' => 1,
            'retention_days' => 30,
            ...$overrides,
        ];
    }
}
