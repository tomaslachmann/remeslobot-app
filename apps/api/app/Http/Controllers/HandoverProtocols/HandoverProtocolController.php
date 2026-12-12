<?php

namespace App\Http\Controllers\HandoverProtocols;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Outcome;
use App\Domain\Actions\Rejection;
use App\Domain\Files\FileRejected;
use App\Domain\HandoverProtocols\Actions\SignHandoverProtocol;
use App\Domain\HandoverProtocols\HandoverProtocol;
use App\Domain\HandoverProtocols\Signing\HandoverSignatures;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Requests\HandoverProtocols\SignHandoverProtocolRequest;
use App\Http\Resources\HandoverProtocols\HandoverProtocolResource;
use App\Http\Responses\ActionFailure;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Http\JsonResponse;
use LogicException;

final class HandoverProtocolController extends Controller
{
    /**
     * Předávací protokol zakázky (#1951): co se předává, výhrady, fotky a podpis zákazníka.
     *
     * Čte ho uživatel firmy; protokol jiné firmy a neexistující protokol jsou stejné 404.
     */
    public function show(string $company, string $protocol): HandoverProtocolResource
    {
        return self::read($company, $protocol);
    }

    /**
     * Zákazník podepíše protokol prstem na telefonu řemeslníka (#1951).
     *
     * Obrázek podpisu `file` se uloží jako soubor zakázky a protokol je od té chvíle neměnný. Výhrady zákazníka
     * `reservations` nahradí výhrady v protokolu a podpis platí: klient posílá celé znění výhrad, jak ho zákazník
     * na obrazovce podepisuje (předvyplněné z protokolu), ne jen dodatek; bez nich (i prázdné) zůstanou, jak jsou.
     * Podpis zakázku dokončí; už dokončenou zakázku protokol jen doloží. Podepsaný protokol je 422 `handover_protocol_signed`, ztracená nebo
     * zrušená zakázka 422 `status_final`, jiný soubor než obrázek 422, zastaralá verze 409. Opakování se stejným
     * `Idempotency-Key` podpis neopakuje a vrátí protokol, jak je.
     *
     * @throws Rejection|FileRejected|PostTooLargeException
     */
    public function sign(SignHandoverProtocolRequest $request, HandoverSignatures $signatures, Actions $actions, string $company, string $protocol): HandoverProtocolResource|JsonResponse
    {
        $company = strtolower($company);
        $protocol = strtolower($protocol);
        $version = $request->integer('version');
        $key = RequireIdempotencyKey::key($request);
        $userId = $request->user()?->getAuthIdentifier();
        $actor = Actor::tradesman($company, is_string($userId) ? $userId : throw new LogicException('Uživatele ověřuje middleware user.'));
        $done = $actions->completedWith($actor, SignHandoverProtocol::class, $key, ['protocolId' => $protocol, 'expectedVersion' => $version]);
        if ($done?->outcome === Outcome::Conflict) {
            return ActionFailure::replayed(SignHandoverProtocol::class, $done);
        }
        if ($done === null) {
            $contents = $request->contents();
            try {
                $file = $signatures->store($actor, $protocol, $version, $contents);
            } finally {
                fclose($contents);
            }
            // Bez souboru (protokol teď podepsat nejde) akce odmítne nebo vrátí konflikt dřív, než soubor hledá.
            $sign = new SignHandoverProtocol($protocol, $version, $file ?? '', $request->reservations());
            $result = $actions->run($actor, $sign, $key);
            if (! $result->ok()) {
                return ActionFailure::from($sign, $result);
            }
        }

        return self::read($company, $protocol);
    }

    /** Protokol s fotkami čtený v kontextu firmy (podpis běží mimo transakci požadavku); cizí nebo neexistující je 404. */
    private static function read(string $company, string $id): HandoverProtocolResource
    {
        [$protocol, $photos] = CompanyContext::run(strtolower($company), /** @return array{HandoverProtocol, list<string>} */ function () use ($id): array {
            $protocol = AggregateLookup::find(HandoverProtocol::class, $id);

            return [$protocol, $protocol->photoFileIds()];
        });

        return new HandoverProtocolResource($protocol, $photos);
    }
}
