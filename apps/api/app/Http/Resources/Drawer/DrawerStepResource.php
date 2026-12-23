<?php

namespace App\Http\Resources\Drawer;

use App\Domain\Actions\Outcome;
use App\Domain\Costs\Cost;
use App\Domain\Costs\Text\CostText;
use App\Domain\Drawer\Sections\StepLog\StepLogEntry;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rules\AreaGrants;
use App\Domain\Steps\StepChange;
use App\Domain\Steps\StepKind;
use App\Http\Resources\Rooms\RoomResource;
use App\Support\Time\IsoTimeRange;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\MissingValue;

/**
 * Krok parťáka v deníku (přihrádka Co udělala Bára, návrh 11h). Slova pro řemeslníka skládá
 * aplikace ze stálých hodnot: co krok byl (`kind`, `command`, šablona zprávy), čeho se týkal
 * (`customer`) a jak dopadl (`proposal.outcome`, `command_outcome`, `message.status`). Krok bez zprávy, návrhu
 * i příkazu pojmenuje podle `change` (zákaz kontaktu #1038, obsazeno a nepřítomnost #1606) a `period`. Krok nákladu
 * (#1546) nese navíc `cost`: id nákladu, výčet „částka, popis, zakázka“, který skládá kód z dat nákladu, a jestli je
 * náklad teď zrušený. `undoable` říká, jestli krok teď jde vrátit z deníku (`POST …/drawer/steps/{step}/undo`, #1549).
 * `customer` je člověk místnosti `room_id` ve tvaru `person` hlavičky místnosti; chybí u kroku bez
 * místnosti i u místnosti bez člověka (skryté číslo). Krok z myšlení (#197) nese `thinking`: proč se Bára ozvala.
 *
 * @property StepLogEntry $resource
 */
final class DrawerStepResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{id: string, kind: StepKind, at: string, command: string|null, command_outcome: Outcome|null, change: StepChange|MissingValue, access: string|MissingValue, period: array{starts_at: string, ends_at: string}|MissingValue, previous_period: array{starts_at: string, ends_at: string}|MissingValue, allowed: array{area: string, for: 'customer'|'everyone'}|MissingValue, cost: array{id: string, text: string, cancelled: bool}|MissingValue, undoable: bool, proposal: array{id: string, type: string, outcome: SettlementOutcome|null}|null, room_id: string|null, customer: array<string, mixed>|MissingValue, thinking: array{cues: list<array{kind: string, due_at: string, event: string|null}>, agreement: array{id: string, rule_id: string, sentence: string}|null, decision: array{at: string, kind: string, reason: string, note: string|null, revisit_at: string|null}|null}|MissingValue, message: array{id: string, room_id: string, channel: string, template: string|null, status: OutboundStatus|null, status_reason: string|null, undo_until: string|null}|null} */
    public function toArray(Request $request): array
    {
        $entry = $this->resource;
        $step = $entry->step;
        $proposal = $entry->proposal;
        $message = $entry->message;
        $outcome = $step->result['outcome'] ?? null;
        $change = $step->result['change'] ?? null;
        $change = is_string($change) ? StepChange::tryFrom($change) : null;
        $access = $step->result['access'] ?? null;
        $period = $step->result['period'] ?? null;
        $previousPeriod = $step->result['previous_period'] ?? null;

        return [
            'id' => $step->id,
            /** `did` (udělal), `proposed` (navrhl) nebo `discarded` (zahodil). */
            'kind' => $step->kind,
            /** Čas zápisu kroku v pásmu firmy (ISO 8601). */
            'at' => $entry->at->toIso8601String(),
            /** Odložený příkaz návrhu, který krok provedl nebo neprovedl (`customer_reply`…); `null` u kroku bez příkazu. */
            'command' => $step->deferred_command,
            /**
             * Jak dopadl příkaz kroku: `ok`, nebo proč neprošel (`rejected`, `rejected_hard_limit`…); takový krok je „zahodil“. `null` u kroku bez příkazu.
             *
             * @var Outcome|null
             */
            'command_outcome' => is_string($outcome) ? Outcome::tryFrom($outcome) : null,
            /**
             * Co krok změnil bez zprávy a návrhu (`contact_refused`, `contact_allowed`, `busy_time_recorded`, `absence_recorded`,
             * `busy_time_cancelled`, `absence_cancelled`); chybí u kroku bez takové změny.
             *
             * @var StepChange
             *
             * @optional
             */
            'change' => $change ?? new MissingValue,
            /**
             * Druh vypnutého přístupu (např. calendar) u kroku access_revoked.
             *
             * @var string
             *
             * @optional
             */
            'access' => $change === StepChange::AccessRevoked && is_string($access) ? $access : new MissingValue,
            /**
             * Od–do, kterého se změna týká (obsazení, nepřítomnost, zrušený záznam), v ISO 8601 s posunem pásma firmy;
             * nepřítomnost od půlnoci prvního dne do půlnoci dne návratu. Chybí u kroku bez času.
             *
             * @var array{starts_at: string, ends_at: string}
             *
             * @optional
             */
            'period' => $this->period($period) ?? new MissingValue,
            /**
             * Od–do před změnou u kroku, který čas měnil (přesun termínu `appointment_moved`), ve stejném tvaru jako
             * `period`. Chybí u kroku, který čas neměnil.
             *
             * @var array{starts_at: string, ends_at: string}
             *
             * @optional
             */
            'previous_period' => $this->period($previousPeriod) ?? new MissingValue,
            /**
             * Co řemeslník s potvrzením karty povolil („příště se neptat“, #488): oblast samostatnosti `area` a `for`, pro koho
             * (`customer` zákazník karty, `everyone` všichni). Chybí u kroku bez povolení.
             *
             * @var array{area: string, for: 'customer'|'everyone'}
             *
             * @optional
             */
            'allowed' => $this->allowed($step->result['allowed'] ?? null) ?? new MissingValue,
            /**
             * Náklad, kterého se krok týká (`cost_recorded`, `cost_cancelled`… #1546): `id` nákladu a `text` „částka, popis,
             * zakázka“ (bez zakázky „režie“) pro řádek deníku. Částka je ta po změně, kterou krok zapsal; popis a zakázka
             * jsou aktuální. Dodavatele ani datum nákupu nenese. `cancelled` je, jestli je náklad teď zrušený (třeba po
             * vrácení zápisu z deníku), ať řádek řekne, jak to s ním je. Chybí u kroku bez nákladu.
             *
             * @var array{id: string, text: string, cancelled: bool}
             *
             * @optional
             */
            'cost' => $this->cost($step->result ?? [], $entry->cost) ?? new MissingValue,
            /**
             * Jestli krok teď jde vrátit z deníku (`POST …/drawer/steps/{step}/undo`): zápis nákladu zrušením, zrušení
             * nákladu obnovením, doložení účtenky odpojením, dokud to stav nákladu dovolí. O tom rozhoduje server,
             * aplikace jen ukáže „Vrátit“. Zpráva zákazníkovi se vrací svou cestou podle `message.undo_until`, tady je
             * `false`.
             */
            'undoable' => $entry->undoable,
            /** Návrh, ze kterého krok vznikl: jeho druh a jak ho řemeslník vyřídil (`null` = čeká); `null` u kroku bez návrhu. */
            'proposal' => $proposal === null ? null : ['id' => $proposal->id, 'type' => $proposal->type, 'outcome' => $proposal->outcome],
            /** Aktuální místnost zákazníka, kterého se krok týká; `null`, když krok zákazníka nemá. */
            'room_id' => $entry->roomId,
            'customer' => $entry->customer === null ? new MissingValue : RoomResource::person($entry->customer),
            /**
             * Proč se Bára ozvala (#197), u kroku z myšlení, tedy z tahu, kdy přemýšlela sama od sebe; chybí u kroku
             * z rozhovoru. `cues` jsou podněty, které ji k zamyšlení přivedly, od nejstaršího: `kind` (`event`,
             * `timer`, `revisit`, `clock`), `due_at` kdy na podnět přišla řada (ISO 8601 v pásmu firmy) a `event` typ události,
             * ze které podnět vznikl (`null` u podnětu bez události). `agreement` je dohoda, podle které krok vznikl
             * (`id` verze, `rule_id` dohody v Dohodách a její věta); `null`, když se o žádnou neopřela. `decision`
             * je, jak myšlení skončilo: `kind` (`acted`, `revisit`, `silent`), `reason` ze stálého výčtu, `note`
             * a u `revisit` kdy se podívá znovu; `null`, dokud tah rozhodnutí nezapsal.
             *
             * @var array{cues: list<array{kind: string, due_at: string, event: string|null}>, agreement: array{id: string, rule_id: string, sentence: string}|null, decision: array{at: string, kind: string, reason: string, note: string|null, revisit_at: string|null}|null}
             *
             * @optional
             */
            'thinking' => $entry->thought === null ? new MissingValue : [
                'cues' => array_map(fn (array $cue) => ['kind' => $cue['kind'], 'due_at' => $cue['due_at']->setTimezone($entry->at->getTimezone())->toIso8601String(), 'event' => $cue['event']], $entry->thought['cues']),
                'agreement' => $entry->agreement === null ? null : ['id' => $entry->agreement->id, 'rule_id' => $entry->agreement->rule_id, 'sentence' => $entry->agreement->canonical_sentence],
                'decision' => $entry->thought['decision'] === null ? null : DrawerSilentDecisionResource::decision($entry->thought['decision'], $entry->at->getTimezone()->getName()),
            ],
            /**
             * Zpráva zákazníkovi, kterou krok nese, s aktuálním stavem. `undo_until` je okamžik, do
             * kdy ji jde vrátit (`POST …/rooms/{room}/messages/{message}/undo`, jako v místnosti);
             * `null`, když už odešla, odejít nemůže, nebo jde kanálem bez okna na vrácení. `null`
             * u kroku bez zprávy.
             */
            'message' => $message === null ? null : [
                'id' => $message->id,
                'room_id' => $message->room_id,
                'channel' => $message->channel,
                'template' => $message->template,
                'status' => $message->status,
                'status_reason' => $message->status_reason,
                'undo_until' => $entry->undoUntil?->toIso8601ZuluString('microsecond'),
            ],
        ];
    }

    /**
     * Náklad kroku a jeho výčet z částky kroku, popisu a zakázky nákladu ({@see CostText}).
     *
     * @param  array<string, mixed>  $result
     * @return array{id: string, text: string, cancelled: bool}|null
     */
    private function cost(array $result, ?Cost $cost): ?array
    {
        if ($cost === null) {
            return null;
        }
        $total = $result['total'] ?? null;
        $currency = $result['currency'] ?? null;

        return ['id' => $cost->id, 'text' => CostText::stepLine($cost, is_int($total) ? $total : null, is_string($currency) ? $currency : null), 'cancelled' => $cost->cancelled_at !== null];
    }

    /**
     * Uložené povolení kroku, jen když je celé.
     *
     * @return array{area: string, for: 'customer'|'everyone'}|null
     */
    private function allowed(mixed $stored): ?array
    {
        [$area, $for] = is_array($stored) ? [$stored['area'] ?? null, $stored['for'] ?? null] : [null, null];

        return is_string($area) && ($for === AreaGrants::CUSTOMER || $for === AreaGrants::EVERYONE) ? ['area' => $area, 'for' => $for] : null;
    }

    /**
     * Uložené od–do kroku, jen když je celé (oba okamžiky ISO 8601 s posunem, začátek před koncem).
     *
     * @return array{starts_at: string, ends_at: string}|null
     */
    private function period(mixed $stored): ?array
    {
        if (IsoTimeRange::fromFields($stored) === null || ! is_array($stored) || ! is_string($stored['starts_at'] ?? null) || ! is_string($stored['ends_at'] ?? null)) {
            return null;
        }

        return ['starts_at' => $stored['starts_at'], 'ends_at' => $stored['ends_at']];
    }
}
