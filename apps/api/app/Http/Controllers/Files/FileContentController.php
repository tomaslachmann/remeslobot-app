<?php

namespace App\Http\Controllers\Files;

use App\Domain\Actions\Actor;
use App\Domain\Files\Files;
use App\Http\Controllers\Controller;
use App\Support\Tenancy\UserContext;
use Dedoc\Scramble\Attributes\Response as ResponseContent;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Mime\MimeTypes;

final class FileContentController extends Controller
{
    /**
     * Obsah uloženého souboru firmy (#1548), třeba fotka účtenky
     *
     * Čte ho uživatel firmy souboru; `Content-Type` je typ uloženého obsahu a obsah se posílá proudem. Obrázek nese
     * `Content-Disposition: inline; filename=fotka.<přípona>`, aby náhled v telefonu neukazoval id souboru. Soubor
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
            'Content-Disposition' => $this->disposition($content['mime']),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Jméno nese jen fotka: aplikace z něj bere titulek náhledu i jméno při sdílení. */
    private function disposition(string $mime): string
    {
        $extension = MimeTypes::getDefault()->getExtensions($mime)[0] ?? null;

        return str_starts_with($mime, 'image/') && $extension !== null ? "inline; filename=fotka.{$extension}" : 'inline';
    }
}
