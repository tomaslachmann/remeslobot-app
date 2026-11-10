<?php

namespace App\Http\Controllers\Drawer;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Drawer\Records\Jobs\JobsRecordKind;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\Jobs\JobCustomerRoom;
use App\Http\Controllers\Controller;
use App\Http\Requests\Drawer\DrawerRecordsRequest;
use App\Http\Resources\Drawer\DrawerJobResource;
use App\Http\Resources\Drawer\DrawerRecordPageResource;
use App\Support\Tenancy\UserContext;
use LogicException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Záznamy šuplíku pro aplikaci (#912): obsah přihrádek. Čte se jen přes registr druhů
 * ({@see RecordKinds}), stejnou cestou jako Bára, takže platí firma z požadavku, zdroj druhu
 * (návštěvy jen toho, kdo čte) i jeho pevná hranice. Výpis je jeden pro všechny druhy; celý záznam
 * má každý druh jiný, proto má vlastní čtení s vlastním tvarem v kontraktu.
 */
final class DrawerRecordsController extends Controller
{
    public function __construct(private readonly RecordKinds $kinds) {}

    /**
     * Výpis záznamů jednoho druhu: stránka řádků od nejnovějšího.
     *
     * Číst ho mohou všichni aktivní členové firmy.
     *
     * `kind` je druh záznamu z registru šuplíku a `filters` jeho filtry, třeba
     * `filters[state]=open` u zakázek: `open` jsou rozdělané, `closed` hotové včetně ztracených
     * a zrušených. Řadí se vždy podle času záznamu, nikdy podle důležitosti. `count` je počet všech
     * záznamů, které dotazu odpovídají, ne jen na stránce. Další stránku načte `cursor`
     * z `next_cursor` se stejnými filtry; `null` znamená poslední stránku. Řádek nese adresu
     * záznamu (`druh/id`) a `status` u druhu, který stav má (stav zakázky), jinak `null`. Neznámý
     * druh (`unknown_record_kind`), filtr, který druh nemá (`invalid_record_filter`), a cizí nebo
     * poškozený kurzor (`invalid_record_cursor`) jsou odmítnutí.
     *
     * @throws Rejection
     */
    public function index(DrawerRecordsRequest $request, string $company): DrawerRecordPageResource
    {
        $query = $this->kinds->query($request->kind(), $request->filters(), cursor: $request->cursor());

        return new DrawerRecordPageResource($this->kinds->list($query, $this->reader($company)));
    }

    /**
     * Celá zakázka: stav, zákazník, kontakty, návštěvy a místnost zákazníka.
     *
     * Číst ji mohou všichni aktivní členové firmy.
     *
     * `status` je stav zakázky, `close_reason` a `close_note` důvod u ztracené nebo zrušené.
     * `customer` a `contacts` nesou adresy záznamů lidí, `visits` nejvýš dvacet nejnovějších
     * návštěv toho, kdo čte (`visits_count` je počet všech). `room_id` je místnost zákazníka,
     * kam vede „Do místnosti“; `null`, dokud zákazník nenapsal. Zakázka jiné firmy je 404.
     */
    public function job(string $company, string $job): DrawerJobResource
    {
        $record = $this->jobRecord($job, $this->reader($company)) ?? throw new NotFoundHttpException;

        // Místnost je jen pro aplikaci (#183): Bára ji při čtení záznamu nedostává.
        return new DrawerJobResource([...$record, 'room_id' => JobCustomerRoom::of(strtolower($job))]);
    }

    /**
     * Zakázka podle ID z cesty přes registr druhů; `null`, když ji čtenář nemá. Adresu skládá kód
     * z druhu a UUID, takže odmítnutí registru tu je chyba, ne odpověď řemeslníkovi (kontrakt u
     * detailu 422 nemá).
     *
     * @return array<string, mixed>|null
     */
    private function jobRecord(string $job, Actor $reader): ?array
    {
        try {
            return $this->kinds->read((new RecordAddress(JobsRecordKind::NAME, $job))->toString(), $reader);
        } catch (Rejection $rejection) {
            throw new LogicException('Zakázku ze šuplíku nešlo přečíst: '.$rejection->getMessage(), previous: $rejection);
        }
    }

    /** Řemeslník z požadavku: čte sám za sebe ve své firmě. */
    private function reader(string $company): Actor
    {
        return Actor::tradesman(strtolower($company), UserContext::active());
    }
}
