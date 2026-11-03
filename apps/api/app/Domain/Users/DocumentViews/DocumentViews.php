<?php

namespace App\Domain\Users\DocumentViews;

use App\Domain\Users\Consents\RegistrationDocuments;
use App\Domain\Users\LegalDocuments\TextReference;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Zápis zobrazení dokumentu k přečtení u uživatele (#178), například informace o zpracování
 * údajů: jméno dokumentu, verze, otisk a jazyk znění a čas (`user_document_views`). Není to
 * souhlas (zakladatel v #163: „Verzovat + zapsat zobrazení“) a nic neblokuje. Ukládají se
 * hodnoty serveru; klientské jen musí sedět s některým vydaným zněním.
 *
 * Moje rozhodnutí (implementace): zapíše se i starší vydané znění, pokud ho uživatel otevřel
 * před vydáním nového (je to pravda o tom, co viděl). Verze a otisk, které nesedí s žádným
 * vydaným zněním, se nezapíšou a registraci neodmítnou, protože zobrazení nic neblokuje.
 * Zapisuje se jen uvnitř akce uživatele (RLS uživatelských tabulek).
 */
final readonly class DocumentViews
{
    public function __construct(private RegistrationDocuments $documents) {}

    /**
     * @param  array<string, TextReference>  $viewed  otevřené dokumenty podle jména, jak je poslal klient
     * @param  DateTimeInterface  $at  čas zápisu; uživatel dokument viděl nejpozději tehdy
     */
    public function record(string $userId, array $viewed, DateTimeInterface $at): void
    {
        foreach ($this->documents->others() as $document) {
            $reference = $viewed[$document->name()] ?? null;
            $text = $reference === null ? null : $document->current()->findShown($reference);

            if ($text === null) {
                continue;
            }

            DB::table('user_document_views')->insert([
                'id' => (string) Str::uuid7(), 'user_id' => $userId, 'kind' => $document->name(),
                'version' => $text->version, 'content_hash' => $text->hash(), 'language' => $text->language,
                'viewed_at' => $at, 'created_at' => $at, 'updated_at' => $at,
            ]);
        }
    }
}
