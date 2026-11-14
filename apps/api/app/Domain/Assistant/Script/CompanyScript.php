<?php

namespace App\Domain\Assistant\Script;

use App\Domain\Appointments\Booking\AlternativeSlots;
use App\Domain\Appointments\Reminders\ReminderTemplate;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Worker\TurnWorker;
use App\Domain\Company\Company;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Company\Principal\Principal;
use App\Domain\Documents\PriceBases\PriceBases;
use App\Domain\People\Person;
use App\Domain\PriceList\PriceListItem;
use App\Domain\Rooms\Channels\Channels;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\LocalDate;
use App\Support\Time\SpokenTime;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Str;

/** Podklady scénáře, vybrané pod RLS firmy. Scénář nic nezapisuje a nedává povolení k akci. */
final readonly class CompanyScript implements Script
{
    public function __construct(
        private AlternativeSlots $calendar,
        private AssistantPersonas $personas,
        private MessageTemplates $templates,
        private Channels $channels,
    ) {}

    public function for(string $companyId, ?string $personId, string $channel, CarbonImmutable $now): ScriptContent
    {
        return $this->content($companyId, $personId, $channel, $now, null);
    }

    public function forApproval(string $companyId, ?string $personId, string $channel, CarbonImmutable $now): ScriptContent
    {
        return $this->content($companyId, $personId, $channel, $now, fn (string $id): ?ScriptSlot => CompanyContext::run($companyId, fn () => $this->earlierOffer($id, $personId, $now)));
    }

    /** @param  (Closure(string): ?ScriptSlot)|null  $earlierOffer */
    private function content(string $companyId, ?string $personId, string $channel, CarbonImmutable $now, ?Closure $earlierOffer): ScriptContent
    {
        return CompanyContext::run($companyId, function () use ($personId, $channel, $now, $earlierOffer): ScriptContent {
            $company = Company::current();
            [$slots, $return] = $this->availability($company, $personId, $now);
            // Za koho Bára se zákazníkem mluví (#1061); neznámého volby a šablony nazvou jako dosud.
            $principal = Principal::of($company->id);
            $persona = $this->personas->of($company->id)->speakingFor($principal);

            return new ScriptContent(
                quickChoices: $this->quickChoices($channel, $persona->principal()),
                prices: $this->confirmedPrices($company),
                slots: $slots,
                topics: $this->topics($company, $return, $principal),
                // TODO(#227): seznam odvodit z registru šablon, až bude rozhodnuté, které šablony model uvidí
                // a jak se ve scénáři jmenují jejich tvrzení; odvození teď by změnilo podklady pro model.
                templates: [
                    new ScriptEntry(HandoffTemplate::NAME, ['text' => $this->templates->render(HandoffTemplate::NAME)->text($persona)]),
                    new ScriptEntry(ReminderTemplate::NAME, ['requires' => 'appointment_id']),
                ],
                personId: $personId,
                earlierOffer: $earlierOffer,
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
     * Celý potvrzený ceník, neořezává se. TODO(#527): u velkého ceníku hledání místo celého kontextu.
     *
     * @return list<ScriptPrice>
     */
    private function confirmedPrices(Company $company): array
    {
        $name = $company->getAttribute('price_basis');
        $basis = $company->vat_payer && is_string($name) ? PriceBases::registered()->get($name) : null;

        return array_values(PriceListItem::confirmed()->orderBy('id')->get()
            ->map(fn (PriceListItem $item) => new ScriptPrice($item, $basis))->all());
    }

    /**
     * Témata scénáře. `speaks_for` je zastupovaný člen se jménem v 1. a 2. pádě (#1061), jen když je známý.
     *
     * @return list<ScriptEntry>
     */
    private function topics(Company $company, ?LocalDate $return, ?Principal $principal): array
    {
        $absent = Str::ucfirst(($principal ?? Principal::placeholder())->nominative);

        return [
            new ScriptEntry('company_profile', ['company_name' => $company->name, 'vat_payer' => $company->vat_payer]),
            ...($principal === null ? [] : [new ScriptEntry('speaks_for', ['name' => $principal->nominative, 'genitive' => $principal->genitive])]),
            // TODO(#307): otázky ze seznámení podle oboru; zatím tři obecné (zakladatel 7. 11. 2026: „Nechat tři obecné (Recommended)“).
            new ScriptEntry('work_intake', ['questions' => ['Co potřebujete udělat?', 'Kde se bude pracovat?', 'Jak velká je plocha nebo rozsah práce?']]),
            ...($return === null ? [] : [new ScriptEntry('return_date', [ScriptEntry::DATE => (string) $return, 'text' => "{$absent} je pryč, zpátky bude: ".SpokenTime::day($return)])]),
        ];
    }

    /**
     * Volné časy zaměření a den návratu; nejasný člověk nebo řemeslník žádné nedává. Volná okna
     * za období, na které se zákazník ptá, i pro práci, čte Bára nástrojem `list_free_slots` (#435).
     *
     * TODO(#261): dohody řemeslníka o termínech.
     *
     * @return array{list<ScriptSlot>, LocalDate|null}
     */
    private function availability(Company $company, ?string $personId, CarbonImmutable $now): array
    {
        $worker = self::worker($personId);
        if ($worker === null) {
            return [[], null];
        }
        [$slots, $return] = $this->calendar->surveys($worker, $now);

        return [array_map(fn (TimeRange $slot) => new ScriptSlot($company->id, $worker, $slot, $company->timezone), $slots), $return];
    }

    /** Čas, který Bára už nabídla: platí, dokud je volný a v budoucnu. */
    private function earlierOffer(string $id, ?string $personId, CarbonImmutable $now): ?ScriptSlot
    {
        $worker = self::worker($personId);
        $company = Company::current();
        $slot = $worker === null ? null : ScriptSlot::fromId($id, $company->id, $worker, $company->timezone);

        return $worker !== null && $slot !== null && $this->calendar->stillFree($worker, $slot->during, $now) ? $slot : null;
    }

    /** Kdo pojede k člověku `$personId`; nejasný člověk nebo řemeslník = `null`. */
    private static function worker(?string $personId): ?string
    {
        $worker = TurnWorker::userId();

        return $worker === null || $personId === null || ! Str::isUuid($personId) || ! Person::query()->whereKey($personId)->exists() ? null : $worker;
    }
}
