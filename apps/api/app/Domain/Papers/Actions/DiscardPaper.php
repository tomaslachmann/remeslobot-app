<?php

namespace App\Domain\Papers\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateVersion;
use App\Domain\Actions\ConflictException;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Papers\Events\PaperDiscarded;
use App\Domain\Papers\Paper;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Zahodí rozepsaný dokument (#2285): zmizí z výpisů a už nejde upravit. Verze zůstanou, takže se dá dohledat, co v něm
 * bylo. Zamčený dokument zahodit nejde.
 */
final readonly class DiscardPaper implements CustomerNever, ExpectsVersion, FreeForUser
{
    public function __construct(public string $paperId, public int $expectedVersion) {}

    /**
     * @throws Rejection zahozený nebo zamčený dokument
     * @throws ConflictException dokument má jinou verzi, než volající viděl
     * @throws ModelNotFoundException cizí nebo neexistující dokument (404)
     */
    public function handle(ActionContext $context): array
    {
        $paper = Paper::forChange($this->paperId, $this->expectedVersion);
        $paper->fill(['discarded_at' => now()])->save();
        AggregateVersion::advance($paper, $this->expectedVersion);

        return $paper->recorded($context, PaperDiscarded::class);
    }
}
