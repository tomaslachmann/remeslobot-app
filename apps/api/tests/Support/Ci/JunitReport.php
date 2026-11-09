<?php

namespace Tests\Support\Ci;

use RuntimeException;
use SimpleXMLElement;

/**
 * Výsledky testů ze souborů JUnit (`pest --log-junit`) pro kontrolu úplnosti běhu a výpis
 * spadlých asercí (#834).
 */
final readonly class JunitReport
{
    /** @param  list<SimpleXMLElement>  $cases */
    private function __construct(private array $cases) {}

    /** @param  list<string>  $paths */
    public static function read(array $paths): self
    {
        $cases = [];
        foreach ($paths as $path) {
            libxml_use_internal_errors(true);
            $xml = simplexml_load_file($path);
            if ($xml === false) {
                throw new RuntimeException("Soubor JUnit {$path} nejde přečíst.");
            }
            array_push($cases, ...(array) $xml->xpath('//testcase'));
        }

        return new self($cases);
    }

    public function count(): int
    {
        return count($this->cases);
    }

    /** @return list<array{test: string, file: string, message: string}> */
    public function failures(): array
    {
        $failures = [];
        foreach ($this->cases as $case) {
            foreach ([...$case->failure, ...$case->error] as $problem) {
                $failures[] = [
                    'test' => (string) $case['name'],
                    'file' => (string) $case['file'],
                    'message' => trim((string) $problem),
                ];
            }
        }

        return $failures;
    }
}
