<?php

namespace App\Domain\Assistant\Tools\HoldAppointment;

use App\Domain\Actions\Result;
use App\Domain\Company\Persona\AssistantPersona;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\SpokenTime;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * Texty nástroje podržení složené ze skutečného výsledku akce (`state`), ne z toho, že brána akci
 * pustila (#345, upřesnění bodu 5): instruktivní text pro model s fakty (termín, poptávka, volné
 * časy) a zpráva řemeslníkovi u „proveď a oznam“. „Domluvil jsem…“ smí jen domluvený termín;
 * termín, který čeká kvůli srážce, to řekne. Podle druhu termínu se texty neliší. Časy pro model
 * (`free_slots`, `hold_expires_at`) jsou v pásmu firmy (#621), jako v nástrojích kalendáře.
 */
final readonly class HoldTexts
{
    /** Text pro model podle stavu termínu po podržení. */
    private const array STATE_TEXT = [
        'agreed' => 'Termín je domluvený a řemeslník dostal zprávu.',
        'awaiting_tradesman' => 'Termín je podržený a čeká na potvrzení řemeslníka do hold_expires_at. Řemeslník ho potvrdí, navrhne jiný čas, nebo odmítne; nic, co na tom závisí, neslibuj.',
    ];

    /**
     * Zpráva řemeslníkovi podle stavu termínu: věta parťáka v jeho rodě (žena, muž; `%s` je čas
     * termínu česky) a výzva v oslovení řemeslníka (ty, vy; #398).
     */
    private const array STATE_NOTICE = [
        'agreed' => [
            ['Domluvila jsem termín %s.', 'Domluvil jsem termín %s.'],
            [' Oblast termínů je povolená; když se ti nehodí, zruš ho.', ' Oblast termínů je povolená; když se vám nehodí, zrušte ho.'],
        ],
        'awaiting_tradesman' => [
            ['Podržela jsem termín %s,', 'Podržel jsem termín %s,'],
            [' čeká na tvoje potvrzení.', ' čeká na vaše potvrzení.'],
        ],
    ];

    private const string COLLISION_TEXT = ' Kryje se s jiným čekajícím termínem a srážku rozhodne řemeslník.';

    /** Srážka v oslovení řemeslníka (ty, vy). */
    private const array COLLISION_NOTICE = [' Kryje se s jiným čekajícím termínem, srážku rozhodneš v otázce ke srážce.', ' Kryje se s jiným čekajícím termínem, srážku rozhodnete v otázce ke srážce.'];

    private const string FREE_SLOTS = ' Nabídni zákazníkovi volné časy ze scénáře. Na další časy a na práci se podívej přes nástroj list_free_slots a nabídni je z jeho výsledku. Když volno není, zeptej se řemeslníka přes ask_tradesman. Podrž až čas, který si zákazník vybere.';

    /** Poptávka vznikla, ale termín k ní ne (souběh): další pokus k téže žádosti ji použije. */
    private const string ENQUIRY_KEPT = ' Poptávka zákazníka už vznikla (new_enquiry_job_id); další podržení k téže žádosti pošli s job_id = new_enquiry_job_id, ne null.';

    /** Zpráva řemeslníkovi, když nástroj k termínu založil novou poptávku (L5 z review #401). */
    private const array ENQUIRY_NOTICE = [' K termínu jsem založila novou poptávku.', ' K termínu jsem založil novou poptávku.'];

    /**
     * Text pro model po podržení, které prošlo.
     *
     * @param  list<TimeRange>  $freeSlots  volné časy (u srážky)
     */
    public static function held(Result $hold, ?string $enquiryJobId, array $freeSlots, Timezone $timezone): string
    {
        $state = self::state($hold);
        $text = (self::STATE_TEXT[$state] ?? throw new LogicException("Podržení skončilo ve stavu {$state}."))
            .(self::collides($hold) ? self::COLLISION_TEXT : '');

        $expires = $hold->data['hold_expires_at'] ?? null;

        return self::withFacts($text, $freeSlots, $timezone, [
            'appointment_id' => $hold->data['appointment_id'] ?? null,
            'state' => $state,
            'hold_expires_at' => is_string($expires) ? IsoTimeRange::instantIn(CarbonImmutable::parse($expires), $timezone) : null,
            'new_enquiry_job_id' => $enquiryJobId,
        ]);
    }

    /**
     * Text pro model, když se nepodrželo (`$reason` z akce), s volnými časy, které jde nabídnout,
     * a s poptávkou, kterou volání před podržením založilo (`$enquiryJobId`, review #401, L6).
     *
     * @param  list<TimeRange>  $freeSlots
     */
    public static function refused(string $reason, array $freeSlots, Timezone $timezone, ?string $enquiryJobId = null): string
    {
        $text = "Termín se nepodržel: {$reason}".($enquiryJobId === null ? '' : self::ENQUIRY_KEPT);

        return self::withFacts($text, $freeSlots, $timezone, $enquiryJobId === null ? [] : ['new_enquiry_job_id' => $enquiryJobId]);
    }

    /**
     * Zpráva řemeslníkovi o podržení, které prošlo (`$start` je začátek termínu), v rodě parťáka
     * a v oslovení řemeslníka z persony (jako oznámení AI a vrstva 4 kontextu, #398); řekne i o nové
     * poptávce, kterou volání založilo (`$enquiryJobId`).
     */
    public static function notice(Result $hold, CarbonImmutable $start, Timezone $timezone, ?string $enquiryJobId, AssistantPersona $persona): string
    {
        $state = self::state($hold);
        [$said, $ask] = self::STATE_NOTICE[$state] ?? throw new LogicException("Podržení skončilo ve stavu {$state}.");

        return sprintf($persona->gender->pick(...$said), SpokenTime::of($start, $timezone))
            .$persona->tradesmanAddress->pick(...$ask)
            .(self::collides($hold) ? $persona->tradesmanAddress->pick(...self::COLLISION_NOTICE) : '')
            .($enquiryJobId === null ? '' : $persona->gender->pick(...self::ENQUIRY_NOTICE));
    }

    /** Jiný čekající termín, se kterým se podržení kryje a o kterém rozhodne řemeslník otázkou srážky. */
    public static function collidesWith(Result $hold): ?string
    {
        $kept = $hold->data['collides_with_appointment_id'] ?? null;

        return is_string($kept) ? $kept : null;
    }

    private static function collides(Result $hold): bool
    {
        return self::collidesWith($hold) !== null;
    }

    private static function state(Result $hold): string
    {
        $state = $hold->data['state'] ?? null;

        return is_string($state) ? $state : throw new LogicException('Podržení nemá stav.');
    }

    /**
     * @param  list<TimeRange>  $freeSlots
     * @param  array<string, mixed>  $facts
     */
    private static function withFacts(string $text, array $freeSlots, Timezone $timezone, array $facts): string
    {
        $slots = array_map(fn (TimeRange $slot) => IsoTimeRange::toFieldsIn($slot, $timezone), $freeSlots);
        if ($slots !== []) {
            $text .= self::FREE_SLOTS;
            $facts['free_slots'] = $slots;
        }

        return $facts === [] ? $text : $text."\n".json_encode($facts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
