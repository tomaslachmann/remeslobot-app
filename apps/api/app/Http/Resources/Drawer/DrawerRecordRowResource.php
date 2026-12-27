<?php

namespace App\Http\Resources\Drawer;

use App\Domain\Drawer\Records\Documents\DocumentDateKind;
use App\Domain\Drawer\Records\RecordRow;
use App\Domain\Memories\MemoryOrigin;
use App\Domain\PriceList\PriceListItemOrigin;
use App\Domain\Users\Gender\AccountGender;
use App\Http\OpenApi\Names\Registries\JobSentenceName;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\MissingValue;

/**
 * Řádek záznamu šuplíku, stejný pro každý druh i místo, kde ho aplikace dostane (výpis přihrádky,
 * záznamy pod větou hledání): adresa, podle které jde záznam přečíst celý (`druh/id`), to, podle
 * čeho ho člověk pozná, čas záznamu a stav u druhu, jehož záznam stav má (stav zakázky, potvrzení položky ceníku); slovo ke
 * stavu má aplikace. U člověka je `initial`, iniciála od modelu pro avatar (#458), u paměti `origin`,
 * odkud to Bára ví, slovo k němu má aplikace, a `memory` (#285): kdo to Báře řekl a dokdy platí.
 * U zakázky je `job` (#949): zákazník pro avatar a větu stavu, věta stavu, průběh a ztlumení. U položky ceníku
 * je `price_list_item`: kolikrát byla použita (#1553) a odkud je její cena (#63).
 * U nákladu (`costs`, #1543, #1548) je `cost`: částka, měna, doklad, nejasné údaje a zakázka. U faktury a nabídky je `document`
 * (#2066): věta bez data a datum zvlášť.
 * U dokumentu (`papers`, #2286) je `home`: adresa zakázky nebo člověka, v jehož detailu dokument je.
 *
 * Bere řádek jako pole z {@see RecordRow::toArray()}: tak ho dává výpis i uložená odpověď hledání.
 * Stav, iniciálu, původ a údaje zakázky a paměti tam nese jen řádek druhu, který je má; aplikace
 * dostane vždy celý tvar, kromě `memory` a `price_list_item`, které má jen řádek paměti a položky ceníku. Odpověď hledání uložená před
 * #949 `job` nemá, i u zakázky je pak `null`; paměť v odpovědi uložené před #285 nemá `memory`, položka ceníku
 * v odpovědi uložené před #1553 nemá `price_list_item`, před #63 v něm nemá `origin`.
 *
 * @property array{address: string, kind: string, title: string, subtitle: string|null, date: string|null, status?: string, initial?: string, origin?: string, job?: array<string, mixed>, memory?: array<string, mixed>, price_list_item?: array<string, mixed>, cost?: array<string, mixed>, document?: array<string, mixed>, home?: string} $resource
 */
final class DrawerRecordRowResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{address: string, kind: string, title: string, subtitle: string|null, date: string|null, status: string|null, initial: string|null, origin: string|null, job: array<string, mixed>|null, memory: array<string, mixed>|MissingValue, price_list_item: array<string, mixed>|MissingValue, cost: array<string, mixed>|MissingValue, document: array<string, mixed>|MissingValue, home: string|MissingValue} */
    public function toArray(Request $request): array
    {
        $row = $this->resource;
        /** @var array{quote: array{id: string, payable: int|null, state: string}|null, paid: int}|null $money */
        $money = $row['job']['money'] ?? null;

        return [
            'address' => $row['address'],
            'kind' => $row['kind'],
            'title' => $row['title'],
            /** @var string|null */
            'subtitle' => $row['subtitle'],
            /** @var string|null */
            'date' => $row['date'],
            'status' => $row['status'] ?? null,
            'initial' => $row['initial'] ?? null,
            /** @var MemoryOrigin|null */
            'origin' => $row['origin'] ?? null,
            /**
             * Jen u zakázky, u ostatních druhů `null`. `customer` je zákazník: `address` je adresa
             * člověka (stálá barva avataru), `short_name`, `initial` a `name_forms` (pády krátkého
             * jména, „Čeká na Novákovou“ je `accusative`) jsou data od modelu, bez nich `null`.
             * `sentence` je věta stavu: na kom nebo na čem rozdělaná zakázka stojí, slova k ní má
             * aplikace; `null` u uzavřené zakázky a tam, kde žádná věta neplatí (aplikace ukáže
             * slovo stavu). `progress` je průběh ze všech domluvených termínů zakázky ve dnech firmy:
             * `day` kolikátý den už začal (0, dokud nezačal žádný), `days` z kolika, `next_at` kdy se
             * pokračuje (`null`, když už nic nepřijde); `null` bez domluveného termínu a u uzavřené
             * zakázky. `quoted_at` je, kdy zakázce odešla nabídka, na kterou čeká zákazník (u zakázky
             * bez nabídky ve stavu nabídnuto kdy do něj přešla; `null`, když na zákazníka nic nečeká, i u
             * uzavřené zakázky),
             * `muted` je nabídka, na kterou zákazník 14 dní nenapsal: řádek je ztlumený. `money` (jen vlastník, jinak
             * `null`) je nabídka a zaplaceno v haléřích s DPH, stejné jako v detailu zakázky.
             *
             * @var array{customer: array{address: string, name: string|null, short_name: string|null, initial: string|null, name_forms: array{genitive: string, dative: string, accusative: string, instrumental: string}|null}, sentence: JobSentenceName|null, progress: array{day: int, days: int, next_at: string|null}|null, quoted_at: string|null, muted: bool, money: array{currency: string, quote: array{address: string, payable_hellers: int|null, state: string}|null, paid_hellers: int}|null}|null
             */
            'job' => isset($row['job']) ? [
                ...$row['job'],
                // Řádek nese peníze bez přípon (haléřové klíče patří jen do odpovědí API); starší uložená odpověď hledání je nemá.
                'money' => $money === null ? null : DrawerJobMoney::of($money),
            ] : null,
            /**
             * Jen u paměti, ostatní druhy pole nemají. `author` je, kdo z firmy to Báře řekl
             * (zakladatel 11. 11. 2026: „Ano, jménem“): `you` je ten, kdo čte (řekl to sám, nebo je
             * to paměť o něm), jinak je v `name` jméno kolegy; `null`, když se neví, kdo to byl.
             * `gender` je rod autora (u `you` toho, kdo čte), podle kterého aplikace řekne „řekla“
             * (#992); `null`, když ho účet nemá, a mluví se o něm jako dosud.
             * U jiného původu než `said` to Báře nikdo neřekl: je to člen, v jehož rozhovoru si toho
             * všimla, nebo který poznámku od zákazníka potvrdil.
             * `valid_until` je okamžik, kdy paměť přestala nebo přestane platit (`null` bez omezení);
             * prošlou Bára dál drží a aplikace u ní řekne, že už neplatí.
             *
             * @var array{author: array{you: bool, name: string|null, gender: AccountGender|null}|null, valid_until: string|null}
             *
             * @optional
             */
            'memory' => $row['memory'] ?? new MissingValue,
            /**
             * Jen u položky ceníku, ostatní druhy pole nemají. `uses` je, v kolika odeslaných nabídkách
             * a vystavených dokladech (bez dobropisů) firmy položka je; koncepty se nepočítají. Aplikace ukáže
             * „použito N×“, nulu neukáže. `origin` je, odkud je aktuální cena; slovo k němu má aplikace a ukazuje
             * ho jen u ceny z fotky.
             *
             * @var array{uses: int, origin?: PriceListItemOrigin}
             *
             * @optional
             */
            'price_list_item' => $row['price_list_item'] ?? new MissingValue,
            /**
             * Jen u nákladu, ostatní druhy pole nemají. `cost_id` je id nákladu, `total_hellers` jeho částka v nejmenší
             * jednotce měny `currency` (obojí `null`, když je částka nebo měna nejasná, a pak je to v `unclear`),
             * `work_balance_hellers` je částka, kterou náklad vstupuje do „zbývá na práci“ zakázky ve stejném základu jako
             * `work_balance` (u plátce DPH bez DPH, jinak celková, vždy v CZK); `null`, když do výpočtu nevstoupí (režie,
             * nejasná částka nebo měna, jiná měna než CZK). `receipt` je, jestli má náklad doklad (fotku účtenky), `receipt_file_id` id toho souboru
             * pro `GET /companies/{company}/files/{file}` (`null` bez dokladu), `unclear` jména nejasných údajů a `job` adresa
             * zakázky (`null` u režie).
             *
             * @var array{cost_id: string, total_hellers: int|null, work_balance_hellers: int|null, currency: string|null, receipt: bool, receipt_file_id: string|null, unclear: list<string>, job: string|null}
             *
             * @optional
             */
            'cost' => isset($row['cost']) ? [
                'cost_id' => $row['cost']['cost_id'],
                'total_hellers' => $row['cost']['total'],
                'work_balance_hellers' => $row['cost']['work_balance'] ?? null,
                'currency' => $row['cost']['currency'],
                'receipt' => $row['cost']['receipt'],
                // Odpověď hledání uložená před náhledem účtenky soubor nemá.
                'receipt_file_id' => $row['cost']['receipt_file_id'] ?? null,
                'unclear' => $row['cost']['unclear'],
                'job' => $row['cost']['job'],
            ] : new MissingValue,
            /**
             * Jen u faktury a nabídky, ostatní druhy pole nemají. `summary` je věta pod názvem (odběratel nebo zákazník,
             * částka, u faktury zbývá) bez data a `date` datum zvlášť, `null`, když doklad žádné nemá: `kind` říká, co
             * den znamená (`due` splatnost faktury, `valid_until` platnost nabídky, `lapsed` platnost už skončila), `day`
             * je den (`Y-m-d`). Aplikace z nich skládá podtitulek a den formátuje stejně jako v detailu dokladu, `subtitle` řádku
             * (s ISO datem) je pro Báru. `sent_at` je jen u nabídky: kdy byla odeslána verze, kterou zákazník vidí (`null` u konceptu),
             * i po odpovědi zákazníka. Časy přijetí, odmítnutí a doplacení jsou v pásmu firmy, jen u proběhlého kroku.
             * `revision_no` je číslo zobrazené verze, `pdf_revision_id` odkazuje jen na její hotové PDF.
             *
             * @var array{summary: string, date: array{kind: DocumentDateKind, day: string}|null, sent_at?: string|null, revision_no?: int, pdf_revision_id?: string, accepted_at?: string, declined_at?: string, paid_at?: string}
             *
             * @optional
             */
            'document' => $row['document'] ?? new MissingValue,
            /**
             * Jen u dokumentu, ostatní druhy pole nemají: adresa zakázky (`jobs/…`), a u dokumentu bez zakázky člověka
             * (`people/…`), v jehož detailu je dokument v oddíle Dokumenty. Aplikace tam z řádku vede.
             *
             * @var string
             *
             * @optional
             */
            'home' => $row['home'] ?? new MissingValue,
        ];
    }
}
