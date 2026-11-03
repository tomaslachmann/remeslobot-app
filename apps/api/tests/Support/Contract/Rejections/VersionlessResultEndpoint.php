<?php

namespace Tests\Support\Contract\Rejections;

use App\Domain\Actions\Outcome;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Http\Responses\ActionFailure;

/** Odmítnutí z výsledku akce, která verzi nenese: jen 422, nikdy 409. */
final class VersionlessResultEndpoint
{
    /** @throws Rejection */
    public function __invoke(): void
    {
        throw ActionFailure::rejection(new Result(Outcome::Rejected, 'example', ['code' => 'versionless_rejected'], 'Akce byla odmítnuta.'));
    }
}
