<?php

namespace App\Domain\Users\DocumentViews;

use App\Domain\Users\Consents\RegistrationDocuments;
use App\Domain\Users\LegalDocuments\LegalText;
use App\Domain\Users\LegalDocuments\ReadableDocument;
use App\Domain\Users\LegalDocuments\TextReference;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Zápis zobrazení dokumentu k přečtení u uživatele (#178), například informace o zpracování
 * údajů (`user_document_views`). U každé registrace se zapíše znění, které obrazovka nabídla
 * odkazem, a zvlášť to, které si uživatel otevřel (zakladatel u #178: „Nabídnutou verzi
 * i otevření (Doporučeno)“). Řádek je jedno znění dokumentu (jméno, verze, jazyk) s časem
 * nabídnutí a otevření. Není to souhlas (zakladatel v #163: „Verzovat + zapsat zobrazení“)
 * a nic neblokuje. Ukládají se hodnoty serveru; klientské jen musí sedět s vydaným zněním.
 *
 * Moje rozhodnutí (implementace): zapíše se i starší vydané znění, pokud ho obrazovka ukázala
 * před vydáním nového (je to pravda o tom, co uživatel dostal). Verze a otisk, které nesedí
 * s žádným vydaným zněním, se nezapíšou a registraci neodmítnou; zůstane po nich varování
 * v logu (jméno dokumentu a poslaná verze, žádné osobní údaje), protože jde o chybu klienta.
 * Stejně tak varování (jen jméno dokumentu) zůstane, když registrace nabídnuté znění dokumentu
 * k přečtení vůbec neposlala: bez něj chybí záznam o nabídnutí a jinak by to nikdo nezjistil.
 * Zapisuje se jen uvnitř akce uživatele (RLS uživatelských tabulek). Přihlášený uživatel si
 * dokument otevře i po registraci ({@see recordOpened()}, #342).
 */
final readonly class DocumentViews
{
    public function __construct(private RegistrationDocuments $documents) {}

    /**
     * @param  DateTimeInterface  $at  čas zápisu; uživatel znění dostal (a otevřel) nejpozději tehdy
     */
    public function record(string $userId, GivenDocuments $given, DateTimeInterface $at): void
    {
        $rows = [];

        foreach ($this->documents->others() as $document) {
            $this->warnIfNotOffered($document, $given);

            foreach (['offered_at' => $given->offered, 'opened_at' => $given->opened] as $column => $references) {
                $text = $this->published($document, $references[$document->name()] ?? null);

                if ($text !== null) {
                    $key = "{$document->name()}:{$text->version}:{$text->language}";
                    $rows[$key] ??= $this->row($userId, $document->name(), $text, $at);
                    $rows[$key][$column] = $at;
                }
            }
        }

        DB::table('user_document_views')->insert(array_values($rows));
    }

    /**
     * Otevření dokumentu přihlášeným uživatelem (#342), mimo registraci. Stejně jako u registrace
     * se zapíše i starší vydané znění ({@see LegalText::findShown()}). Opakované otevření téhož
     * znění (verze a jazyk) jen posune čas otevření; druhý řádek nevznikne (unikát `user_id, kind,
     * version, language`) a čas nabídnutí z registrace zůstane.
     *
     * @return LegalText|null zapsané znění; `null`, když dokument k přečtení neexistuje nebo
     *                        verze a otisk nesedí s žádným jeho vydaným zněním (nic se nezapíše)
     */
    public function recordOpened(string $userId, string $name, TextReference $reference, DateTimeInterface $at): ?LegalText
    {
        $document = array_find($this->documents->others(), fn (ReadableDocument $document) => $document->name() === $name);
        $text = $this->shown($document, $reference);

        if ($text !== null) {
            DB::table('user_document_views')->upsert(
                [[...$this->row($userId, $name, $text, $at), 'opened_at' => $at]],
                ['user_id', 'kind', 'version', 'language'],
                ['opened_at', 'updated_at'],
            );
        }

        return $text;
    }

    /** Varování, když klient nabídnuté znění dokumentu neposlal; registraci to neodmítá. */
    private function warnIfNotOffered(ReadableDocument $document, GivenDocuments $given): void
    {
        if (! isset($given->offered[$document->name()])) {
            Log::warning('Registrace neposlala nabídnuté znění dokumentu k přečtení, nabídnutí se nezapíše.', [
                'document' => $document->name(),
            ]);
        }
    }

    /** Vydané znění dokumentu, které klient ukázal; `null`, když nic neposlal nebo nic nesedí. */
    private function published(ReadableDocument $document, ?TextReference $reference): ?LegalText
    {
        $text = $this->shown($document, $reference);

        if ($reference !== null && $text === null) {
            Log::warning('Zobrazení dokumentu nesedí s žádným vydaným zněním, nezapíše se.', [
                'document' => $document->name(), 'version' => $reference->version,
            ]);
        }

        return $text;
    }

    /** Vydané znění dokumentu, které sedí s verzí a otiskem od klienta; `null`, když nic nesedí. */
    private function shown(?ReadableDocument $document, ?TextReference $reference): ?LegalText
    {
        return $reference === null ? null : $document?->current()->findShown($reference);
    }

    /**
     * Řádek znění dokumentu u uživatele; čas nabídnutí a otevření doplní volající.
     *
     * @return array<string, mixed>
     */
    private function row(string $userId, string $name, LegalText $text, DateTimeInterface $at): array
    {
        return [
            'id' => (string) Str::uuid7(), 'user_id' => $userId, 'kind' => $name, ...$text->columns(),
            'offered_at' => null, 'opened_at' => null, 'created_at' => $at, 'updated_at' => $at,
        ];
    }
}
