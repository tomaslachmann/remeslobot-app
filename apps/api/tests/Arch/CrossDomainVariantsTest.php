<?php

use Tests\Support\Arch\ClassReferences;
use Tests\Support\Arch\PhpFiles;
use Tests\Support\Arch\RegistryVariants;

/*
 * Varianty přes hranice domén (#538, CLAUDE.md: varianty téže věci jsou moduly za jedním rozhraním
 * v registru, jádro se podle druhu nevětví). `NamedRegistryModulesTest` hlídá jádro vlastní
 * domény varianty; tady se hlídá zbytek aplikace: soubor mimo doménu varianty nesmí znát její
 * třídy. Přípustné je jen `implements` rozhraní varianty (značka nebo port, pravidlo je
 * nebo registrace v service provideru, pravidla jsou v {@see RegistryVariants::foreign()}); všechno ostatní musí být
 * zapsané v seznamu vedle testu. Hlídá se kód v `app/`, `config/`, `database/` a `routes/`.
 *
 * Seznam `cross-domain-variant-references.json` jsou odkazy, které existovaly při zavedení testu
 * (soubor => varianta => způsob každého výskytu, takže ani další výskyt v už zapsaném souboru neprojde). Jen se zkracuje: kdo odkaz odstraní, smaže ho i ze
 * seznamu. Způsob `name` je `X::NAME` jako hodnota (jméno se uloží nebo předá registru),
 * `compared` je větvení podle druhu (`===`, `match`, `case`, `in_array`, klíč pole) a `used` je práce s třídou
 * varianty (`new`, `::class`, `instanceof`, typ, statické volání, řetězec s jejím plným jménem).
 */
const CROSS_DOMAIN_REFERENCES = __DIR__.'/cross-domain-variant-references.json';

const CROSS_DOMAIN_SOURCES = ['app', 'config', 'database', 'routes'];

test('třídy variant zná mimo jejich doménu jen to, co je v seznamu známých odkazů', function () {
    /** @var array{reason: string, references: array<string, array<string, list<string>>>} $list */
    $list = json_decode((string) file_get_contents(CROSS_DOMAIN_REFERENCES), true, flags: JSON_THROW_ON_ERROR);
    $describe = function (array $references): array {
        $lines = [];

        foreach ($references as $file => $variants) {
            foreach ($variants as $variant => $uses) {
                $lines[] = "{$file}: {$variant} (".implode(', ', $uses).')';
            }
        }

        return $lines;
    };

    $known = $describe($list['references']);
    $found = $describe(RegistryVariants::foreign(array_merge(...array_map(PhpFiles::under(...), CROSS_DOMAIN_SOURCES))));

    expect($list['reason'])->not->toBe('')
        ->and(array_values(array_diff($found, $known)))->toBe([], 'Nový odkaz na variantu z jiné domény: jdi přes rozhraní a registr varianty, seznam se nerozšiřuje.')
        ->and(array_values(array_diff($known, $found)))->toBe([], 'Odkaz už v kódu není: smaž ho ze seznamu '.basename(CROSS_DOMAIN_REFERENCES).'.');
});

test('kontrola pozná odkaz z cizí domény; vlastní doménu, import, značku a registraci v provideru pustí', function () {
    $variants = RegistryVariants::classes();
    $module = array_find(array_keys($variants), fn (string $class) => class_exists($class) && defined("{$class}::NAME"));
    $marker = array_find(array_keys($variants), fn (string $class) => interface_exists($class));
    [$domain] = explode('/', $variants[$module], 2);
    [$head, $short] = [substr($module, 0, (int) strrpos($module, '\\')), substr($module, (int) strrpos($module, '\\') + 1)];

    $code = <<<PHP
        <?php

        namespace App\\Domain\\Elsewhere;

        use {$head} as Variant;
        use {$marker} as Marker;

        final class Reader implements Marker
        {
            public function read(string \$kind): mixed
            {
                return \$kind === Variant\\{$short}::NAME ? new \\{$module} : Variant\\{$short}::NAME;
            }
        }
        PHP;

    $reference = [$variants[$module] => [ClassReferences::COMPARED, ClassReferences::NAME, ClassReferences::USED]];

    expect(RegistryVariants::foreign(['app/Domain/Elsewhere/Reader.php' => $code]))->toBe(['app/Domain/Elsewhere/Reader.php' => $reference])
        ->and(RegistryVariants::foreign(['app/Http/Reader.php' => $code]))->toHaveKey('app/Http/Reader.php')
        ->and(RegistryVariants::foreign(["app/Domain/{$domain}/Reader.php" => $code]))->toBe([])
        ->and(RegistryVariants::foreign(['app/Domain/Elsewhere/ElsewhereServiceProvider.php' => $code]))->toBe([
            'app/Domain/Elsewhere/ElsewhereServiceProvider.php' => [$variants[$module] => [ClassReferences::COMPARED, ClassReferences::NAME]],
        ])
        ->and(RegistryVariants::foreign(['app/Domain/Elsewhere/Reader.php' => "<?php\n\nuse {$module};\n\n/** {@see {$short}} */\nreturn null;\n"]))->toBe([])
        ->and(RegistryVariants::foreign(['routes/reader.php' => "<?php\n\nreturn [app('{$module}'), new \\{$module}];\n"]))->toBe([
            'routes/reader.php' => [$variants[$module] => [ClassReferences::USED, ClassReferences::USED]],
        ]);
});
