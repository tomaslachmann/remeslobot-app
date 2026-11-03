<?php

use App\Domain\Users\LegalDocuments\LegalDocuments;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AppProcess;
use Tests\Support\CistaDatabaze;
use Tests\Support\Firmy;

uses(CistaDatabaze::class);

/*
 * Souběžné otevření téhož znění dokumentu k přečtení (#342): zápis je jeden `INSERT … ON CONFLICT
 * DO UPDATE`, takže druhé otevření počká na první a jen posune čas. Chyba na unikátu ani druhý
 * řádek nevznikne.
 */

it('dvě souběžná otevření téhož znění skončí jedním řádkem a obě projdou', function () {
    $user = Firmy::user();
    $text = app(LegalDocuments::class)->get('privacy_notice')->current();
    $owner = DB::connection(Connections::OWNER);
    // Nepotvrzený řádek téhož znění: obě otevření čekají na unikát, dokud se transakce nevrátí.
    $owner->beginTransaction();
    $owner->table('user_document_views')->insert([
        'id' => (string) Str::uuid7(), 'user_id' => $user->id, 'kind' => 'privacy_notice', ...$text->columns(),
        'offered_at' => null, 'opened_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    $processes = [];
    try {
        $script = <<<'PHP'
            Illuminate\Support\Facades\DB::statement("set application_name = 'document_view_test'");
            $result = app(App\Domain\Actions\Actions::class)->run(
                App\Domain\Actions\Actor::user($argv[1]),
                new App\Domain\Users\Actions\RecordOpenedDocument('privacy_notice', new App\Domain\Users\LegalDocuments\TextReference($argv[2], $argv[3])),
            );
            echo $result->outcome->value;
            PHP;
        $arguments = [$user->id, $text->version, hash('sha256', $text->content())];
        $processes = [AppProcess::start($script, $arguments), AppProcess::start($script, $arguments)];
        AppProcess::waitUntilBlocked('document_view_test', 2, $processes);
    } finally {
        $owner->rollBack();
    }
    foreach ($processes as $process) {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue($process->getErrorOutput())
            ->and(trim($process->getOutput()))->toBe('ok');
    }
    expect($owner->table('user_document_views')->where('user_id', $user->id)->get(['kind', 'version', 'offered_at', 'opened_at'])->all())
        ->toHaveCount(1)
        ->sequence(fn ($view) => $view->kind->toBe('privacy_notice')->version->toBe($text->version)->offered_at->toBeNull()->opened_at->not->toBeNull());
});
