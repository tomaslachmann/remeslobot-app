<?php

namespace Tests\Support\Ci;

use PhpToken;

/**
 * Třídy, které soubor PHP deklaruje, a jména, na která odkazuje, plně kvalifikovaná podle
 * pravidel PHP. Odkaz nemusí být skutečná třída; o tom rozhodne až {@see ImportGraph}. K tomu řetězcové
 * literály (bez uvozovek, u řetězce s proměnnými jeho pevné kusy): tabulky, klíče configu, adresy a cesty
 * k datům, na které kód odkazuje textem. Plně kvalifikované jméno třídy aplikace nebo testů v řetězci (kód pro
 * podproces, `'App\\Domain\\…'`) je taky odkaz.
 */
final readonly class PhpReferences
{
    /**
     * @param  list<string>  $declared
     * @param  list<string>  $references
     * @param  list<string>  $strings
     */
    private function __construct(public array $declared, public array $references, public array $strings = []) {}

    private const string CLASS_IN_STRING = '/(?<![\\w\\\\])((?:App|Tests)(?:\\\\{1,2}[A-Z]\\w*)+)/';

    public static function of(string $code): self
    {
        $tokens = self::tokens($code);
        $namespace = '';
        $imports = $declared = $names = $strings = [];
        $depth = 0;

        foreach ($tokens as $index => $token) {
            $next = $tokens[$index + 1] ?? null;
            $depth += match (true) {
                $token->is(['{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES]) => 1,
                $token->is('}') => -1,
                default => 0,
            };

            if ($token->is(T_NAMESPACE) && $next?->is([T_NAME_QUALIFIED, T_STRING])) {
                $namespace = $next->text;
            } elseif ($token->is([T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM]) && $next?->is(T_STRING) && ! ($tokens[$index - 1] ?? null)?->is(T_DOUBLE_COLON)) {
                $declared[] = ltrim($namespace.'\\'.$next->text, '\\');
            } elseif ($token->is(T_USE) && $depth === 0 && ! $next?->is('(')) {
                $imports += self::imports($tokens, $index + 1);
            } elseif ($token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                $names[] = $token->text;
            } elseif ($token->is(T_CONSTANT_ENCAPSED_STRING)) {
                $strings[] = substr($token->text, 1, -1);
            } elseif ($token->is(T_ENCAPSED_AND_WHITESPACE)) {
                $strings[] = $token->text;
            }
        }

        $references = array_map(fn (string $name) => self::resolve($name, $namespace, $imports), $names);
        preg_match_all(self::CLASS_IN_STRING, implode("\n", $strings), $named);
        array_push($references, ...array_map(fn (string $class) => str_replace('\\\\', '\\', $class), $named[1]));

        return new self($declared, array_values(array_unique([...$references, ...array_values($imports)])), array_values(array_unique($strings)));
    }

    /**
     * Příkazy souboru (konec středníkem nebo hranice bloku mimo závorky) s textem a jmény v pořadí, plně
     * kvalifikovanými jako u {@see self::of()}. Pro service providery: co registrují a čím ({@see ProviderWiring}).
     *
     * @return list<array{text: string, names: list<string>}>
     */
    public static function statements(string $code): array
    {
        $tokens = self::tokens($code);
        $namespace = '';
        $imports = $statements = [];
        $text = $names = [];
        $nesting = 0;
        foreach ($tokens as $index => $token) {
            $next = $tokens[$index + 1] ?? null;
            if ($token->is(T_NAMESPACE) && $next?->is([T_NAME_QUALIFIED, T_STRING])) {
                $namespace = $next->text;
            } elseif ($token->is(T_USE) && $nesting === 0 && ! $next?->is('(') && $text === []) {
                $imports += self::imports($tokens, $index + 1);
            }
            $nesting += $token->is(['(', '[']) ? 1 : ($token->is([')', ']']) ? -1 : 0);
            if ($nesting === 0 && $token->is([';', '{', '}'])) {
                if ($text !== []) {
                    $statements[] = ['text' => implode(' ', $text), 'names' => $names];
                }
                $text = $names = [];

                continue;
            }
            $text[] = $token->text;
            if ($token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                $names[] = $token->text;
            }
        }

        return array_map(fn (array $statement) => [
            'text' => $statement['text'],
            'names' => array_map(fn (string $name) => self::resolve($name, $namespace, $imports), $statement['names']),
        ], $statements);
    }

    /** @return list<PhpToken> tokeny bez mezer a komentářů */
    private static function tokens(string $code): array
    {
        return array_values(array_filter(
            PhpToken::tokenize($code),
            fn (PhpToken $token) => ! $token->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT]),
        ));
    }

    /**
     * Importy jednoho příkazu `use` (i skupinové); `use function` a `use const` třídy nejsou.
     *
     * @param  list<PhpToken>  $tokens
     * @return array<string, string> alias => plné jméno
     */
    private static function imports(array $tokens, int $index): array
    {
        if ($tokens[$index]->is([T_FUNCTION, T_CONST])) {
            return [];
        }
        $imports = [];
        $prefix = $name = '';

        for (; ! $tokens[$index]->is(';'); $index++) {
            $token = $tokens[$index];
            if ($token->is(T_NS_SEPARATOR)) {
                $prefix = ltrim($name, '\\').'\\';
                $name = '';
            } elseif ($token->is(T_AS)) {
                $imports[$tokens[$index + 1]->text] = $prefix.ltrim($name, '\\');
                $name = '';
                $index++;
            } elseif ($token->is([',', '}'])) {
                $imports += self::import($prefix, $name);
                $name = '';
            } elseif (! $token->is('{')) {
                $name = $token->text;
            }
        }

        return $imports + self::import($prefix, $name);
    }

    /** @return array<string, string> */
    private static function import(string $prefix, string $name): array
    {
        if ($name === '') {
            return [];
        }
        $full = $prefix.ltrim($name, '\\');
        $segments = explode('\\', $full);

        return [end($segments) => $full];
    }

    /** @param  array<string, string>  $imports */
    private static function resolve(string $name, string $namespace, array $imports): string
    {
        if (str_starts_with($name, '\\')) {
            return ltrim($name, '\\');
        }
        [$first, $rest] = array_pad(explode('\\', $name, 2), 2, null);
        $base = $imports[$first] ?? ltrim($namespace.'\\'.$first, '\\');

        return $rest === null ? $base : $base.'\\'.$rest;
    }
}
