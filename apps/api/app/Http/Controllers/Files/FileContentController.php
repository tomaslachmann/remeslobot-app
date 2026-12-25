<?php

namespace App\Http\Controllers\Files;

use App\Domain\Actions\Actor;
use App\Domain\Files\Files;
use App\Http\Controllers\Controller;
use App\Support\Tenancy\UserContext;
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
    public function __invoke(string $company, string $file, Files $files): StreamedResponse
    {
        $content = $files->content(Actor::tradesman(strtolower($company), UserContext::active()), strtolower($file));

        $response = response()->stream(function () use ($content): void {
            try {
                fpassthru($content['stream']);
            } finally {
                fclose($content['stream']);
            }
        }, 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Length' => (string) $content['size'],
            'Content-Disposition' => 'inline',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
        // Typ určuje uložený obsah; pevná hodnota výše je pro kontrakt.
        $response->headers->set('Content-Type', $content['mime']);

        return $response;
    }
}
