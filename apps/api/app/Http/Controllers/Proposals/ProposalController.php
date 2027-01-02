<?php

namespace App\Http\Controllers\Proposals;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Listing;
use App\Domain\Proposals\Proposals;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Requests\Proposals\AgreementPreviewRequest;
use App\Http\Requests\Proposals\AnswerRequest;
use App\Http\Resources\Proposals\AgreementCardResource;
use App\Http\Resources\Proposals\AnsweredProposalResource;
use App\Http\Resources\Proposals\CancelledProposalResource;
use App\Http\Resources\Proposals\OpenProposalsResource;
use App\Http\Resources\Proposals\ProposalCards;
use App\Http\Responses\ActionFailure;
use App\Support\Memo\ScopedMemo;
use App\Support\Tenancy\UserContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Návrhy parťáka pro řemeslníka ve firmě (#170): výpis těch, které čekají na rozhodnutí,
 * a odpověď na ně přes doménu návrhů (`Proposals::answer`).
 */
final class ProposalController extends Controller
{
    /**
     * Návrhy firmy, které čekají na rozhodnutí, od nejstaršího.
     *
     * Každý návrh nese obsah podle svého druhu a odpovědi, které na něj jde poslat. Oznámení, která jen informují (`informs_only`), jsou ve výpisu, dokud je aplikace neukáže, ale na nic nečekají a do počtu čekajících se nepočítají.
     */
    public function index(Proposals $proposals, ProposalCards $cards): OpenProposalsResource
    {
        // Jeden běh pro čtení i složení karet: čas odeslání, volby i příjemce se opírají o totéž ověření zprávy.
        return new OpenProposalsResource(ScopedMemo::run(fn (): array => $cards->of($proposals->waiting(listing: Listing::Everything))));
    }

    /**
     * Náhled karty dohod.
     *
     * Co by karta řekla a na co by se zeptala s tímhle výběrem dohod a odpověďmi na střety. Nic neukládá. Návrh, který už
     * nečeká nebo dohody nenese, je 404; karta, kterou podle dnešních dohod složit nejde, je odmítnutí `rule_crossing_changed`.
     *
     * @throws Rejection
     */
    public function preview(AgreementPreviewRequest $request, Proposals $proposals, string $company, string $proposal): AgreementCardResource
    {
        return new AgreementCardResource($proposals->agreements(strtolower($proposal), $request->chosen(), $request->decisions()));
    }

    /**
     * Odpověď řemeslníka na návrh.
     *
     * Opakovaný požadavek se stejným `Idempotency-Key` odpověď neprovede znovu a vrátí původní
     * výsledek. Když návrh mezitím vyřídil jiný telefon, je to odmítnutí `already_decided`
     * („Už vyřízeno.“). Pokud byla otázka nahrazena, nese odmítnutí i `successor_id`. Souhlas s návrhem, který musí podepsat zařízení, nese `payload_hash`
     * a `signature`: bez nich je `signature_required`, s neplatným podpisem `rejected_signature`
     * a s otiskem jiného obsahu `payload_changed`. Odpověď, kterou druh návrhu nezná, je `invalid_answer`.
     * Souhlas, po kterém odejde zpráva zákazníkovi, nese `send_at`: `now`, nebo okamžik odkladu z `answer_options`. Okamžik, který
     * už neplatí, je `send_time_changed`, souhlas bez něj, když je na výběr, `send_time_missing`; nic se neprovede.
     *
     * @throws Rejection
     */
    public function answer(AnswerRequest $request, Proposals $proposals, string $company, string $proposal): AnsweredProposalResource|JsonResponse
    {
        $result = $proposals->answer(
            Actor::tradesman(strtolower($company), UserContext::active()),
            strtolower($proposal),
            $request->answer(),
            RequireIdempotencyKey::key($request),
            $request->deviceSignature(),
        );
        $successor = $result->data['successor_id'] ?? null;
        if ($result->rejectionCode('') === 'already_decided' && is_string($successor)) {
            return response()->json([
                'code' => 'already_decided',
                'message' => (string) $result->reason,
                /** @var string
                 * @format uuid
                 */
                'successor_id' => $successor,
            ], 422);
        }
        if (! $result->ok()) {
            // Odpověď verzi nehlídá (rozhoduje podmíněný zápis), neúspěch je vždy odmítnutí (422).
            throw ActionFailure::rejection($result);
        }

        return new AnsweredProposalResource($result);
    }

    /**
     * Potvrzení nabídnutého zrušení návrhu.
     *
     * Návrh musí být ve stavu `cancel_offered`. Jiný otevřený stav vrátí
     * `withdraw_not_allowed`, rozhodnutý návrh vrátí `already_decided`.
     *
     * @throws Rejection
     */
    public function confirmCancel(Request $request, Proposals $proposals, string $company, string $proposal): CancelledProposalResource
    {
        $result = $proposals->confirmCancel(
            Actor::tradesman(strtolower($company), UserContext::active()),
            strtolower($proposal),
            RequireIdempotencyKey::key($request),
        );
        if (! $result->ok()) {
            throw ActionFailure::rejection($result);
        }

        return new CancelledProposalResource($result);
    }
}
