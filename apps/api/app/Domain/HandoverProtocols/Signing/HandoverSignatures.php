<?php

namespace App\Domain\HandoverProtocols\Signing;

use App\Domain\Actions\Actor;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Rejection;
use App\Domain\Files\FileRejected;
use App\Domain\Files\Files;
use App\Domain\HandoverProtocols\Actions\SignHandoverProtocol;
use App\Domain\HandoverProtocols\HandoverProtocol;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use LogicException;

/**
 * Soubor s podpisem zákazníka z telefonu řemeslníka (#1951): obrázek uloží jako soubor zakázky protokolu
 * ({@see Files::storeIncoming()}, kontrola virů běží po uložení); protokol pak podepíše {@see SignHandoverProtocol}.
 * Volá se mimo transakci: soubor vzniká mimo ni. Týž obrázek dá týž soubor, takže opakovaný požadavek nic nepřidá.
 * Podepsaný protokol odmítne dřív, než soubor uloží, ať po marném druhém podpisu nezůstane soubor navíc.
 */
final readonly class HandoverSignatures
{
    /** Podpis prstem je obrázek. */
    private const string MEDIA_TYPE = 'image';

    private const string SUBJECT = 'job';

    public function __construct(private Files $files) {}

    /**
     * @param  resource  $signature
     * @return string ID souboru s podpisem
     *
     * @throws Rejection protokol už je podepsaný
     * @throws FileRejected jiný soubor než obrázek, příliš velký, noční údržba kontroly virů
     * @throws ModelNotFoundException cizí nebo neexistující protokol (404)
     */
    public function store(Actor $actor, string $protocolId, mixed $signature): string
    {
        $company = $actor->companyId ?? throw new LogicException('Protokol podepisuje člen firmy.');
        $protocol = CompanyContext::run($company, fn (): HandoverProtocol => AggregateLookup::find(HandoverProtocol::class, $protocolId));
        if ($protocol->signed_at !== null) {
            throw new Rejection(HandoverProtocol::SIGNED, SignHandoverProtocol::SIGNED_MESSAGE);
        }

        return $this->files->storeIncoming($actor, $signature, self::SUBJECT, $protocol->job_id, HandoverSignatureRetention::NAME, self::MEDIA_TYPE);
    }
}
