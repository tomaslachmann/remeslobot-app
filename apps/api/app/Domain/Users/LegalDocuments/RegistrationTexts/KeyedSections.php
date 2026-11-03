<?php

namespace App\Domain\Users\LegalDocuments\RegistrationTexts;

use App\Domain\Users\LegalDocuments\RegistrationScreenTexts;
use LogicException;

/**
 * Formát textů obrazovky registrace od verze `2026-11-03.2` (zakladatel u #179: „Ano, nová
 * verze s klíči“). Každá sekce začíná nadpisem `## <popis> {#<klíč>}`: popis je česky pro
 * čtenáře znění, kód čte jen strojový klíč ve složených závorkách, nikdy text nadpisu (ADR 0041).
 * Text sekce je všechno pod nadpisem až do dalšího `## `. Klíče: `title`, `explanation`,
 * `consent.<jméno souhlasu>` pro každé políčko, `note` (informace pod políčky) a `submit`.
 *
 * Moje rozhodnutí (implementace): klíč jako atribut nadpisu `{#…}` (zápis Pandocu a Markdown
 * Extra), aby znění zůstalo čitelné jako jeden dokument a otisk zůstal nad celým souborem.
 */
final class KeyedSections
{
    private const string HEADING = '/^## .*\{#([a-z][a-z0-9_.]*)\}$/';

    private const string CONSENT = 'consent.';

    /** Sekce obrazovky mimo políčka souhlasů; všechny jsou povinné. */
    private const array SCREEN = ['title', 'explanation', 'note', 'submit'];

    /** Rozloží znění; chybějící, neznámý nebo zdvojený klíč je chyba v obsahu modulu. */
    public static function parse(string $content): RegistrationScreenTexts
    {
        $sections = self::sections($content);
        $consentLabels = [];

        foreach ($sections as $key => $text) {
            if (str_starts_with($key, self::CONSENT)) {
                $consentLabels[substr($key, strlen(self::CONSENT))] = $text;
            } elseif (! in_array($key, self::SCREEN, true)) {
                throw new LogicException("Texty registrace mají neznámou sekci {$key}.");
            }
        }

        $missing = array_diff(self::SCREEN, array_keys($sections));

        if ($missing !== []) {
            throw new LogicException('Textům registrace chybí sekce '.implode(', ', $missing).'.');
        }

        return new RegistrationScreenTexts($sections['title'], $sections['explanation'], $consentLabels, $sections['note'], $sections['submit']);
    }

    /**
     * @return array<string, string> text sekce podle klíče, v pořadí znění
     */
    private static function sections(string $content): array
    {
        $sections = [];
        $key = null;

        foreach (preg_split('/\R/', $content) ?: [] as $line) {
            if (str_starts_with($line, '## ')) {
                $key = preg_match(self::HEADING, rtrim($line), $match) === 1 ? $match[1] : throw new LogicException("Sekce textů registrace „{$line}“ nemá klíč {#…}.");
                $sections[$key] = isset($sections[$key]) ? throw new LogicException("Texty registrace mají sekci {$key} dvakrát.") : '';
            } elseif ($key !== null) {
                $sections[$key] .= $line."\n";
            }
        }

        return array_map(
            fn (string $text) => trim($text) !== '' ? trim($text) : throw new LogicException('Texty registrace mají prázdnou sekci.'),
            $sections,
        );
    }
}
