<?php

namespace Tests\Support\Assistant;

use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Events\PreparesCue;
use App\Domain\Events\StoredEvent;
use Illuminate\Support\Facades\DB;

/** Dvojník přípravy složky před podnětem (#228): pamatuje si, kdy byl zavolán a v jakém stavu. */
final class CueProbe implements PreparesCue
{
    /** @var list<array{type: string, transaction: int, cue_existed: bool}> */
    public static array $calls = [];

    public function prepare(StoredEvent $event): void
    {
        self::$calls[] = [
            'type' => $event->type,
            'transaction' => DB::transactionLevel(),
            'cue_existed' => AssistantCue::query()->where('source_ref', $event->id)->exists(),
        ];
    }
}
