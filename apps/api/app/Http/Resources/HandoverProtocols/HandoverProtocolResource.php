<?php

namespace App\Http\Resources\HandoverProtocols;

use App\Domain\HandoverProtocols\HandoverProtocol;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Předávací protokol pro mobil (#1951): co se předává, výhrady, fotky a podpis. Fotky se čtou předem v kontextu
 * firmy, protože podpis běží mimo transakci požadavku.
 *
 * @property HandoverProtocol $resource
 */
final class HandoverProtocolResource extends JsonResource
{
    public static $wrap = null;

    /** @param  list<string>  $photoFileIds */
    public function __construct(HandoverProtocol $protocol, private readonly array $photoFileIds)
    {
        parent::__construct($protocol);
    }

    /**
     * @return array{id: string, job_id: string, version: int, work: string, reservations: string|null, photo_file_ids: list<string>, signature_file_id: string|null, signed_at: string|null}
     */
    public function toArray(Request $request): array
    {
        $protocol = $this->resource;

        return [
            'id' => $protocol->id,
            'job_id' => $protocol->job_id,
            /** Verze pro podpis: zastaralá je 409. */
            'version' => $protocol->version,
            /** Popis předané práce. */
            'work' => $protocol->work,
            /** Výhrady k předání; `null` = bez výhrad. */
            'reservations' => $protocol->reservations,
            /**
             * Fotky protokolu v pořadí, jak jsou v protokolu.
             *
             * @var list<string>
             */
            'photo_file_ids' => $this->photoFileIds,
            /** Soubor s podpisem zákazníka; `null` = nepodepsaný. */
            'signature_file_id' => $protocol->signature_file_id,
            /** Čas podpisu (ISO 8601, UTC); `null` = nepodepsaný. Podepsaný protokol se už nemění. */
            'signed_at' => $protocol->signed_at?->toIso8601ZuluString('microsecond'),
        ];
    }
}
