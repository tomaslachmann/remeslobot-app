<?php

namespace App\Http\Controllers\Storefront;

use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Company\Profile\PublicStorefront;
use App\Domain\Rooms\Channels\Storefront\StorefrontMessages;
use App\Http\RateLimits;
use App\Http\Requests\Rooms\WriteRoomMessageRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;

final readonly class StorefrontController
{
    public function __construct(private StorefrontMessages $messages, private AssistantPersonas $personas) {}

    public function show(Request $request, string $slug): Response
    {
        return $this->page($request, $slug, self::find($slug));
    }

    public function send(Request $request, string $slug): Response|RedirectResponse
    {
        $profile = self::find($slug);
        $text = $request->input('text');
        if (
            ! is_string($text)
            || str_contains($text, "\0")
            || Validator::make(['text' => $text], ['text' => ['required', 'max:'.WriteRoomMessageRequest::MAX_TEXT]])->fails()
        ) {
            return $this->page($request, $slug, $profile, 'Napište zprávu o délce nejvýše '.WriteRoomMessageRequest::MAX_TEXT.' znaků.');
        }

        $received = $this->messages->receive($profile->companyId, $request->session()->getId(), $text);
        if ($received->roomId === null) {
            return $this->page($request, $slug, $profile, 'Zprávu se nepodařilo přijmout.');
        }

        $request->session()->flash('storefront_sent', $profile->companyId);
        // Živý kanál se otevře až po první zprávě: kdo jen kouká, PHP dotazováním nezatěžuje.
        $request->session()->put(RateLimits::STOREFRONT_LIVE_SESSION.'.'.$profile->companyId, true);

        return redirect()->route('storefront.show', ['slug' => $slug], 303);
    }

    private static function find(string $slug): PublicStorefront
    {
        return PublicStorefront::find($slug) ?? abort(404);
    }

    private function page(Request $request, string $slug, PublicStorefront $profile, ?string $error = null): Response
    {
        $gateway = config('services.gateway.storefront_url');
        $live = is_string($gateway) && $gateway !== '' && $request->session()->has(RateLimits::STOREFRONT_LIVE_SESSION.'.'.$profile->companyId);

        return response()->view('storefront.page', [
            'slug' => $slug,
            'gateway' => $live ? $gateway : '',
            'assistantName' => $live ? $this->personas->of($profile->companyId)->name : '',
            'profile' => $profile,
            'token' => $request->session()->token(),
            'sent' => $request->session()->get('storefront_sent') === $profile->companyId,
            'error' => $error,
            'maxText' => WriteRoomMessageRequest::MAX_TEXT,
        ], $error === null ? 200 : 422)->header('Cache-Control', 'private, no-store');
    }
}
