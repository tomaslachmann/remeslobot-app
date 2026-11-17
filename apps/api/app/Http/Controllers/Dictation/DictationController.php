<?php

namespace App\Http\Controllers\Dictation;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Dictation\Dictations;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireIdempotencyKey;
use App\Http\Requests\Dictation\DictationAnswerRequest;
use App\Http\Requests\Dictation\DictationWindowRequest;
use App\Http\Resources\Dictation\DictationResource;
use Illuminate\Http\Request;
use LogicException;

/**
 * Diktát řemeslníka (ADR 0042, #268): začátek, okna finálních segmentů, konec a odpovědi na otázky
 * po domluvení (#1149). Okna a konec posílá gateway hlasu (#108) s tokenem řemeslníka; model se volá
 * mimo transakci požadavku. Diktát vidí jen ten, kdo ho začal; cizí diktát je 404.
 */
final class DictationController extends Controller
{
    /**
     * Začne diktát: prázdný blok, živost od teď.
     *
     * @throws Rejection
     */
    public function start(Request $request, Dictations $dictations, string $company): DictationResource
    {
        return new DictationResource($dictations->start(self::actor($request, $company), RequireIdempotencyKey::key($request)));
    }

    /**
     * Okno diktátu: finální segmenty po pauze v řeči. Odpověď je stav slotů po tomto okně, hned
     * (synchronně, model běží v požadavku).
     *
     * Okna jednoho diktátu se zpracují jedno po druhém podle `seq`. Okno s `seq` nižším nebo
     * stejným jako poslední přijaté se zahodí (`outcome: stale`) a vrátí platný stav; segmenty
     * v něm přijdou znovu s dalším oknem. Po 40 živých oknech, 3 minutách od začátku nebo nad
     * měkkým stropem útraty firmy (i hned od začátku diktátu) model okna nezpracovává
     * (`live: false`, `outcome: not_live`), segmenty se jen uloží pro finální průchod. Když na diktátu ještě běží předchozí okno déle než 15 sekund, je to odmítnutí
     * `dictation_busy`; po konci diktátu `dictation_finished`.
     *
     * @throws Rejection
     */
    public function window(DictationWindowRequest $request, Dictations $dictations, string $company, string $dictation): DictationResource
    {
        // TODO(#108): gateway posílá okna s narůstajícím `seq` a všemi finálními segmenty diktátu.
        return new DictationResource($dictations->window(self::actor($request, $company), strtolower($dictation), $request->seq(), $request->segments()));
    }

    /**
     * Řemeslník domluvil: finální průchod přes celý diktát a otázky po domluvení (`questions`).
     * Opakovaný konec vrátí, jak diktát skončil. Poslední okno pošle gateway před koncem.
     *
     * @throws Rejection
     */
    public function finish(Request $request, Dictations $dictations, string $company, string $dictation): DictationResource
    {
        // TODO(#108): gateway po domluvení pošle poslední okno a pak konec.
        return new DictationResource($dictations->finish(self::actor($request, $company), strtolower($dictation)));
    }

    /**
     * Odpověď řemeslníka na otázku po domluvení (`questions` ze stavu diktátu). Slot se doplní,
     * pravidla nad hodnotou proběhnou znovu a odpověď vrátí stav diktátu se zbylými otázkami; po
     * poslední otázce vzniknou návrhy ke schválení (`proposal_ids`). Odpověď mimo nabídnuté
     * možnosti je `answer_not_offered`, hodnota, která se k otázce nehodí, `invalid_answer`, oprava
     * bez navržené hodnoty `no_proposed_value`. Otázka, která už neplatí, je `question_not_open`,
     * na běžící diktát `dictation_not_finished`. Opakovaný požadavek se stejným `Idempotency-Key`
     * odpověď nezapíše znovu.
     *
     * @throws Rejection
     */
    public function answer(DictationAnswerRequest $request, Dictations $dictations, string $company, string $dictation): DictationResource
    {
        return new DictationResource($dictations->answer(
            self::actor($request, $company),
            strtolower($dictation),
            $request->slots(),
            $request->correction(),
            $request->slot(),
            $request->value(),
            RequireIdempotencyKey::key($request),
        ));
    }

    /** Řemeslník z tokenu; okna a konec běží mimo transakci, kde kontext uživatele není. */
    private static function actor(Request $request, string $company): Actor
    {
        $userId = $request->user()?->getAuthIdentifier();

        return Actor::tradesman(strtolower($company), is_string($userId) ? $userId : throw new LogicException('Uživatele ověřuje middleware user.'));
    }
}
