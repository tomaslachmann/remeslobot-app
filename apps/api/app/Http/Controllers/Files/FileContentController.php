<?php

namespace App\Http\Controllers\Files;

use App\Domain\Actions\Actor;
use App\Domain\Files\Files;
use App\Http\Controllers\Controller;
use App\Support\Tenancy\UserContext;
use Dedoc\Scramble\Attributes\Response as ResponseContent;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class FileContentController extends Controller
{
    /**
     * Obsah uloženého souboru firmy (#1548), třeba fotka účtenky
     *
     * Čte ho uživatel firmy souboru; `Content-Type` je typ uloženého obsahu a obsah se posílá proudem. Soubor
     * smazaný (i výmazem), ještě nezkontrolovaný, závadný nebo cizí firmy vrací stejné 404, ať odpověď neprozradí,
     * jestli existuje.
     *
     * @throws ModelNotFoundException
     */
    #[ResponseContent(200, mediaType: 'application/octet-stream', type: 'string', format: 'binary')]
    public function __invoke(string $company, string $file, Files $files): StreamedResponse
    {
        $content = $files->content(Actor::tradesman(strtolower($company), UserContext::active()), strtolower($file));

        return response()->stream(function () use ($content): void {
            try {
                fpassthru($content['stream']);
            } finally {
                fclose($content['stream']);
            }
        }, 200, [
            'Content-Type' => $content['mime'],
            'Content-Length' => (string) $content['size'],
            'Content-Disposition' => 'inline',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
