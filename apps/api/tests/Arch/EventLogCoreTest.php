<?php

use Tests\Support\Arch\PhpFiles;

/*
 * Jádro logu událostí nezná moduly, které ho používají (ADR 0035, 0038): typovanou vazbu
 * (`job_id`…) deklaruje typ události přes `LinksAggregates`, log se podle druhu agregátu
 * nevětví. Hlídá se kód bez komentářů, takže zmínka o „jobu“ fronty v dokumentaci nevadí.
 */

test('jádro logu událostí nezná zakázky', function () {
    $files = PhpFiles::under('app/Domain/Events');
    $violations = [];

    foreach ($files as $path => $code) {
        $tokens = array_filter(
            PhpToken::tokenize($code),
            fn (PhpToken $token) => ! $token->is([T_COMMENT, T_DOC_COMMENT]),
        );
        $withoutComments = implode('', array_map(fn (PhpToken $token) => $token->text, $tokens));

        if (preg_match('/job/i', $withoutComments) === 1) {
            $violations[] = $path;
        }
    }

    expect($files)->toHaveKey('app/Domain/Events/EventLog.php')
        ->and($violations)->toBe([]);
});
