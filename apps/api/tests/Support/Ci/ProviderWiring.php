<?php

namespace Tests\Support\Ci;

/**
 * Závislosti, které vznikají registrací v service providerech, ne odkazem v kódu (review #1724 B1, B2):
 * - vazba `bind`/`singleton`/`scoped`/`extend(Rozhraní::class, Impl::class | fn … new Impl(…))`: uživatelé rozhraní
 *   používají i implementaci (`SpendWatch` → `CompanySpendWatch`); `alias(Impl::class, Rozhraní::class)` obráceně;
 * - tag `tag([A::class, …], KLÍČ)` a registr, který klíč čte (`$app->tagged(KLÍČ)`, `Registr::bind($this->app, KLÍČ)`):
 *   uživatelé registru používají každou tagovanou třídu (`TurnTools` → každý nástroj).
 *
 * Registr, který klíč čte mimo provider (`app()->tagged(Druh::TAG)` v akci nebo nástroji), je čtenář: uživatel
 * tagovaných tříd je soubor, kde příkaz stojí. Klíč tagu se porovnává textem příkazu: `self::X` a `static::X` v provideru znamená `Provider::X`. Třídy, které
 * provider jen jmenuje jinak (posluchač, plánovaná úloha), hranu nedostanou a vrátí je {@see self::unwired()}.
 */
final class ProviderWiring
{
    private const string BINDING = '/^\$this -> app -> (?:bind|singleton|scoped|bindIf|singletonIf|scopedIf|extend) \(/';

    private const string ALIAS = '/^\$this -> app -> alias \(/';

    private const string TAG = '/^\$this -> app -> tag \( (.+) , ([^,]+) \)$/';

    /** @var array<string, list<string>> soubor => soubory, které ho používají přes registraci */
    private array $users = [];

    /** @var array<string, true> soubory jmenované v providerech, které hranu dostaly */
    private array $wired = [];

    /** @var array<string, true> soubory jmenované v providerech */
    private array $named = [];

    /**
     * @param  array<string, list<array{text: string, names: list<string>}>>  $providers  soubor provideru => příkazy
     * @param  array<string, string>  $classes  plné jméno třídy => soubor
     * @param  array<string, list<array{text: string, names: list<string>}>>  $readers  soubor mimo provider, který čte
     *                                                                                  tag => příkazy
     */
    public function __construct(array $providers, private readonly array $classes, array $readers = [])
    {
        $tagged = $consumers = [];
        foreach ($readers as $path => $statements) {
            foreach ($statements as $statement) {
                $consumers[] = [self::normalize($statement['text'], basename($path, '.php')), [$path]];
            }
        }
        foreach ($providers as $path => $statements) {
            $self = basename($path, '.php');
            foreach ($statements as $statement) {
                $text = self::normalize($statement['text'], $self);
                $files = $this->files($statement['names']);
                if (preg_match(self::TAG, $text, $tag) === 1) {
                    // Třída v klíči tagu (`Druh::TAG`) jen nese jméno klíče, tagovaná není.
                    $key = trim($tag[2]);
                    $files = array_values(array_diff($files, $this->files(self::namesIn($statement, $key))));
                    $tagged[$key] = [...$tagged[$key] ?? [], ...$files];
                } elseif (preg_match(self::BINDING, $text) === 1 && $files !== []) {
                    foreach (array_slice($files, 1) as $implementation) {
                        $this->link($implementation, $files[0]);
                    }
                } elseif (preg_match(self::ALIAS, $text) === 1 && count($files) === 2) {
                    $this->link($files[0], $files[1]);
                }
                foreach ($files as $file) {
                    $this->named[$file] = true;
                }
                $consumers[] = [$text, $files];
            }
        }
        foreach ($tagged as $key => $members) {
            foreach ($consumers as [$text, $files]) {
                if (str_contains($text, $key) && preg_match(self::TAG, $text) !== 1) {
                    foreach ($files as $consumer) {
                        foreach ($members as $member) {
                            $this->link($member, $consumer);
                        }
                    }
                }
            }
        }
    }

    /** @return array<string, list<string>> soubor => soubory, které ho používají přes registraci */
    public function users(): array
    {
        return $this->users;
    }

    /** @return list<string> soubory jmenované v providerech, ke kterým registrace hranu nedala */
    public function unwired(): array
    {
        return array_keys(array_diff_key($this->named, $this->wired));
    }

    private function link(string $file, string $user): void
    {
        if ($file !== $user) {
            $this->users[$file][] = $user;
            $this->wired[$file] = true;
            $this->wired[$user] = true;
        }
    }

    /**
     * Soubory tříd z `$names`, bez providerů (ty závislost nepřenášejí).
     *
     * @param  list<string>  $names
     * @return list<string>
     */
    private function files(array $names): array
    {
        $files = [];
        foreach ($names as $name) {
            $file = $this->classes[$name] ?? null;
            if ($file !== null && ! str_ends_with($file, 'ServiceProvider.php')) {
                $files[] = $file;
            }
        }

        return array_values(array_unique($files));
    }

    /**
     * Jména tříd v klíči tagu (`AssistantServiceProvider :: TOOLS`), aby se nepočítala mezi tagované třídy.
     *
     * @param  array{text: string, names: list<string>}  $statement
     * @return list<string>
     */
    private static function namesIn(array $statement, string $key): array
    {
        return array_values(array_filter($statement['names'], fn (string $name) => str_contains($key, (string) substr((string) strrchr('\\'.$name, '\\'), 1).' ::')));
    }

    /** `self::X` a `static::X` na `Provider::X`, plně kvalifikované jméno před `::` na krátké. */
    private static function normalize(string $text, string $self): string
    {
        $text = (string) preg_replace('/\b(?:self|static) ::/', $self.' ::', $text);

        return (string) preg_replace('/\\\\?(?:[A-Za-z_]\w*\\\\)+(\w+) ::/', '$1 ::', $text);
    }
}
