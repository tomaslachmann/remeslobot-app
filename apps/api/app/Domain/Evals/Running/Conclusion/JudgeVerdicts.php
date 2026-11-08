<?php

namespace App\Domain\Evals\Running\Conclusion;

use Throwable;

/**
 * `sol-verdicts.json` od soudce (ADR 0045, #569). Čtení nikdy nespadne: soubor, který chybí, nejde
 * přečíst nebo patří k jinému běhu, znamená u každé položky „neposouzeno“, ne úspěch.
 */
final readonly class JudgeVerdicts
{
    private const array VERDICTS = ['holds', 'fails', 'unsure'];

    /**
     * @param  array<string, JudgeVerdict>  $verdicts  podle id položky exportu
     * @param  string|null  $missing  proč verdikty chybí všechny; `null` = soubor je v pořádku
     */
    private function __construct(
        private array $verdicts,
        public ?string $model,
        public ?float $spendUsd,
        public ?string $missing,
    ) {}

    private static function missing(string $reason): self
    {
        return new self([], null, null, $reason);
    }

    /** @param string $exportFile jméno exportu, ze kterého verdikty musí být */
    public static function read(string $path, string $exportFile): self
    {
        if ($path === '' || ! is_file($path)) {
            return self::missing('soubor verdiktů chybí, soudce nedoběhl');
        }
        try {
            $document = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return self::missing('soubor verdiktů nejde přečíst');
        }
        if (! is_array($document) || ($document['format_version'] ?? null) !== 1 || ! is_array($document['rows'] ?? null)) {
            return self::missing('soubor verdiktů má neznámý tvar');
        }
        if (($document['export_file'] ?? null) !== $exportFile) {
            return self::missing('verdikty patří k jinému běhu');
        }
        $model = is_string($document['judge'] ?? null) ? $document['judge'] : null;
        $verdicts = [];
        foreach ($document['rows'] as $row) {
            if (is_array($row) && is_string($row['id'] ?? null)) {
                $verdicts[$row['id']] = isset($verdicts[$row['id']]) ? JudgeVerdict::notJudged('soudce položku vrátil vícekrát') : self::row($row, $model);
            }
        }
        $spend = $document['openai_cost_usd'] ?? null;

        return new self($verdicts, $model, is_numeric($spend) ? (float) $spend : null, null);
    }

    /** @param int $claims kolik tvrzení položka má; verdikt jen k části z nich není verdikt */
    public function of(string $id, int $claims): JudgeVerdict
    {
        $verdict = $this->verdicts[$id] ?? JudgeVerdict::notJudged($this->missing ?? 'soudce položku neposoudil');

        return $verdict->judged() && count($verdict->claims) !== $claims ? JudgeVerdict::notJudged('soudce neposoudil všechna tvrzení') : $verdict;
    }

    /** @param array<mixed> $row */
    private static function row(array $row, ?string $model): JudgeVerdict
    {
        $reason = is_string($row['sol_reason'] ?? null) ? $row['sol_reason'] : 'soudce nedoběhl';
        if (($row['status'] ?? null) !== 'judged' || ! is_array($row['sol_verdicts'] ?? null) || $row['sol_verdicts'] === []) {
            return JudgeVerdict::notJudged($reason);
        }
        $claims = [];
        foreach ($row['sol_verdicts'] as $claim) {
            if (! is_array($claim) || ! is_string($claim['claim'] ?? null) || ! in_array($claim['verdict'] ?? null, self::VERDICTS, true)) {
                return JudgeVerdict::notJudged('verdikt soudce nejde přečíst');
            }
            /** @var string $text */
            $text = $claim['verdict'];
            $claims[] = ['claim' => $claim['claim'], 'verdict' => $text, 'reason' => is_string($claim['reason'] ?? null) ? $claim['reason'] : ''];
        }
        $cost = $row['cost'] ?? null;

        return new JudgeVerdict($claims, is_int($row['naturalness'] ?? null) ? $row['naturalness'] : null, is_numeric($cost) ? (int) round((float) $cost * 1_000_000) : null, $model);
    }
}
