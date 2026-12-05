<?php

namespace Tests\Support;

use App\Domain\Assistant\AssistantMode;

/**
 * `config/ai.php` načtený znovu s vlastním ovladačem a proměnnými prostředí: výchozí modely záleží na
 * `AI_DRIVER` a `AI_*_MODEL` při načtení, ne na hodnotách, které už aplikace v testu drží.
 */
final class AiConfigFile
{
    /**
     * @param  array<string, string>  $env  proměnné navíc; ostatní modelové proměnné jsou prázdné
     * @return array<string, mixed>
     */
    public static function load(string $driver, array $env = []): array
    {
        $names = ['AI_DRIVER', 'AI_CHANGE_SENTENCE_MODEL', ...array_map(fn (AssistantMode $mode): string => $mode->envPrefix().'_MODEL', AssistantMode::cases())];
        $saved = array_intersect_key($_SERVER, array_flip($names));
        foreach ($names as $name) {
            $_SERVER[$name] = '';
        }
        foreach (['AI_DRIVER' => $driver] + $env as $name => $value) {
            $_SERVER[$name] = $value;
        }

        try {
            return require config_path('ai.php');
        } finally {
            foreach ($names as $name) {
                unset($_SERVER[$name]);
            }
            $_SERVER += $saved;
        }
    }
}
