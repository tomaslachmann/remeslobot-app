<?php

namespace App\Http\Controllers\Proposals;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Proposals\CardLines\CardLineEditors;
use App\Domain\Proposals\Proposal;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Requests\Proposals\CardLinesRequest;
use App\Http\Resources\Proposals\RevisedCardResource;
use App\Http\Responses\ActionFailure;
use App\Support\Tenancy\UserContext;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Úprava položek konceptu přímo z čekající karty (faktura #1490, nabídka #1536): řemeslník přepíše číslo na kartě a aplikace pošle všechny
 * položky karty. Co karta upravit dovolí, určí modul podle příkazu karty ({@see CardLineEditors}).
 */
final class CardLinesController extends Controller
{
    /**
     * Položky konceptu upravené na kartě.
     *
     * Položky zapíše tatáž úprava konceptu jako úprava větou a čekající karta se nahradí novou nad novou verzí konceptu:
     * původní souhlas propadne a aplikace načte novou kartu z výpisu návrhů. Položky beze změny nic nezapíšou a karta
     * zůstane. Když doklad po úpravě teď vystavit ani poslat nejde (faktura bez účtu firmy, nabídka s uplynulou
     * platností), položky se zapíšou, karta se jen stáhne a odpověď nese důvody v `blockers` bez nové karty.
     * Zastaralá verze (položky mezitím změnila Bára nebo jiný telefon) je 409: aplikace načte aktuální kartu.
     * Karta, na které položky upravit nejde, je `lines_not_editable`; vyřízená karta `already_decided`; přidaná nebo
     * odebraná položka `lines_count_changed`; vystavená faktura `document_already_issued`; přijatá nabídka `quote_closed`;
     * sazba, kterou firma nesmí použít, `vat_code_not_applicable` nebo `vat_rate_not_found`; jiné neplatné hodnoty
     * položky kódem úpravy konceptu.
     * Cizí nebo neznámá karta je 404. Opakování se stejným `Idempotency-Key` vrátí tentýž výsledek.
     *
     * @throws Rejection
     */
    public function update(CardLinesRequest $request, CardLineEditors $editors, string $company, string $proposal): RevisedCardResource|JsonResponse
    {
        $card = Proposal::query()->find(strtolower($proposal)) ?? throw new NotFoundHttpException;
        $revised = $editors->of($card)->revise(
            Actor::tradesman(strtolower($company), UserContext::active()),
            $card,
            $request->integer('expected_version'),
            $request->lines(),
            RequireIdempotencyKey::key($request),
        );

        return $revised->failed === null ? new RevisedCardResource($revised) : ActionFailure::from($revised->action, $revised->failed);
    }
}
