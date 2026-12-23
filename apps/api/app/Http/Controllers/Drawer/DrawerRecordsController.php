<?php

namespace App\Http\Controllers\Drawer;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Company\CompanyRoles;
use App\Domain\Drawer\Records\Invoices\InvoicesRecordKind;
use App\Domain\Drawer\Records\Jobs\JobsRecordKind;
use App\Domain\Drawer\Records\Jobs\ShownJobMoney;
use App\Domain\Drawer\Records\People\PeopleRecordKind;
use App\Domain\Drawer\Records\Quotes\QuotesRecordKind;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Drawer\Records\RecordKinds;
use App\Domain\HandoverProtocols\JobHandoverProtocol;
use App\Domain\Jobs\Finances\JobMoney;
use App\Domain\Jobs\Finances\JobWorkBalance;
use App\Domain\Jobs\JobCustomerRoom;
use App\Domain\Rooms\RoomCustomer;
use App\Http\Controllers\Controller;
use App\Http\Requests\Drawer\DrawerRecordsRequest;
use App\Http\Resources\Drawer\DrawerInvoiceResource;
use App\Http\Resources\Drawer\DrawerJobResource;
use App\Http\Resources\Drawer\DrawerJobWorkBalance;
use App\Http\Resources\Drawer\DrawerPersonResource;
use App\Http\Resources\Drawer\DrawerQuoteResource;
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
     * Výpis záznamů jednoho druhu po stránkách: od nejnovějšího, lidé i abecedně.
     *
     * Číst ho mohou všichni aktivní členové firmy; druh `invoices` (faktury a stav úhrady) jen vlastník, členovi
     * je odmítnutí `records_owner_only`, ne prázdná stránka.
     *
     * `kind` je druh záznamu z registru šuplíku a `filters` jeho filtry, třeba
     * `filters[state]=open` u zakázek: `open` jsou rozdělané, `closed` hotové včetně ztracených
     * a zrušených, nebo `filters[group]=customers` u lidí: `customers` mají roli zákazníka, `others`
     * ji nemají. Řadí se podle času záznamu, nikdy podle důležitosti; lidé i abecedně podle
     * příjmení (`filters[order]=alphabetical`). `count` je počet všech
     * záznamů, které dotazu odpovídají, ne jen na stránce. Další stránku načte `cursor`
     * z `next_cursor` se stejnými filtry; `null` znamená poslední stránku. Řádek nese adresu
     * záznamu (`druh/id`) a `status` u druhu, který stav má (stav zakázky), `initial` u člověka
     * (iniciála od modelu pro avatar, bez ní `null`), `origin` u paměti (odkud to Bára ví)
     * a `job` u zakázky (zákazník pro avatar a větu, věta stavu, průběh a ztlumení); u ostatních
     * druhů jsou `null`.
     * Neznámý druh (`unknown_record_kind`), filtr, který druh nemá (`invalid_record_filter`),
     * cizí nebo poškozený kurzor (`invalid_record_cursor`) a druh jen pro vlastníka čtený členem
     * (`records_owner_only`) jsou odmítnutí.
     *
     * @throws Rejection
     */
    public function index(DrawerRecordsRequest $request, string $company): DrawerRecordPageResource
    {
        $query = $this->kinds->query($request->kind(), $request->filters(), cursor: $request->cursor());

        return new DrawerRecordPageResource($this->kinds->list($query, $this->reader($company)));
    }

    /**
     * Celá zakázka: stav, věta stavu, průběh, zákazník, kontakty, návštěvy a místnost zákazníka.
     *
     * Číst ji mohou všichni aktivní členové firmy.
     *
     * `status` je stav zakázky, `close_reason` a `close_note` důvod u ztracené nebo zrušené.
     * `sentence`, `progress`, `quoted_at` a `muted` jsou do hlavičky, stejné jako v řádku výpisu
     * (věta, průběh a `quoted_at` jsou `null` a `muted` je `false` u uzavřené zakázky). `customer` a `contacts` nesou adresy záznamů lidí, `visits` nejvýš dvacet
     * nejnovějších návštěv toho, kdo čte (`visits_count` je počet všech). `room_id` je místnost zákazníka,
     * kam vede „Do místnosti“; `null`, dokud zákazník nenapsal. `work_balance` (jen vlastník, jinak `null`) je vyfakturováno,
     * náklady a „zbývá na práci“ v haléřích CZK (`remaining_hellers` záporné, když náklady převyšují vyfakturované),
     * `basis` je základ (`without_vat` u plátce DPH, `with_vat` u neplátce), `nothing_invoiced` příznak, že nic nevyfakturováno,
     * `complete` a `gaps` neúplné podklady, `other_currencies` náklady v jiných měnách zvlášť. Přehled je pro řemeslníka, ne pro daně.
     * `money` (jen vlastník, jinak `null`) je nabídka a kolik je na fakturách zakázky zaplaceno, v haléřích s DPH. Nabídka je součet přijatých
     * nabídek zakázky se stavem `accepted` (`address` vede na naposledy založenou z nich); když žádná přijatá není, naposledy založená z odeslaných.
     * `handover_protocol` je předávací protokol k podpisu, jinak naposledy podepsaný; `null`, když zakázka žádný nemá.
     * Zakázka jiné firmy je 404.
     *
     * @throws Rejection
     */
    public function job(string $company, string $job): DrawerJobResource
    {
        $reader = $this->reader($company);
        $record = $this->record(JobsRecordKind::NAME, $job, $reader) ?? throw new NotFoundHttpException;

        // Finance jen vlastníkovi: „zbývá na práci“ (#1547) počítá jediná definice (#1467), nabídku a zaplaceno `JobMoney` (#293).
        $owner = CompanyRoles::ownerActs($reader);
        $workBalance = $owner ? DrawerJobWorkBalance::of(JobWorkBalance::of($reader, strtolower($job))) : null;
        $money = $owner ? ShownJobMoney::of(JobMoney::of($reader, strtolower($job))) : null;

        // Místnost (#183) a protokol k podpisu (#280) jsou jen pro aplikaci: Bára je při čtení záznamu nedostává.
        return new DrawerJobResource([
            ...$record, 'room_id' => JobCustomerRoom::of(strtolower($job)), 'work_balance' => $workBalance, 'money' => $money,
            'handover_protocol' => JobHandoverProtocol::of(strtolower($job)),
        ]);
    }

    /**
     * Celý člověk: jména, kontakty, zakázky a místnost.
     *
     * Číst ho mohou všichni aktivní členové firmy.
     *
     * `short_name`, `initial` a `name_forms` (pády krátkého jména) jsou data od modelu a můžou být
     * `null`, dokud je nedodal. `identifier` je identifikátor, kterým se člověk ukazuje; `jobs` nese
     * nejvýš dvacet nejnovějších zakázek (`jobs_count` je počet všech) s `state`: `open` rozdělaná,
     * `closed` hotová včetně ztracených a zrušených. `room_id` je místnost člověka, kam vede
     * „Do místnosti“; `null`, dokud nenapsal. `money` u zakázky (jen vlastník, jinak `null`) je nabídka a zaplaceno
     * jako v detailu zakázky. Člověk jiné firmy je 404. Přes ID sloučeného člověka
     * přijde výsledný člověk, do kterého se sloučil; `address` je pak jeho. `contact_refused` je zákaz
     * kontaktu (zákazník nechce zprávy od Báry) a `billing` jsou fakturační údaje (název, adresa po částech,
     * IČO, DIČ); `null`, když člověk žádné nemá.
     *
     * @throws Rejection
     */
    public function person(string $company, string $person): DrawerPersonResource
    {
        $reader = $this->reader($company);
        $record = $this->record(PeopleRecordKind::NAME, $person, $reader) ?? throw new NotFoundHttpException;

        // Místnost je jen pro aplikaci (#183): Bára ji při čtení záznamu nedostává. Adresa záznamu je
        // výsledného člověka i při čtení přes staré ID sloučeného (#1110), řetěz sloučení se znovu neprochází.
        $address = $record['address'] ?? null;
        $personId = (is_string($address) ? RecordAddress::idOf($address, PeopleRecordKind::NAME) : null)
            ?? throw new LogicException('Čtení člověka nevrátilo adresu člověka.');

        // Peníze kapitol (#1526) jen vlastníkovi a jen aplikaci: stejné jako v detailu zakázky, všechny zakázky naráz.
        /** @var list<array{address: string}> $jobs */
        $jobs = $record['jobs'];
        $ids = array_map(fn (array $job) => (string) RecordAddress::idOf($job['address'], JobsRecordKind::NAME), $jobs);
        $money = CompanyRoles::ownerActs($reader) ? JobMoney::ofJobs($reader, $ids) : [];
        $jobs = array_map(fn (array $job, string $id) => [...$job, 'money' => isset($money[$id]) ? ShownJobMoney::of($money[$id]) : null], $jobs, $ids);

        return new DrawerPersonResource([...$record, 'jobs' => $jobs, 'room_id' => RoomCustomer::roomIdOfPerson($personId)]);
    }

    /**
     * Hlavička faktury: číslo, odběratel, částka k úhradě a zbývající, stav úhrady, plátcovství dodavatele a adresy
     * zakázky a zákazníka.
     *
     * Čte ji jen vlastník firmy (finance, zakladatel 9. 11. 2026); člen dostane odmítnutí `records_owner_only`.
     * Jen vystavené faktury; koncept, jiný druh dokladu, doklad jiné firmy i neexistující ID jsou 404.
     * `payable_hellers` je částka k úhradě a `outstanding_hellers` zbývá zaplatit (záporné je přeplatek: zaplacená faktura opravená dobropisem, stav je pak `paid`), obojí v haléřích v měně
     * `currency`; `vat_payer` je, zda byl dodavatel plátcem DPH při vystavení.
     * `billing_state` je `payable` k úhradě, `overdue` po splatnosti, `paid` uhrazená, `none` bez částky k úhradě; `due_date` a `issue_date`
     * jsou dny. `job` je adresa zakázky (`null` u faktury bez zakázky), `customer` adresa člověka.
     *
     * @throws Rejection
     */
    public function invoice(string $company, string $invoice): DrawerInvoiceResource
    {
        // Odmítnutí registru je tu jen „vlastník čte finance“ (adresu skládá kód), proto jde k aplikaci jako 422.
        $record = $this->kinds->read((new RecordAddress(InvoicesRecordKind::NAME, strtolower($invoice)))->toString(), $this->reader($company))
            ?? throw new NotFoundHttpException;

        return new DrawerInvoiceResource($record);
    }

    /**
     * Detail nabídky: verze, kterou zákazník vidí, všechny verze s částkou a příběh nabídky (#1535).
     *
     * Čte ji jen vlastník firmy (finance, zakladatel 9. 11. 2026); člen dostane odmítnutí `records_owner_only`.
     * Nabídka jiné firmy i neexistující ID jsou 404. `revisions` jsou verze od první: `payable_hellers` je částka
     * k úhradě v haléřích v měně `currency` (`null`, když verze částku nemá), `sent_at` čas odeslání (`null`
     * u konceptu) a `accepted` říká, kterou verzi zákazník přijal. `story` jsou kroky nabídky od nejstaršího
     * (`created`, `edited`, `sent`, `accepted`, `declined`, `withdrawn`) s časem a číslem verze; neznámý druh kroku
     * mobil přeskočí.
     *
     * @throws Rejection
     */
    public function quote(string $company, string $quote): DrawerQuoteResource
    {
        $record = $this->kinds->read((new RecordAddress(QuotesRecordKind::NAME, strtolower($quote)))->toString(), $this->reader($company))
            ?? throw new NotFoundHttpException;

        return new DrawerQuoteResource($record);
    }

    /**
     * Záznam druhu `$kind` podle ID z cesty přes registr druhů; `null`, když ho čtenář nemá. Adresu
     * skládá kód z druhu a UUID, takže odmítnutí registru tu je chyba, ne odpověď řemeslníkovi
     * (kontrakt u detailu 422 nemá).
     *
     * @return array<string, mixed>|null
     */
    private function record(string $kind, string $id, Actor $reader): ?array
    {
        try {
            return $this->kinds->read((new RecordAddress($kind, $id))->toString(), $reader);
        } catch (Rejection $rejection) {
            throw new LogicException('Záznam ze šuplíku nešlo přečíst: '.$rejection->getMessage(), previous: $rejection);
        }
    }

    /** Řemeslník z požadavku: čte sám za sebe ve své firmě. */
    private function reader(string $company): Actor
    {
        return Actor::tradesman(strtolower($company), UserContext::active());
    }
}
