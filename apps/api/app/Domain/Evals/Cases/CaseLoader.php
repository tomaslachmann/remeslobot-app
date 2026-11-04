<?php

namespace App\Domain\Evals\Cases;

use InvalidArgumentException;
use Symfony\Component\Yaml\Exception\ParseException;

/**
 * Načte případy ze složky (`*.yaml`, `*.yml`, v abecedním pořadí souborů), ověří je celé dřív,
 * než se zavolá model, a vybere jen ty z `--case`. Chyba nese soubor.
 */
final readonly class CaseLoader
{
    public function __construct(private CaseKinds $kinds) {}

    /**
     * @param  list<string>  $only  id případů; prázdné = všechny
     * @return list<EvalCase>
     *
     * @throws InvalidArgumentException když je případ vadný, id se opakuje nebo vybraný případ chybí
     */
    public function load(string $path, array $only = []): array
    {
        $files = glob(rtrim($path, '/').'/*.{yaml,yml}', GLOB_BRACE) ?: [];
        sort($files);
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
