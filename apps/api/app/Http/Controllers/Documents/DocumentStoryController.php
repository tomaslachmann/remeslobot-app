<?php

namespace App\Http\Controllers\Documents;

use App\Domain\Documents\Document;
use App\Domain\Documents\Story\DocumentStory;
use App\Http\Controllers\Controller;
use App\Http\Resources\Documents\DocumentStoryResource;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class DocumentStoryController extends Controller
{
    public function __construct(private readonly DocumentStory $story) {}

    /**
     * Příběh vystaveného dokladu: co se s ním stalo a kdy, pro Šuplík a detail zakázky (#1511).
     *
     * Kroky jdou od nejstaršího: vystaveno, PDF připraveno, odesláno zákazníkovi, otevřeno v portálu, platby a jejich storno, dobropisy.
     * Čte ho uživatel firmy dokladu. Koncept, doklad jiné firmy a neexistující doklad jsou stejné 404, ať odpověď
     * neprozradí, jestli doklad existuje. Příběh obsahuje jen druhy kroků a časy, ne částky ani text zpráv.
     *
     * `steps` jsou kroky od nejstaršího, `at` je čas kroku v pásmu firmy (ISO 8601). `kind` je `issued` (vystaveno),
     * `pdf_ready` (PDF připraveno), `sent` (odesláno zákazníkovi kanálem `channel`, např. `sms`), `opened` (zákazník poprvé
     * otevřel doklad v portálu: jednou, s prvním časem), `payment_recorded` (platba zapsána), `payment_reversed` (platba
     * stornována) a `correction` (vystaven dobropis `document_id`). `channel` je jen u `sent` a `document_id` jen u
     * `correction`, jinak `null`. Druhů může přibýt (upomínky), neznámý druh mobil přeskočí.
     *
     * @throws NotFoundHttpException
     */
    public function __invoke(string $company, string $document): DocumentStoryResource
    {
        $issued = Str::isUuid($document) ? Document::query()->where('state', Document::ISSUED)->find(strtolower($document)) : null;

        return new DocumentStoryResource($this->story->of($issued ?? throw new NotFoundHttpException));
    }
}
