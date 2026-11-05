<?php

use App\Domain\Crystallization\Sentences\SentenceKinds;
use App\Domain\Dictation\DictationLock;
use App\Domain\Dictation\Passes\DictationPasses;
use Tests\Support\Crystallization\FakeSentenceKind;
use Tests\TestCase;

/*
 * Verze agenta diktátu je otisk toho, co skutečně jde modelu (rozhodnutí manažera k PR #466),
 * a zámek diktátu vydrží celý finální průchod (timeout volání × počet volání + rezerva).
 */

uses(TestCase::class);

/** Verze agenta diktátu s registrem druhů vět `$kinds`. */
function dictationVersionWith(FakeSentenceKind ...$kinds): string
{
    app()->instance(SentenceKinds::class, new SentenceKinds($kinds));

    return app()->make(DictationPasses::class)->agentVersion();
}

it('změna schématu druhu věty změní verzi agenta diktátu, stejné schéma ji nechá', function () {
    $before = dictationVersionWith(new FakeSentenceKind(fields: ['who', 'quantity']));

    expect(dictationVersionWith(new FakeSentenceKind(fields: ['who', 'quantity'])))->toBe($before)
        ->and(dictationVersionWith(new FakeSentenceKind(fields: ['who', 'price'])))->not->toBe($before)
        ->and(dictationVersionWith(new FakeSentenceKind(fields: ['who', 'quantity']), new FakeSentenceKind('other')))->not->toBe($before);
});

it('zámek diktátu vyprší až po dvou voláních modelu s celým timeoutem a rezervě', function () {
    config(['ai.driver' => 'anthropic', 'ai.anthropic.timeout' => 60]);

    expect(DictationLock::ttl())->toBe(60 * 2 + DictationLock::RESERVE);
});
