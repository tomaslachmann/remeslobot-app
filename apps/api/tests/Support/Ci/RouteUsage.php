<?php

namespace Tests\Support\Ci;

/**
 * Routy z `routes/*.php` po řádcích: který kontroler obsluhuje kterou adresu. Test kontroler neimportuje, volá
 * adresu, proto se test s kontrolerem páruje přes poslední pevný segment cesty (`/proposals/{proposal}/answer`
 * → `answer`), který test nese v řetězci (`"/api/companies/{$id}/proposals/{$p}/answer"`).
 */
final readonly class RouteUsage
{
    /** @param  list<string>  $lines */
    private function __construct(private array $lines) {}

    public static function scan(string $root): self
    {
        $lines = [];
        foreach (glob($root.'/routes/*.php') ?: [] as $file) {
            array_push($lines, ...explode("\n", (string) file_get_contents($file)));
        }

        return new self($lines);
    }

    /**
     * Segmenty adres, které obsluhuje kontroler s krátkým jménem `$controller` (řádky s `Kontroler::class`).
     *
     * @return list<string>
     */
    public function segmentsFor(string $controller): array
    {
        $mentions = array_filter($this->lines, fn (string $line) => str_contains($line, $controller.'::class'));

        return self::segmentsIn(implode("\n", $mentions));
    }

    /**
     * Segmenty všech adres z rout.
     *
     * @return list<string>
     */
    public function segments(): array
    {
        return self::segmentsIn(implode("\n", $this->lines));
    }

    /**
     * Poslední pevné segmenty cest v řetězcích `'/…'` textu `$text`.
     *
     * @return list<string>
     */
    public static function segmentsIn(string $text): array
    {
        preg_match_all("#'(/[^']*)'#", $text, $paths);
        $segments = [];
        foreach ($paths[1] as $path) {
            $fixed = array_values(array_filter(explode('/', $path), fn (string $part) => $part !== '' && ! str_starts_with($part, '{')));
            if ($fixed !== []) {
                $segments[] = end($fixed);
            }
        }

        return array_values(array_unique($segments));
    }

    /**
     * Segmenty adresy v řetězci: kusy za `/` bez dotazu (`"/api/rooms/{$id}/messages?x=1"` → `api`, `rooms`, …,
     * `messages`). Řetězec volá segment, který mezi nimi je ({@see self::hits()}).
     *
     * @return list<string>
     */
    public static function segmentsCalled(string $string): array
    {
        return array_values(array_filter(array_slice(explode('/', explode('?', $string, 2)[0]), 1), fn (string $piece) => $piece !== ''));
    }

    /** Volá řetězec `$string` adresu se segmentem `$segment`? */
    public static function hits(string $string, string $segment): bool
    {
        return preg_match('#/'.preg_quote($segment, '#').'(?:[/?]|$)#', $string) === 1;
    }
}
