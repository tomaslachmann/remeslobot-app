<?php

use App\Http\OpenApi\Names\Registries\RejectionCodeName;
use Tests\Support\Arch\PhpFiles;

/*
 * Kódy odmítnutí, podle kterých jedná mobil (#1979), mají jednu definici: konstantu u toho, kdo
 * odmítá, a registr `RejectionCodeName` na ni jen odkazuje. Literál téhož kódu jinde v `app/`
 * by se při přejmenování konstanty tiše rozpojil od kontraktu.
 */

/**
 * Řetězcové literály v `app/` (komentáře tokenizer vynechá) s místem a příznakem, jestli jsou hodnotou konstanty.
 *
 * @return list<array{at: string, value: string, constant: bool}>
 */
function rejectionCodeLiterals(): array
{
    $literals = [];
    foreach (PhpFiles::under('app') as $path => $code) {
        $tokens = array_values(PhpToken::tokenize($code));
        foreach ($tokens as $index => $token) {
            if (! $token->is(T_CONSTANT_ENCAPSED_STRING)) {
                continue;
            }
            $literals[] = [
                'at' => "{$path}:{$token->line}",
                'value' => substr($token->text, 1, -1),
                'constant' => isRejectionCodeConstant($tokens, $index),
            ];
        }
    }

    return $literals;
}

/**
 * Je literál hodnotou deklarace konstanty (`const string NAME = '…';`)?
 *
 * @param  list<PhpToken>  $tokens
 */
function isRejectionCodeConstant(array $tokens, int $index): bool
{
    $previous = array_values(array_filter(
        array_slice($tokens, max(0, $index - 8), min(8, $index)),
        fn (PhpToken $token) => ! $token->isIgnorable(),
    ));
    $count = count($previous);

    return $count >= 4 && $previous[$count - 1]->text === '=' && $previous[$count - 2]->is(T_STRING)
        && in_array(T_CONST, array_map(fn (PhpToken $token) => $token->id, array_slice($previous, 0, $count - 2)), true);
}

it('registr kódů odmítnutí nemá žádný kód dvakrát', function () {
    $names = RejectionCodeName::names();

    expect($names)->toBe(array_values(array_unique($names)));
});

it('kód z registru je v app/ jen jednou, a to jako hodnota své konstanty', function () {
    $places = array_fill_keys(RejectionCodeName::names(), []);
    foreach (rejectionCodeLiterals() as $literal) {
        if (array_key_exists($literal['value'], $places)) {
            $places[$literal['value']][] = ($literal['constant'] ? 'konstanta ' : 'literál ').$literal['at'];
        }
    }

    $wrong = array_filter($places, fn (array $found) => count($found) !== 1 || ! str_starts_with($found[0], 'konstanta '));

    expect($wrong)->toBe([]);
});
