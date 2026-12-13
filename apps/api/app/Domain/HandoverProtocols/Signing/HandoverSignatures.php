<?php

namespace App\Domain\HandoverProtocols\Signing;

use App\Domain\Actions\Actor;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\ConflictException;
use App\Domain\Actions\Rejection;
use App\Domain\Files\FileRejected;
use App\Domain\Files\Files;
use App\Domain\HandoverProtocols\Actions\SignHandoverProtocol;
use App\Domain\HandoverProtocols\HandoverProtocol;
use App\Domain\Jobs\Job;
use App\Support\Tenancy\CompanyContext;
use LogicException;

/**
 * Soubor s podpisem zákazníka z telefonu řemeslníka (#1951): obrázek uloží jako soubor zakázky protokolu
 * ({@see Files::storeIncoming()}, kontrola virů běží po uložení); protokol pak podepíše {@see SignHandoverProtocol}.
 * Volá se mimo transakci: soubor vzniká mimo ni. Týž obrázek dá týž soubor, takže opakovaný požadavek nic nepřidá.
 * Protokol, který podepsat nejde ({@see SignHandoverProtocol::checkSignable()}: podepsaný, zastaralá verze, zakázka
 * ztracená nebo zrušená), soubor nedostane: vrátí `null` a proč, řekne akce. Soubor, na který žádný podepsaný protokol
 * neodkazuje (podpis v souběhu, jinak zakódovaný obrázek při opakování), jde smazat ({@see HandoverSignatureRetention}).
 */
final readonly class HandoverSignatures
{
    /** Podpis prstem je obrázek. */
    private const string MEDIA_TYPE = 'image';

    private const string SUBJECT = 'job';

    public function __construct(private Files $files) {}

    /**
     * Cizí nebo neexistující protokol vyhodí ModelNotFoundException (404). Bez `@throws`: Scramble by ho jinak zapsal
     * do kontraktu routy místo 404 z middleware `company`, které mají všechny routy za `company` stejné.
     *
     * @param  resource  $signature
     * @return string|null ID souboru s podpisem; `null` = protokol teď podepsat nejde a soubor se neuložil
     *
     * @throws FileRejected jiný soubor než obrázek, příliš velký, noční údržba kontroly virů
     */
    public function store(Actor $actor, string $protocolId, int $expectedVersion, mixed $signature): ?string
    {
        $company = $actor->companyId ?? throw new LogicException('Protokol podepisuje člen firmy.');
        $protocol = CompanyContext::run($company, fn (): HandoverProtocol => AggregateLookup::find(HandoverProtocol::class, $protocolId));
        try {
            CompanyContext::run($company, fn () => SignHandoverProtocol::checkSignable(AggregateLookup::find(Job::class, $protocol->job_id), $protocol, $expectedVersion));
        } catch (Rejection|ConflictException) {
            return null;
        }

        return $this->files->storeIncoming($actor, $signature, self::SUBJECT, $protocol->job_id, HandoverSignatureRetention::NAME, self::MEDIA_TYPE);
    }
}
