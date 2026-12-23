<?php

namespace App\Domain\Assistant\Script;

use App\Domain\Appointments\Booking\AlternativeSlots;
use App\Domain\Appointments\Reminders\ReminderTemplate;
use App\Domain\Appointments\Travel\DayNeighbours;
use App\Domain\Appointments\Travel\ReachableTime;
use App\Domain\Appointments\Travel\ReachableTimes;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Tools\CustomerJobs;
use App\Domain\Assistant\Worker\TurnWorker;
use App\Domain\Calendar\AppointmentKind;
use App\Domain\Company\Company;
use App\Domain\Company\Principal\CustomerPersonas;
use App\Domain\Company\Principal\Principal;
use App\Domain\Documents\PriceBases\PriceBases;
use App\Domain\People\Person;
use App\Domain\PriceList\PriceListItem;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\LocalDate;
use App\Support\Time\SpokenTime;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Str;

/**
 * Podklady scénáře, vybrané pod RLS firmy. Scénář nic nezapisuje a nedává povolení k akci. Volné dohody řemeslníka
 * podklad nejsou, jsou to jeho pokyny: stojí za scénářem se zdrojem (`CustomerAgreements`, #1220).
 */
final readonly class CompanyScript implements Script
{
    public function __construct(
        private AlternativeSlots $calendar,
        private ReachableTimes $times,
        private CustomerJobs $jobs,
        private CustomerPersonas $personas,
        private MessageTemplates $templates,
        private Channels $channels,
    ) {}

    public function for(string $companyId, ?string $personId, string $channel, CarbonImmutable $now): ScriptContent
    {
        [$worker, $placeIds, $own] = CompanyContext::run($companyId, function () use ($personId): array {
            $worker = self::worker($personId);

            return [$worker, $worker === null ? [null] : $this->jobs->placeIds((string) $personId), DayNeighbours::ownOffers($personId)];
        });
        // Dva termíny jako ve vizi (vize-v4), z kalendáře a s cestou řemeslníka (#143). Volá síť, proto mimo transakci.
        $slots = $worker === null ? [] : $this->times->first($companyId, $worker, AppointmentKind::Survey, $placeIds[0], $now, except: $own);

        return $this->content($companyId, $personId, $worker, $channel, $now, $slots, null);
    }

    public function forApproval(string $companyId, ?string $personId, string $channel, CarbonImmutable $now): ScriptContent
    {
        return $this->forClaims($companyId, $personId, $channel, $now);
    }

    public function forClaims(string $companyId, ?string $personId, string $channel, CarbonImmutable $now): ScriptContent
    {
        $worker = CompanyContext::run($companyId, fn (): ?string => self::worker($personId));

        return $this->content($companyId, $personId, $worker, $channel, $now, [], fn (string $id): ?ScriptSlot => CompanyContext::run($companyId, fn () => $this->earlierOffer($id, $personId, $now)));
    }

    /**
     * @param  string|null  $worker  kdo k člověku pojede; `null` = nejasný člověk nebo řemeslník: ani volné časy, ani den návratu
     * @param  list<ReachableTime>  $slots  volné časy zaměření řemeslníka `$worker`
     * @param  (Closure(string): ?ScriptSlot)|null  $earlierOffer
     */
    private function content(string $companyId, ?string $personId, ?string $worker, string $channel, CarbonImmutable $now, array $slots, ?Closure $earlierOffer): ScriptContent
    {
        return CompanyContext::run($companyId, function () use ($personId, $worker, $channel, $now, $slots, $earlierOffer): ScriptContent {
            $company = Company::current();
            $return = $worker === null ? null : $this->calendar->returnDate($worker, $now);
            // Za koho Bára se zákazníkem mluví (#1061); neznámého volby, šablony a fráze nazvou jako dosud.
            $persona = $this->personas->of($company->id);

            return new ScriptContent(
                quickChoices: $this->quickChoices($channel, $persona->principal()),
                prices: $this->confirmedPrices($company),
                slots: $worker === null ? [] : array_map(fn (ReachableTime $slot) => new ScriptSlot($company->id, $worker, $slot->during, $company->timezone, $slot->basis), $slots),
                topics: $this->topics($company, $return, $persona->principal()),
                // Šablony scénáře vybírá kód, jako dnes (zakladatel 21. 11. 2026 v #227: „Vybírá kód, jako dnes
                // (Recommended)“): seznam je pevný, z registru šablon se neodvozuje.
                templates: [
                    new ScriptEntry(HandoffTemplate::NAME, ['text' => $this->templates->render(HandoffTemplate::NAME)->text($persona)]),
                    new ScriptEntry(ReminderTemplate::NAME, ['requires' => 'appointment_id']),
                ],
                personId: $personId,
                earlierOffer: $earlierOffer,
                principal: $persona->principal(),
            );
        });
    }

    /**
     * Volby doslova z návrhu (`ui-chybi.md`, „Kdy má pan Hájek čas“), „Radši zavolám“ jen mimo hovor.
     *
     * @return list<string>
     */
    private function quickChoices(string $channel, Principal $principal): array
    {
        $choices = ['Mám problém, potřebuju opravu', 'Chci nabídku na větší práci', "Kdy má {$principal->nominative} čas"];

        return $this->channels->get($channel)->spokenReplies() ? $choices : [...$choices, 'Radši zavolám'];
    }

    /**
     * Celý potvrzený ceník, neořezává se. TODO(#527): u velkého ceníku hledání místo celého kontextu. Položka, které po
     * změně plátcovství nesedí sazba ({@see PriceListItem::fitsVatPayer()}, #525), do scénáře nejde: cenu by zákazník
     * dostal s chybnou daní. Opravu sazby nabídne Bára řemeslníkovi.
     *
     * @return list<ScriptPrice>
     */
    private function confirmedPrices(Company $company): array
    {
        $name = $company->getAttribute('price_basis');
        $basis = $company->vat_payer && is_string($name) ? PriceBases::registered()->get($name) : null;

        return array_values(PriceListItem::confirmed()->orderBy('id')->get()
            ->filter(fn (PriceListItem $item) => $item->fitsVatPayer($company->vat_payer))
            ->map(fn (PriceListItem $item) => new ScriptPrice($item, $basis))->all());
    }

    /**
     * Témata scénáře. `speaks_for` je zastupovaný člen se jménem ve všech pádech (#1061), jen když ho známe.
     * Otázky na práci tu nejsou (#1197): na co se zákazníka zeptat, pozná Bára z pokynů režimu a ze zápisu
     * poptávky, ne ze seznamu (zakladatel 18. 11. 2026: „my nebudeme delat formuláře to jde proti moji filozofii
     * aplikace, jen to chce udělat pořádný briefing“). Doptávání tvrzením není, oporu ve scénáři nepotřebuje.
     *
     * @return list<ScriptEntry>
     */
    private function topics(Company $company, ?LocalDate $return, Principal $principal): array
    {
        $absent = Str::ucfirst($principal->nominative);
        $speaksFor = $principal->data();

        return [
            new ScriptEntry('company_profile', ['company_name' => $company->name, 'vat_payer' => $company->vat_payer]),
            ...($speaksFor === null ? [] : [new ScriptEntry('speaks_for', $speaksFor)]),
            ...($return === null ? [] : [new ScriptEntry('return_date', [ScriptEntry::DATE => (string) $return, 'text' => "{$absent} je pryč, zpátky bude: ".SpokenTime::day($return)])]),
        ];
    }

    /**
     * Čas, který Bára už nabídla: platí, dokud je volný, jde ho ještě podržet ({@see AlternativeSlots::stillFree()}) a sedí
     * cesta, se kterou se počítal ({@see ReachableTimes::stillReachable()}, #143). Když zákazník řekne adresu až v tomhle tahu
     * nebo se od nabídky změní sousední termín, čas oporu nemá a Bára se podívá na volná okna znovu (`SlotClaim`).
     */
    private function earlierOffer(string $id, ?string $personId, CarbonImmutable $now): ?ScriptSlot
    {
        $worker = self::worker($personId);
        $company = Company::current();
        $slot = $worker === null ? null : ScriptSlot::fromId($id, $company->id, $worker, $company->timezone);

        return $worker !== null && $slot !== null && $this->calendar->stillFree($worker, $slot->during, $now)
            && $this->times->stillReachable($worker, AppointmentKind::Survey, $slot->during, $slot->basis, $this->jobs->placeIds((string) $personId), $personId, $now) ? $slot : null;
    }

    /** Kdo pojede k člověku `$personId`; nejasný člověk nebo řemeslník = `null`. */
    private static function worker(?string $personId): ?string
    {
        $worker = TurnWorker::userId();

        return $worker === null || $personId === null || ! Str::isUuid($personId) || ! Person::query()->whereKey($personId)->exists() ? null : $worker;
    }
}
