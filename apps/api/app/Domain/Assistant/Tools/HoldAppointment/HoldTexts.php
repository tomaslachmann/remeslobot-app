<?php

namespace App\Domain\Assistant\Tools\HoldAppointment;

use App\Domain\Actions\Result;
use App\Domain\Company\Persona\AssistantGender;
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
 * termín, který čeká kvůli srážce, to řekne. Podle druhu termínu se texty neliší.
 */
final readonly class HoldTexts
{
    /** Text pro model podle stavu termínu po podržení. */
    private const array STATE_TEXT = [
        'agreed' => 'Termín je domluvený a řemeslník dostal zprávu.',
        'awaiting_tradesman' => 'Termín je podržený a čeká na potvrzení řemeslníka do hold_expires_at. Řemeslník ho potvrdí, navrhne jiný čas, nebo odmítne; nic, co na tom závisí, neslibuj.',
    ];

    /** Zpráva řemeslníkovi podle stavu termínu v ženském a mužském rodě parťáka; `%s` je čas termínu česky. */
    private const array STATE_NOTICE = [
        'agreed' => ['Domluvila jsem termín %s. Oblast termínů je povolená; když se ti nehodí, zruš ho.', 'Domluvil jsem termín %s. Oblast termínů je povolená; když se ti nehodí, zruš ho.'],
        'awaiting_tradesman' => ['Podržela jsem termín %s, čeká na tvoje potvrzení.', 'Podržel jsem termín %s, čeká na tvoje potvrzení.'],
    ];

    private const string COLLISION_TEXT = ' Kryje se s jiným čekajícím termínem a srážku rozhodne řemeslník.';

    private const string COLLISION_NOTICE = ' Kryje se s jiným čekajícím termínem, srážku rozhodneš v otázce ke srážce.';

    private const string FREE_SLOTS = ' Zákazníkovi můžeš nabídnout volné časy z free_slots; podrž až ten, který si vybere.';

    /** Poptávka vznikla, ale termín k ní ne (souběh): další pokus k téže žádosti ji použije. */
    private const string ENQUIRY_KEPT = ' Poptávka zákazníka už vznikla (new_enquiry_job_id); další podržení k téže žádosti pošli s job_id = new_enquiry_job_id, ne null.';

    /** Zpráva řemeslníkovi, když nástroj k termínu založil novou poptávku (L5 z review #401). */
    private const array ENQUIRY_NOTICE = [' K termínu jsem založila novou poptávku.', ' K termínu jsem založil novou poptávku.'];

    /**
     * Text pro model po podržení, které prošlo.
     *
     * @param  list<TimeRange>  $freeSlots  volné časy (u srážky)
     */
    public static function held(Result $hold, ?string $enquiryJobId, array $freeSlots): string
    {
        $state = self::state($hold);
        $text = (self::STATE_TEXT[$state] ?? throw new LogicException("Podržení skončilo ve stavu {$state}."))
            .(self::collides($hold) ? self::COLLISION_TEXT : '');

        return self::withFacts($text, $freeSlots, [
            'appointment_id' => $hold->data['appointment_id'] ?? null,
            'state' => $state,
            'hold_expires_at' => $hold->data['hold_expires_at'] ?? null,
            'new_enquiry_job_id' => $enquiryJobId,
        ]);
    }

    /**
     * Text pro model, když se nepodrželo (`$reason` z akce), s volnými časy, které jde nabídnout,
     * a s poptávkou, kterou volání před podržením založilo (`$enquiryJobId`, review #401, L6).
     *
     * @param  list<TimeRange>  $freeSlots
     */
    public static function refused(string $reason, array $freeSlots, ?string $enquiryJobId = null): string
    {
        $text = "Termín se nepodržel: {$reason}".($enquiryJobId === null ? '' : self::ENQUIRY_KEPT);

        return self::withFacts($text, $freeSlots, $enquiryJobId === null ? [] : ['new_enquiry_job_id' => $enquiryJobId]);
    }

    /**
     * Zpráva řemeslníkovi o podržení, které prošlo (`$start` je začátek termínu), v rodě parťáka
     * (`$gender`, jako oznámení AI); řekne i o nové poptávce, kterou volání založilo (`$enquiryJobId`).
     */
    public static function notice(Result $hold, CarbonImmutable $start, Timezone $timezone, ?string $enquiryJobId, AssistantGender $gender): string
    {
        $state = self::state($hold);
        $notice = self::STATE_NOTICE[$state] ?? throw new LogicException("Podržení skončilo ve stavu {$state}.");

        return sprintf($gender->pick(...$notice), SpokenTime::of($start, $timezone))
            .(self::collides($hold) ? self::COLLISION_NOTICE : '')
            .($enquiryJobId === null ? '' : $gender->pick(...self::ENQUIRY_NOTICE));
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
    private static function withFacts(string $text, array $freeSlots, array $facts): string
    {
        $slots = array_map(fn (TimeRange $slot) => IsoTimeRange::toFields($slot), $freeSlots);
        if ($slots !== []) {
            $text .= self::FREE_SLOTS;
            $facts['free_slots'] = $slots;
        }

        return $facts === [] ? $text : $text."\n".json_encode($facts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
