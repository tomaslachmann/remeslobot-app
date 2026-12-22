<?php

namespace App\Http\Controllers\Memories;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Assistant\ToolMemory\ToolMemoryErasure;
use App\Domain\Assistant\Tools\Memories\HeldMemoryAddress;
use App\Domain\Drawer\Records\Memories\MemoriesRecordKind;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Memories\Actions\ForgetMemory;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Responses\ActionFailure;
use App\Support\Tenancy\UserContext;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Paměť pro aplikaci (#286, K5: zlepšování musí být vidět). Co se Bára naučila, s datem a původem,
 * čte aplikace výpisem záznamů druhu `memories` (`GET /companies/{company}/drawer/records`); tady
 * je k tomu vrácení.
 */
final class MemoryController extends Controller
{
    /**
     * Vrátí, co se Bára naučila: paměť zapomene (#286).
     *
     * Je to totéž zapomenutí jako „tohle zapomeň“ v rozhovoru (nástroj `forget_memory`): text paměti
     * i jejích starších znění zmizí a Bára ji příště neví. Zapomenout jde jen to, co přihlášený
     * řemeslník ve výpisu paměti vidí; zapomenutá paměť, paměť o kolegovi ani paměť jiné firmy
     * neexistuje (404). Opakovaný požadavek se stejným klíčem nic znovu neprovede; týž klíč u jiné paměti
     * je odmítnutí `idempotency_key_reused`.
     *
     * @throws Rejection
     */
    public function forget(Request $request, Actions $actions, HeldMemoryAddress $held, ToolMemoryErasure $toolMemory, string $company, string $memory): Response
    {
        // První krok při každém požadavku, stejně jako u nástroje: vstup `remember` ani výsledek hledání nesmí zapomenutý
        // text přehrát v dalším tahu. Když smazání selže, paměť zůstane a řemeslník ji může nechat zapomenout znovu.
        $toolMemory->company(strtolower($company));
        $actor = Actor::tradesman(strtolower($company), UserContext::active());
        $key = RequireIdempotencyKey::key($request);
        $action = new ForgetMemory(strtolower($memory));
        /** @var array<string, mixed> $input */
        $input = get_object_vars($action);
        // Opakování po zapomenutí: paměť už Bára nedrží, výsledek je uložený u klíče. Týž klíč
        // u jiné paměti je jiný požadavek (`idempotency_key_reused`), ne opakování.
        $result = $actions->completedWith($actor, ForgetMemory::class, $key, $input);
        if ($result === null) {
            if ($held->id((new RecordAddress(MemoriesRecordKind::NAME, $action->memoryId))->toString(), $actor) === null) {
                throw new NotFoundHttpException;
            }
            $result = $actions->run($actor, $action, $key);
        }
        if (! $result->ok()) {
            throw ActionFailure::rejection($result);
        }

        return response()->noContent();
    }
}
