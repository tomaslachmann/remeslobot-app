<?php

namespace App\Http\Controllers\Storefront;

use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Company\Profile\PublicStorefront;
use App\Domain\Rooms\Channels\Storefront\StorefrontMessages;
use App\Http\Requests\Rooms\WriteRoomMessageRequest;
use App\Http\Storefront\StorefrontLiveAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;

final readonly class StorefrontController
{
    private const string TOO_MANY_MESSAGES = 'Teď toho přišlo moc najednou. Zkuste to prosím za chvíli znovu.';

    public function __construct(private StorefrontMessages $messages, private AssistantPersonas $personas) {}

    public function show(Request $request, string $slug): Response
    {
        return $this->page($request, $slug, self::find($slug));
    }

    public function send(Request $request, string $slug): Response|RedirectResponse
    {
        $profile = self::find($slug);
        $text = $request->input('text');
        if (! self::isMessage($text)) {
            return $this->page($request, $slug, $profile, 'Napište zprávu o délce nejvýše '.WriteRoomMessageRequest::MAX_TEXT.' znaků.');
        }

        $received = $this->messages->receive($profile->companyId, $request->session()->getId(), $text);
        if ($received->roomId === null) {
            return $this->page($request, $slug, $profile, 'Zprávu se nepodařilo přijmout.');
        }

        $request->session()->flash('storefront_sent', $profile->companyId);
        StorefrontLiveAccess::open($request, $profile->companyId);

        return redirect()->route('storefront.show', ['slug' => $slug], 303);
    }

    /** Limit odeslání (#751): zákazník se dozví proč a rozepsaný text mu ve formuláři zůstane. */
    public function tooManyMessages(Request $request, string $slug, int $retryAfter): Response
    {
        $text = $request->input('text');

        return $this->page($request, $slug, self::find($slug), self::TOO_MANY_MESSAGES, 429, self::isMessage($text) ? $text : '')
            ->header('Retry-After', (string) $retryAfter);
    }

    /**
     * Neplatné UTF-8 by spadlo až v databázi (500), proto je to neplatná zpráva jako znak NUL (#920).
     *
     * @phpstan-assert-if-true string $text
     */
    private static function isMessage(mixed $text): bool
    {
        return is_string($text)
            && ! str_contains($text, "\0")
            && mb_check_encoding($text, 'UTF-8')
            && Validator::make(['text' => $text], ['text' => ['required', 'max:'.WriteRoomMessageRequest::MAX_TEXT]])->passes();
    }

    private static function find(string $slug): PublicStorefront
    {
        return PublicStorefront::find($slug) ?? abort(404);
    }

    private function page(Request $request, string $slug, PublicStorefront $profile, ?string $error = null, int $errorStatus = 422, string $draft = ''): Response
    {
        $gateway = config('services.gateway.storefront_url');
        $live = is_string($gateway) && $gateway !== '' && StorefrontLiveAccess::isOpen($request, $profile->companyId);

        return response()->view('storefront.page', [
            'slug' => $slug,
            'gateway' => $live ? $gateway : '',
            'assistantName' => $live ? $this->personas->of($profile->companyId)->name : '',
            'profile' => $profile,
            'token' => $request->session()->token(),
            'sent' => $request->session()->get('storefront_sent') === $profile->companyId,
            'error' => $error,
            'draft' => $draft,
            'maxText' => WriteRoomMessageRequest::MAX_TEXT,
        ], $error === null ? 200 : $errorStatus)->header('Cache-Control', 'private, no-store');
    }
}
