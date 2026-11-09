<?php

namespace App\Domain\Proposals\Types;

use App\Domain\Proposals\Proposal;

/** Druh návrhu, který k neprovedenému rozhodnutí umí přidat fakta pro Báru. */
interface FailureFactsType extends SpokenAnswerType
{
    /**
     * @param  array<string, Proposal>  $proposals  neprovedené návrhy podle ID
     * @return array<string, array{customer?: string, approved_message?: string, approved_message_truncated?: true}> podle ID návrhu
     */
    public function failureFacts(array $proposals): array;
}
