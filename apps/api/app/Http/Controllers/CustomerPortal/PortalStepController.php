<?php

namespace App\Http\Controllers\CustomerPortal;

use App\Domain\Actions\IdempotencyKeyConflict;
use App\Domain\Actions\Outcome;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\CustomerPortal\Steps\PortalStepInput;
use App\Domain\CustomerPortal\Steps\PortalStepRequests;
use App\Domain\CustomerPortal\Steps\StepRejection;
use App\Http\Input\CustomerMessageText;
use App\Support\Time\IsoTimeRange;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;

/**
 * Kroky ze stránky portálu (#35): formulář bez `action` posílá POST na tutéž adresu `/p/{token}`
 * a nese krok, jeho předmět (`subject`), klíč idempotence a verzi ve skrytých polích; token je jen
 * v adrese (rozhodnutí orchestrátora 22. 11. 2026, ADR 0047). Portál nemá relaci ani cookie, takže ani CSRF token:
 * oprávnění je token v cestě, dvojí odeslání chytí klíč a souběžnou změnu verze z vykreslené stránky.
 * Hotový krok přesměruje zpět na stránku; neprovedený ji vykreslí znovu s textem pro zákazníka podle
 * kódu odmítnutí (`lang/cs/portal.php`), nikdy s důvodem akce psaným pro parťáka nebo řemeslníka:
 * konflikt verze 409, odmítnutí a nečitelný vstup 422 (jako `ActionFailure`).
 */
final readonly class PortalStepController
{
    public function __construct(private PortalStepRequests $requests, private PortalLinks $links) {}

    public function step(Request $request, string $token): Response|RedirectResponse
    {
        $key = $request->string('key')->toString();
        if (! Str::isUuid($key)) {
            return $this->page($token, 'stale_page', 422);
        }
        $times = $request->only(['starts_at', 'ends_at']);
        $during = IsoTimeRange::fromFields($times);
        if ($times !== [] && $during === null) {
            return $this->page($token, StepRejection::INVALID_TIMES, 422);
        }
        // Formulář s textem (dotaz) ho musí nést platný; prázdný text sem po ořezu přijde jako `null`.
        $text = null;
        if ($request->exists('text')) {
            $text = $request->input('text');
            if (! CustomerMessageText::valid($text)) {
                return $this->page($token, StepRejection::INVALID_TEXT, 422);
            }
        }
        // Nepovinný důvod (odmítnutí nabídky): prázdný sem po ořezu přijde jako `null` a projde, vyplněný musí být čitelný.
        $reason = $request->input('reason');
        if ($reason !== null && ! CustomerMessageText::valid($reason)) {
            return $this->page($token, StepRejection::INVALID_REASON, 422);
        }
        $subject = $request->string('subject')->toString();
        // Rozepsaný platný text se po odmítnutí vrátí do formuláře své nabídky, ať se neztratí (jako na výloze).
        $typed = $text ?? $reason;
        $draft = $typed === null ? [] : ['subject' => $subject, 'text' => $typed];
        $input = new PortalStepInput(
            $subject,
            PortalStepInput::actionKey($key),
            $request->integer('version'),
            $during,
            $text,
            $reason,
        );
        try {
            $result = $this->requests->run($token, $request->string('step')->toString(), $input);
        } catch (IdempotencyKeyConflict) {
            // Klíč už nese jiný krok nebo se týž právě provádí (formulář odeslaný z jiné, starší stránky).
            return $this->page($token, 'stale_page', 422, $draft);
        }
        if ($result === null) {
            return response()->view('portal.invalid', [], 404);
        }
        if ($result->ok()) {
            return redirect()->route('portal.show', ['token' => $token], 303);
        }

        return $result->outcome === Outcome::Conflict
            ? $this->page($token, 'conflict', 409, $draft)
            : $this->page($token, $result->rejectionCode($result->outcome->value), 422, $draft);
    }

    /**
     * Stránka znovu s textem odmítnutí pro zákazníka podle kódu, neznámý kód obecným textem.
     *
     * @param  array{subject?: string, text?: string}  $draft  rozepsaný text formuláře nabídky `subject`
     */
    private function page(string $token, string $code, int $status, array $draft = []): Response
    {
        $page = $this->links->page($token);
        $notice = 'portal.rejection.'.$code;

        return $page === null
            ? response()->view('portal.invalid', [], 404)
            : response()->view('portal.page', ['page' => $page, 'notice' => __(Lang::has($notice) ? $notice : 'portal.rejection.default'), 'draft' => $draft], $status);
    }
}
