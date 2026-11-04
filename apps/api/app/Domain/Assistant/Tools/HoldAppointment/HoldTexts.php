<?php

namespace App\Domain\Assistant\Tools\HoldAppointment;

use App\Domain\Actions\Result;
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

    /** Zpráva řemeslníkovi podle stavu termínu; `%s` je čas termínu česky. */
    private const array STATE_NOTICE = [
        'agreed' => 'Domluvil jsem termín %s. Oblast termínů je povolená; když se ti nehodí, zruš ho.',
        'awaiting_tradesman' => 'Podržel jsem termín %s, čeká na tvoje potvrzení.',
    ];

    private const string COLLISION_TEXT = ' Kryje se s jiným čekajícím termínem a srážku rozhodne řemeslník.';

    private const string COLLISION_NOTICE = ' Kryje se s jiným čekajícím termínem, srážku rozhodneš v otázce ke srážce.';

    private const string FREE_SLOTS = ' Zákazníkovi můžeš nabídnout volné časy z free_slots; podrž až ten, který si vybere.';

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
     * Text pro model, když se nepodrželo (`$reason` z akce), s volnými časy, které jde nabídnout.
     *
     * @param  list<TimeRange>  $freeSlots
     */
    public static function refused(string $reason, array $freeSlots): string
    {
        return self::withFacts("Termín se nepodržel: {$reason}", $freeSlots, []);
    }

    /** Zpráva řemeslníkovi o podržení, které prošlo (`$start` je začátek termínu). */
    public static function notice(Result $hold, CarbonImmutable $start, Timezone $timezone): string
    {
        $state = self::state($hold);
        $notice = self::STATE_NOTICE[$state] ?? throw new LogicException("Podržení skončilo ve stavu {$state}.");

        return sprintf($notice, SpokenTime::of($start, $timezone)).(self::collides($hold) ? self::COLLISION_NOTICE : '');
    }

    /** Kryje se podržení s jiným čekajícím termínem, o kterém rozhodne řemeslník otázkou srážky? */
    public static function collides(Result $hold): bool
    {
        return is_string($hold->data['collides_with_appointment_id'] ?? null);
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
        $slots = array_map(fn (TimeRange $slot) => ['starts_at' => $slot->start->toIso8601String(), 'ends_at' => $slot->end->toIso8601String()], $freeSlots);
        if ($slots !== []) {
            $text .= self::FREE_SLOTS;
            $facts['free_slots'] = $slots;
        }

        return $facts === [] ? $text : $text."\n".json_encode($facts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
