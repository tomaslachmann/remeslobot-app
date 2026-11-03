<?php

namespace Tests\Support\Contract\Rejections;

use App\Domain\Actions\Outcome;
use App\Domain\Actions\Result;
use App\Domain\Company\Actions\SetPhoneRegion;
use App\Http\Responses\ActionFailure;
use Illuminate\Http\JsonResponse;

/** Odmítnutí vrácené z výsledku akce s očekávanou verzí, výjimka se nepropaguje. */
final class ActionResultEndpoint
{
    public function __invoke(): JsonResponse
    {
        return ActionFailure::from(new SetPhoneRegion('CZ', 1), new Result(Outcome::Rejected, 'example', ['code' => 'action_rejected'], 'Akce byla odmítnuta.'));
    }
}
