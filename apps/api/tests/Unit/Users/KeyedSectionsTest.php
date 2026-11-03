<?php

use App\Domain\Users\LegalDocuments\RegistrationTexts\KeyedSections;

/*
 * Formát textů obrazovky registrace se strojovými klíči sekcí (#179): kód čte jen klíč
 * `{#…}` za nadpisem, text nadpisu nikdy (ADR 0041).
 */

/** @param  array<string, string>  $sections  text podle klíče */
function keyedScreen(array $sections): string
{
    $content = "# Texty\n";

    foreach ($sections as $key => $text) {
        $content .= "\n## Libovolný popis {#{$key}}\n\n{$text}\n";
    }

    return $content;
}

it('rozloží sekce podle klíčů, popis nadpisu nečte', function () {
    $texts = KeyedSections::parse(keyedScreen([
        'title' => 'Nadpis', 'explanation' => "První řádek\ndruhý řádek", 'consent.terms' => 'Podmínky',
        'consent.ai_assistant' => 'Pravidla', 'note' => 'Pod políčky', 'submit' => 'Tlačítko',
    ]));

    expect($texts->title)->toBe('Nadpis')
        ->and($texts->explanation)->toBe("První řádek\ndruhý řádek")
        ->and($texts->consentLabels)->toBe(['terms' => 'Podmínky', 'ai_assistant' => 'Pravidla'])
        ->and($texts->note)->toBe('Pod políčky')
        ->and($texts->submit)->toBe('Tlačítko');
});

it('odmítne znění, které formátu neodpovídá', function (string $content, string $error) {
    expect(fn () => KeyedSections::parse($content))->toThrow(LogicException::class, $error);
})->with([
    'chybí sekce' => [keyedScreen(['title' => 'a', 'explanation' => 'b', 'note' => 'c']), 'chybí sekce submit'],
    'neznámá sekce' => [keyedScreen(['title' => 'a', 'explanation' => 'b', 'note' => 'c', 'submit' => 'd', 'footer' => 'e']), 'neznámou sekci footer'],
    'sekce dvakrát' => [keyedScreen(['title' => 'a', 'explanation' => 'b', 'note' => 'c', 'submit' => 'd'])."\n## Znovu {#title}\n\nx\n", 'sekci title dvakrát'],
    'nadpis bez klíče' => ["# Texty\n\n## Nadpis\n\nNěco\n", 'nemá klíč'],
    'prázdná sekce' => [keyedScreen(['title' => 'a', 'explanation' => ' ', 'note' => 'c', 'submit' => 'd']), 'prázdnou sekci explanation'],
    'odstavec nad sekcemi' => ["Upozornění\n".keyedScreen(['title' => 'a', 'explanation' => 'b', 'note' => 'c', 'submit' => 'd']), 'text mimo sekci: „Upozornění“'],
    'odstavec pod nadpisem dokumentu' => [str_replace("# Texty\n", "# Texty\n\nUpozornění\n", keyedScreen(['title' => 'a', 'explanation' => 'b', 'note' => 'c', 'submit' => 'd'])), 'text mimo sekci: „Upozornění“'],
    'druhý nadpis dokumentu' => ["# Jiné\n".keyedScreen(['title' => 'a', 'explanation' => 'b', 'note' => 'c', 'submit' => 'd']), 'text mimo sekci: „# Texty“'],
]);
