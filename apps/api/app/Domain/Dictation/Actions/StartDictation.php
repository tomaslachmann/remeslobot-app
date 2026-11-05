<?php

namespace App\Domain\Dictation\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Crystallization\Block;
use App\Domain\Dictation\Dictation;

/**
 * Začne diktát uživatele (agregát diktát): prázdný blok bez druhu věty a začátek živosti teď.
 * Třída rizika: zápis bez dopadu ven (`Free`); diktát je řemeslníka, strana zákazníka ho nikdy
 * nezačne (`CustomerNever`).
 */
final readonly class StartDictation implements Action, CustomerNever, Free
{
    public function __construct(public string $userId) {}

    public function handle(ActionContext $context): array
    {
        $dictation = Dictation::query()->create([
            'user_id' => strtolower($this->userId),
            'started_at' => now(),
            'block' => (new Block)->toArray(),
        ]);

        return ['dictation_id' => $dictation->id];
    }
}
