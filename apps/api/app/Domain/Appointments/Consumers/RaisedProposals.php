<?php

namespace App\Domain\Appointments\Consumers;

use App\Domain\Actions\Actor;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Proposals;
use Illuminate\Support\Facades\Log;

/**
 * Otázky a oznámení řemeslníkovi z konzumentů termínů. Odmítnutý návrh je deterministický,
 * takže by se při opakování odmítl znovu: zapíše se varování a konzument pokračuje, aby jedna
 * událost nezastavila konzumenta celé firmy (ADR 0038, upřesnění #128).
 */
final readonly class RaisedProposals
{
    public function __construct(private Proposals $proposals) {}

    public function raise(Actor $actor, RaiseProposal $proposal): void
    {
        $result = $this->proposals->raise($actor, $proposal);
        if (! $result->ok()) {
            Log::warning('Návrh k termínu nevznikl.', [
                'subject_id' => $proposal->subjectId,
                'type' => $proposal->type,
                'outcome' => $result->outcome->value,
                'code' => $result->data['code'] ?? null,
            ]);
        }
    }
}
