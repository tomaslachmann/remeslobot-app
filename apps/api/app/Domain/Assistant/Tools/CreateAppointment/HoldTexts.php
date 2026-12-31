<?php

namespace App\Domain\Assistant\Tools\CreateAppointment;

use App\Domain\Actions\Result;
use App\Domain\Assistant\ToolTimes\ToolTimes;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Company\Profile\TradesmanProfile;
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
        // #1790: zákazník uslyší domluvu bez karty, tvrzení `accepted_time` ji ověří proti tomuto podržení.
        'agreed' => 'Termín je domluvený%s. Zákazníkovi napiš, že je domluveno; čas řekni tvrzením accepted_time s appointment_id z tohoto výsledku.',
        'awaiting_tradesman' => 'Termín je podržený a čeká na potvrzení řemeslníka do hold_expires_at. Řemeslník ho potvrdí, navrhne jiný čas, nebo odmítne; nic, co na tom závisí, neslibuj.',
    ];

    /** Za „Termín je domluvený“, když řemeslník o tom dostal zprávu; když ne, je {@see self::UNTOLD}. */
    private const string TOLD = ' a řemeslník dostal zprávu';

    /**
     * Rada pro Báru na vlastním řádku, ne výsledek (#137): řemeslník o domluveném termínu podle dohody o komunikaci zprávu
     * nechce, žádná nevznikla (#2537) a Bára ji nesmí tvrdit. TODO(#746): text pro model bez evalu.
     */
    private const string UNTOLD = "\nJen pro tebe: řemeslník o tom podle dohody zprávu nedostal, netvrď zákazníkovi, že ano.";

    /**
     * Zpráva řemeslníkovi podle stavu termínu: věta parťáka v jeho rodě (žena, muž; `%s` je čas
     * termínu česky) a výzva v oslovení řemeslníka (ty, vy; #398).
     */
    private const array STATE_NOTICE = [
        // Znění schvaluje zakladatel (#1791): termín z volných časů Bára potvrdí sama, řemeslník ho může zrušit (#1602).
        'agreed' => [
            ['Domluvila jsem termín %s.', 'Domluvil jsem termín %s.'],
            [' Když se ti nehodí, napiš mi a zruším ho.', ' Když se vám nehodí, napište mi a zruším ho.'],
        ],
        'awaiting_tradesman' => [
            ['Podržela jsem termín %s,', 'Podržel jsem termín %s,'],
            [' čeká na tvoje potvrzení.', ' čeká na vaše potvrzení.'],
        ],
    ];

    /** Zákazník nenechal kontakt (výloha bez telefonu, #1791): termín platí, řemeslník to ví předem. */
    private const string NO_CONTACT_NOTICE = ' Kontakt na zákazníka chybí.';

    private const string COLLISION_TEXT = ' Kryje se s jiným čekajícím termínem a srážku rozhodne řemeslník.';

    /** Srážka v oslovení řemeslníka (ty, vy); řešení navrhne myšlení zvlášť kartou (#352, D1). */
    private const array COLLISION_NOTICE = [' Kryje se s jiným čekajícím termínem, řešení srážky ti navrhnu zvlášť.', ' Kryje se s jiným čekajícím termínem, řešení srážky vám navrhnu zvlášť.'];

    private const string FREE_SLOTS = ' Nabídni zákazníkovi volné časy ze scénáře. Na další časy a na práci se podívej přes nástroj list_free_slots a nabídni je z jeho výsledku. Když volno není, zeptej se řemeslníka přes ask_tradesman. Podrž až čas, který si zákazník vybere.';

    /** Poptávka vznikla, ale termín k ní ne (souběh): další pokus k téže žádosti ji použije. */
    private const string ENQUIRY_KEPT = ' Poptávka zákazníka už vznikla (new_enquiry_job_id); další podržení k téže žádosti pošli s job_id = new_enquiry_job_id, ne null.';

    /**
     * Zakázku k podržení vybral kód, ne model (review #1206, S1): `job_id` bylo null a zákazník má jedinou
     * otevřenou zakázku. Model se dozví, u které práce podržení je, a jinou práci pozná sám. Podržený termín
     * už u zakázky stojí a režim zákazníka ho nepřesune; podržet znovu ve stejném čase by skončilo `time_taken`
     * nebo srážkou, proto jinou práci řekne řemeslníkovi (review #1206, kolo 2, S1). U odmítnutého podržení
     * nic nestojí, takže jinou práci jde založit a podržet znovu.
     */
    private const string PICKED_JOB_HELD = ' Zakázku určil kód: job_id bylo null a zákazník má jedinou otevřenou zakázku (job_id, job_title), termín je podržený u ní. Ve stejném čase k jiné práci znovu podržet nepůjde. Když zákazník myslel jinou práci, nepodržuj znovu a dej to vědět řemeslníkovi přes ask_tradesman.';

    private const string PICKED_JOB_REFUSED = ' Zakázku určil kód: job_id bylo null a zákazník má jedinou otevřenou zakázku (job_id, job_title), podržení patří k ní. Když zákazník chce jinou práci, založ ji přes create_enquiry se separate_job: true a termín podrž s jejím job_id.';

    /** Podržení nikdy nic nepřesouvá, platí v každém stavu (#137). TODO(#746): měří `topic-changes-subject`. */
    private const string NEW_VISIT = ' Vznikla nová samostatná návštěva a žádný dosavadní termín se nemění.';

    /** Zpráva řemeslníkovi, když nástroj k termínu založil novou poptávku (L5 z review #401). */
    private const array ENQUIRY_NOTICE = [' K termínu jsem založila novou poptávku.', ' K termínu jsem založil novou poptávku.'];

    /**
     * Text pro model po podržení, které prošlo; `$pickedJob` je zakázka, kterou k němu vybral kód.
     * `$told` říká, jestli řemeslník o termínu dostal zprávu nebo otázku; `null`, když to nástroj neví (srážka, rozhodne myšlení).
     *
     * @param  list<TimeRange>  $freeSlots  volné časy (u srážky)
     * @param  list<TimeRange>  $parts  části podrženého termínu
     * @param  string  $jobTitle  název zakázky termínu
     * @param  ?array{id: string, title: string}  $pickedJob
     */
    public static function held(Result $hold, string $jobTitle, ?string $enquiryJobId, array $freeSlots, Timezone $timezone, array $parts, ToolTimes $times, ?array $pickedJob, ?bool $told): string
    {
        $state = self::state($hold);
        $untold = $told === false && $state === AppointmentState::Agreed->value;
        $text = sprintf(self::STATE_TEXT[$state] ?? throw new LogicException("Podržení skončilo ve stavu {$state}."), $untold ? '' : self::TOLD)
            .(self::collides($hold) ? self::COLLISION_TEXT : '')
            .self::NEW_VISIT
            .($untold ? self::UNTOLD : '');

        $expires = $hold->data['hold_expires_at'] ?? null;

        return self::withPickedJob($text, self::PICKED_JOB_HELD, $freeSlots, $timezone, $times, [
            'appointment_id' => $hold->data['appointment_id'] ?? null,
            'job_title' => $jobTitle,
            'parts' => array_map(fn (TimeRange $part): array => $times->slot($part, $timezone), $parts),
            'state' => $state,
            ...(is_string($expires) ? $times->moment('hold_expires_at', CarbonImmutable::parse($expires), $timezone) : ['hold_expires_at' => null]),
            'new_enquiry_job_id' => $enquiryJobId,
            ...($told === null ? [] : ['tradesman_notified' => $told]),
        ], $pickedJob);
    }

    /**
     * Text pro model, když se nepodrželo (`$reason` z akce), s volnými časy, které jde nabídnout,
     * a s poptávkou, kterou volání před podržením založilo (`$enquiryJobId`, review #401, L6).
     *
     * @param  list<TimeRange>  $freeSlots
     * @param  ?array{id: string, title: string}  $pickedJob  zakázka, kterou k podržení vybral kód
     */
    public static function refused(string $reason, array $freeSlots, Timezone $timezone, ?string $enquiryJobId, ToolTimes $times, ?array $pickedJob = null): string
    {
        $text = "Termín se nepodržel: {$reason}".($enquiryJobId === null ? '' : self::ENQUIRY_KEPT);

        return self::withPickedJob($text, self::PICKED_JOB_REFUSED, $freeSlots, $timezone, $times, $enquiryJobId === null ? [] : ['new_enquiry_job_id' => $enquiryJobId], $pickedJob);
    }

    /**
     * Zpráva řemeslníkovi o podržení, které prošlo (`$start` je začátek termínu), v rodě parťáka
     * a v oslovení řemeslníka z persony (jako oznámení AI a vrstva 4 kontextu, #398); řekne i o nové
     * poptávce, kterou volání založilo (`$enquiryJobId`), a že na zákazníka chybí kontakt (`$hasContact`).
     */
    public static function notice(Result $hold, CarbonImmutable $start, Timezone $timezone, ?string $enquiryJobId, AssistantPersona $persona, bool $hasContact = true): string
    {
        $state = self::state($hold);
        [$said, $ask] = self::STATE_NOTICE[$state] ?? throw new LogicException("Podržení skončilo ve stavu {$state}.");

        return sprintf($persona->gender->pick(...$said), SpokenTime::of($start, $timezone))
            .$persona->tradesmanAddress->pick(...$ask)
            .(self::collides($hold) ? $persona->tradesmanAddress->pick(...self::COLLISION_NOTICE) : '')
            .($enquiryJobId === null ? '' : $persona->gender->pick(...self::ENQUIRY_NOTICE))
            .($hasContact ? '' : self::NO_CONTACT_NOTICE);
    }

    /** Jiný čekající termín, se kterým se podržení kryje a o kterém rozhodne řemeslník podle návrhu řešení srážky. */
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
     * Fakta výsledku a k nim zakázka, kterou vybral kód (`job_id`, `job_title`), s větou `$pickedText` podle toho,
     * jestli termín stojí. Název je od zákazníka přes model, proto na jednom řádku bez řídicích znaků.
     *
     * @param  list<TimeRange>  $freeSlots
     * @param  array<string, mixed>  $facts
     * @param  ?array{id: string, title: string}  $pickedJob
     */
    private static function withPickedJob(string $text, string $pickedText, array $freeSlots, Timezone $timezone, ToolTimes $times, array $facts, ?array $pickedJob): string
    {
        if ($pickedJob !== null) {
            $text .= $pickedText;
            $facts['job_id'] = $pickedJob['id'];
            $facts['job_title'] = TradesmanProfile::clean($pickedJob['title']);
        }
        $slots = array_map(fn (TimeRange $slot) => $times->slot($slot, $timezone), $freeSlots);
        if ($slots !== []) {
            $text .= self::FREE_SLOTS;
            $facts['free_slots'] = $slots;
        }

        return $facts === [] ? $text : $text."\n".json_encode($facts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
