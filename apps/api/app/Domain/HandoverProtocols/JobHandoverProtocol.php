<?php

namespace App\Domain\HandoverProtocols;

/**
 * Předávací protokol, který detail zakázky otevře (#280): nepodepsaný (na zakázku je nejvýš jeden), jinak naposledy
 * podepsaný. Čte ve firmě z `CompanyContext::run()` volajícího, jedním dotazem.
 */
final class JobHandoverProtocol
{
    /** @return array{id: string, signed: bool}|null `null`, když zakázka protokol nemá nebo ve firmě není */
    public static function of(string $jobId): ?array
    {
        $protocol = HandoverProtocol::query()->where('job_id', $jobId)
            ->orderByRaw('signed_at desc nulls first')->orderByDesc('id')
            ->first(['id', 'signed_at']);

        return $protocol === null ? null : ['id' => $protocol->id, 'signed' => $protocol->signed_at !== null];
    }
}
