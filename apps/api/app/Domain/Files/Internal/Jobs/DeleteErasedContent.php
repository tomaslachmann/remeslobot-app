<?php

namespace App\Domain\Files\Internal\Jobs;

use App\Domain\Actions\Actor;
use App\Domain\Files\FileRejected;
use App\Domain\Files\Files;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Smaže z úložiště obsah, který výmaz člověka (#1569) v databázi už odepsal. Je to táž cesta jako obnova po pádu
 * (`files:recover`), jen hned po potvrzení výmazu; když pokusy dojdou, dokončí ho ona. Smazaný obsah přeskočí.
 */
final class DeleteErasedContent implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public function __construct(public string $companyId, public string $objectId) {}

    /** @throws FileRejected */
    public function handle(Files $files): void
    {
        $files->recover(Actor::system($this->companyId), $this->objectId);
    }
}
