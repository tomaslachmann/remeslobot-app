<?php

namespace App\Domain\Evals\Cases;

use InvalidArgumentException;
use Symfony\Component\Yaml\Exception\ParseException;

/**
 * Načte případy ze složky (`*.yaml`, `*.yml`, v abecedním pořadí souborů), ověří je celé dřív,
 * než se zavolá model, a vybere jen ty z `--case`. Chyba nese soubor.
 *
 * Podsložka {@see self::COMPARISON} jsou případy jen pro srovnání (třeba modelů): běží, jen když
 * je někdo vybere, do celé sady nepatří.
 */
final readonly class CaseLoader
{
    public const string COMPARISON = 'comparison';

    public function __construct(private CaseKinds $kinds) {}

    /**
     * @param  list<string>  $only  id případů; prázdné = všechny
     * @return list<EvalCase>
     *
     * @throws InvalidArgumentException když je případ vadný, id se opakuje nebo vybraný případ chybí
     */
    public function load(string $path, array $only = []): array
    {
        $files = self::files(rtrim($path, '/'));
        if ($only !== []) {
            array_push($files, ...self::files(rtrim($path, '/').'/'.self::COMPARISON));
        }
        $cases = array_map($this->parse(...), $files);

        $ids = array_map(fn (EvalCase $case) => $case->id(), $cases);
        if (count($ids) !== count(array_unique($ids))) {
            throw new InvalidArgumentException('Id případů v eval sadě se opakují.');
        }

        if ($only !== []) {
            $missing = array_diff($only, $ids);
            if ($missing !== []) {
                throw new InvalidArgumentException('Neznámé případy: '.implode(', ', $missing).'.');
            }
            $cases = array_values(array_filter($cases, fn (EvalCase $case) => in_array($case->id(), $only, true)));
        }

        return $cases;
    }

    /** @return list<string> */
    private static function files(string $dir): array
    {
        $files = glob($dir.'/*.{yaml,yml}', GLOB_BRACE) ?: [];
        sort($files);

        return $files;
    }

    private function parse(string $file): EvalCase
    {
        try {
            $case = CaseFile::read($file);

            return $this->kinds->get(Shape::string($case->data['kind'] ?? null, 'kind'))->parse($case);
        } catch (InvalidArgumentException|ParseException $e) {
            throw new InvalidArgumentException("{$file}: {$e->getMessage()}", previous: $e);
        }
    }
}
