<?php

namespace App\Http\Resources\Proposals;

use App\Domain\Conversation\Blocks\ScheduleSlots;
use App\Domain\Jobs\Briefs\EnquiryBrief;
use App\Domain\Jobs\Job;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\InformsOnly;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\SendTimeOffer;
use App\Http\Resources\Rooms\RoomJobResource;
use App\Http\Resources\Rooms\RoomResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Návrh, který čeká na rozhodnutí řemeslníka. `payload` je obsah návrhu v tvaru podle druhu
 * (`type`); větu k zobrazení z něj skládá aplikace. `answer_options` jsou odpovědi, které jde
 * poslat přesně tak, jak jsou; `free_text_field` je pole odpovědi vlastními slovy (`null` = jen
 * volby). `requires_signature`: souhlas musí podepsat zařízení a tento endpoint ho bez podpisu
 * odmítne (`signature_required`, #275). `cancel_offered` je schválení, ke kterému parťák po lhůtě
 * nabídl zrušení; odpovědět na ně jde dál. `appointments` jsou termíny, na které návrh odkazuje,
 * ve stejném tvaru jako termín v bloku kalendáře (kdo a kdy, #614); `payload` se kvůli nim nemění.
 * `customer_message` je kdo a co chtěl (#645): zákazník a text poslední zprávy z rozsahu vstupů,
 * s kanálem, kterým přišla (`channel`, jako u zprávy v historii místnosti), a okamžikem přijetí
 * (`received_at`, #674). Chybí, když na ni návrh neodkazuje nebo když zpráva v místnosti návrhu není.
 * `turn_id` je tah parťáka, ve kterém návrh vznikl (`null` mimo tah): aplikace podle něj drží kartu
 * u věty toho tahu, i když záznam návrhu v rozhovoru ještě nedorazil (#651). `supersedes_id` je
 * otázka, kterou tenhle návrh nahradil (#693); chybí, když žádnou nenahradil.
 * `room_id` je aktuální místnost zákazníka návrhu, po přiřazení skrytého čísla místnost člověka
 * (#547): u subjektu místnost ona sama, u termínu místnost
 * zákazníka jeho zakázky, když ji má. `customer` je člověk té místnosti ve tvaru `person` hlavičky
 * místnosti; chybí u návrhu bez místnosti i u místnosti bez člověka (skryté číslo: `room_id` je,
 * `customer` není a aplikace řekne, že jde o neznámého ze skrytého čísla).
 * `job_sites` jsou zakázky, jejichž místo realizace karta ukáže (#867): u návrhu s termínem zakázka
 * toho termínu v jakémkoli stavu, u návrhu bez termínu poptávky toho člověka od nejstarší; vždy jen
 * zakázky, které místo mají, s `site` ve stejném tvaru jako u zakázky v místnosti. Chybí, když
 * žádná taková není. Které to jsou, skládá {@see ProposalCards}.
 * `send_time` říká, kdy po souhlasu odejde zpráva zákazníkovi (#2550): `later` je odklad na začátek doby zpráv (`at` je týž
 * okamžik jako `send_at` v `answer_options`, `spoken` je znění pro tlačítko), `night` a `too_late` (začátek, na kterém by zpráva už neplatila). Chybí, když není co vybírat.
 * `enquiry` je poptávka, kterou karta nese (CONTEXT: Karta poptávky, #1198): u karty poptávky ta její, u karty s termínem
 * zakázka jejího prvního termínu v jakémkoli stavu, i ruční. Fakta ze záznamů jsou zakázka, místo realizace (`site`, `null` = adresa není) a vedle nich
 * `customer` a `appointments` karty; pod nimi zápis poptávky: část pro zákazníka (`brief`) a zápis firmy (`company_brief`), každý `null`, dokud žádný není. Zápis píše Bára
 * z řeči zákazníka a může ho doplnit firma: je to cizí podklad, ne výrok Báry (review #1232 L1). Vždy podle dnešního
 * stavu, takže se karta doplňuje na místě. Chybí u karty, která poptávku nenese.
 * `recipient` je kudy a kam odejde zpráva, o které karta rozhoduje (#788, karta stropu zpráv a karta schválení zprávy zákazníkovi): `channel` a v něm `address`, vždy podle dnešního stavu stejnou cestou jako odeslání (při schválení se spočítá znovu); `name` jen když je příjemce jiný člověk než zákazník místnosti. Chybí tam, kam zpráva nepůjde (žádný kontakt, vlastní číslo, kanál nedoručuje), a u karty schválení i tam, kde by schválení zprávu odmítlo (nastavení zákazníka, změněný obsah).
 * `asks_because` je věta, že se Bára ptá, protože se kříží dvě dohody (#2537), u karty dohody otázka, co ve střetu
 * s jinou platí (#2470); vždy podle dnešních dohod; aplikace ji připojí
 * k větě karty každého druhu. Chybí, když se žádné nekříží.
 * `agreements` je karta dohod ({@see AgreementCardResource}) podle dnešních dohod; chybí u karty, která žádné nenavrhuje.
 * `signature_request` je žádost o podpis karty (#1810): kdo, kdy a jeho slova; chybí bez platné žádosti.
 * `informs_only` je oznámení, které jen informuje (#1822): na nic nečeká, nemá odpověď, do počtu čekajících se
 * nepočítá a aplikace ho ukáže jako zprávu bez tlačítka. Chybí u návrhu, na kterém něco visí.
 *
 * @property ProposalCard $resource
 */
final class OpenProposalResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{id: string, type: string, status: string, payload: array<string, mixed>, appointments: list<array<string, mixed>>, customer_message?: array<string, mixed>, customer?: array<string, mixed>, job_sites?: list<array<string, mixed>>, enquiry?: array<string, mixed>, answer_options: list<array<string, mixed>>, free_text_field: string|null, send_time?: array{later: array{at: string, spoken: string}|null, night: bool, too_late: string|null}, recipient?: array{channel: string, address?: string, name?: string}, asks_because?: string, agreements?: array<string, mixed>, requires_signature: bool, signature_request?: array{requested_by: string, requested_at: string, said: string|null}, informs_only?: true, created_at: string, room_id: string|null, turn_id: string|null, supersedes_id?: string} */
    public function toArray(Request $request): array
    {
        $open = $this->resource->open;
        $proposal = $open->proposal;
        $message = $open->customerMessage;

        return [
            'id' => $proposal->id,
            'type' => $proposal->type,
            'status' => $proposal->status->value,
            'payload' => $proposal->payload,
            'appointments' => ScheduleSlots::forBlock($open->appointments),
            ...($message === null ? [] : ['customer_message' => ScheduleSlots::withoutMissingShort([
                'customer' => $message->customer,
                'customer_short' => $message->customerShort,
                'text' => $message->text,
                'truncated' => $message->truncated,
                'channel' => $message->channel,
                'received_at' => $message->receivedAt->toIso8601ZuluString('microsecond'),
            ])]),
            ...($open->customer === null ? [] : ['customer' => RoomResource::person($open->customer)]),
            ...($this->resource->jobSites === [] ? [] : ['job_sites' => array_map(fn (Job $job) => ['id' => $job->id, 'title' => $job->title, 'site' => RoomJobResource::site($job)], $this->resource->jobSites)]),
            ...($this->resource->enquiry === null ? [] : ['enquiry' => self::enquiry($this->resource->enquiry, $this->resource->brief, $this->resource->companyBrief)]),
            'answer_options' => $open->options->choices,
            'free_text_field' => $open->options->freeTextField,
            ...self::sendTime($open->options->sendTime),
            ...($this->resource->asksBecause === null ? [] : ['asks_because' => $this->resource->asksBecause]),
            ...($this->resource->agreements === null ? [] : ['agreements' => $this->resource->agreements]),
            'requires_signature' => $proposal->requires_signature,
            ...(($signature = $proposal->signatureRequest()) === null ? [] : ['signature_request' => $signature]),
            ...($this->resource->recipient === null ? [] : ['recipient' => ['channel' => $this->resource->recipient->channel, ...($this->resource->recipient->address === null ? [] : ['address' => $this->resource->recipient->address]), ...($this->resource->recipient->name === null ? [] : ['name' => $this->resource->recipient->name])]]),
            ...(self::informs($proposal) ? ['informs_only' => true] : []),
            'room_id' => $open->roomId,
            'turn_id' => $proposal->turn_id,
            'created_at' => $proposal->created_at?->toIso8601ZuluString() ?? '',
            ...($proposal->supersedes_id === null ? [] : ['supersedes_id' => $proposal->supersedes_id]),
        ];
    }

    /** @return array{send_time?: array{later: array{at: string, spoken: string}|null, night: bool, too_late: string|null}} */
    private static function sendTime(?SendTimeOffer $offer): array
    {
        $later = $offer?->later();

        return $offer === null || ($later === null && ! $offer->tooLate && ! $offer->night) ? [] : ['send_time' => [
            'later' => $later === null ? null : ['at' => $later->toIso8601ZuluString(), 'spoken' => (string) $offer->spoken],
            'night' => $offer->night,
            'too_late' => $offer->tooLate ? $offer->spoken : null,
        ]];
    }

    /** Jen informuje návrh, nebo na něm něco visí ({@see InformsOnly})? */
    private static function informs(Proposal $proposal): bool
    {
        $type = app(ProposalTypes::class)->find($proposal->type);

        return $type instanceof InformsOnly && $type->informs($proposal);
    }

    /**
     * Poptávka karty: zakázka a místo realizace ze záznamů, pod nimi zápis poptávky.
     *
     * @return array{job_id: string, title: string, site: array{address: string, verified: bool}|null, brief: array{about: string, open: string}|null, company_brief: array{about: string, open: string}|null}
     */
    private static function enquiry(Job $job, ?EnquiryBrief $brief, ?EnquiryBrief $companyBrief): array
    {
        return [
            'job_id' => $job->id,
            'title' => $job->title,
            'site' => RoomJobResource::site($job),
            'brief' => $brief === null ? null : ['about' => $brief->about, 'open' => $brief->open],
            'company_brief' => $companyBrief === null ? null : ['about' => $companyBrief->about, 'open' => $companyBrief->open],
        ];
    }
}
