<?php

namespace Tests\Support\Ci;

/**
 * Které testy Integration pustit na PR podle změněných souborů (#834). Celá sada běží na `main`,
 * takže výběr může minout test; co nejde spolehlivě přiřadit, spustí celou sadu.
 */
final readonly class AffectedIntegrationTests
{
    private const API = 'apps/api/';

    /** Změna mimo API, která mění prostředí testů. */
    private const ENVIRONMENT = ['.github/', 'docker/', 'docker-compose.yml'];

    /** Základ testů, na který se neodkazuje jménem. */
    private const TEST_FOUNDATION = ['tests/Pest.php', 'tests/TestCase.php'];

    /** Kód aplikace rozdělený podle domény; druhá část cesty je jméno složky testů. */
    private const DOMAIN_CODE = '#^app/(?:Domain|Http/Controllers|Http/Resources|Http/Requests|Http/OpenApi|Support)/([A-Z]\w+)/#';

    public function __construct(private ImportGraph $graph) {}

    /**
     * @param  list<string>  $changed  cesty od kořene repa
     * @return list<string>|null testy od `apps/api`; null znamená celou sadu
     */
    public function for(array $changed): ?array
    {
        $code = $domains = [];
        foreach ($changed as $path) {
            if (! str_starts_with($path, self::API)) {
                if (array_filter(self::ENVIRONMENT, fn (string $prefix) => str_starts_with($path, $prefix)) !== []) {
                    return null;
                }

                continue;
            }
            $relative = substr($path, strlen(self::API));
            if (str_starts_with($relative, 'evals/')) {
                $domains['Evals'] = true;
            } elseif (preg_match(self::DOMAIN_CODE, $relative, $match) === 1) {
                $domains[$match[1]] = true;
                $code[$relative] = true;
            } elseif ($this->isTestCode($relative)) {
                $code[$relative] = true;
            } else {
                return null;
            }
        }

        return array_values(array_filter(
            $this->graph->integrationTests(),
            fn (string $test) => $this->inDomain($test, $domains) || array_intersect_key(array_flip($this->graph->reach($test)), $code) !== [],
        ));
    }

    private function isTestCode(string $path): bool
    {
        return str_starts_with($path, 'tests/') && str_ends_with($path, '.php') && ! in_array($path, self::TEST_FOUNDATION, true);
    }

    /** @param  array<string, true>  $domains */
    private function inDomain(string $test, array $domains): bool
    {
        return isset($domains[explode('/', $test)[2] ?? '']);
    }
}
