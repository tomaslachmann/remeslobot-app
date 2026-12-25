<?php

namespace App\Http\Controllers\Proposals;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Listing;
use App\Domain\Proposals\Proposals;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Requests\Proposals\AnswerRequest;
use App\Http\Resources\Proposals\AnsweredProposalResource;
use App\Http\Resources\Proposals\CancelledProposalResource;
use App\Http\Resources\Proposals\OpenProposalsResource;
use App\Http\Resources\Proposals\ProposalCards;
use App\Http\Responses\ActionFailure;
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
        return new OpenProposalsResource($cards->of($proposals->waiting(listing: Listing::Everything)));
    }

    /**
     * Odpověď řemeslníka na návrh.
     *
     * Opakovaný požadavek se stejným `Idempotency-Key` odpověď neprovede znovu a vrátí původní
     * výsledek. Když návrh mezitím vyřídil jiný telefon, je to odmítnutí `already_decided`
     * („Už vyřízeno.“). Pokud byla otázka nahrazena, nese odmítnutí i `successor_id`. Souhlas s návrhem, který musí podepsat zařízení, nese `payload_hash`
     * a `signature`: bez nich je `signature_required`, s neplatným podpisem `rejected_signature`
     * a s otiskem jiného obsahu `payload_changed`. Odpověď, kterou druh návrhu nezná, je `invalid_answer`.
     * Souhlas s volbou „Ráno v …“ (`morning`) u firmy, která vypnula okno zpráv, je `initiation_closed`.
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
        $alreadyDecided = $result->rejectionCode('') === 'already_decided';
        $successor = $result->data['successor_id'] ?? null;
        if ($alreadyDecided && is_string($successor)) {
            return response()->json([
                'code' => 'already_decided',
                'message' => (string) $result->reason,
                /** @var string
                 * @format uuid
                 */
                'successor_id' => $successor,
            ], 422);
        }
        $option = $alreadyDecided ? $proposals->decidedOption(strtolower($proposal), UserContext::active()) : null;
        if (is_string($option)) {
            return response()->json([
                'code' => 'already_decided',
                'message' => (string) $result->reason,
                /** @var string */
                'decided_option' => $option,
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
