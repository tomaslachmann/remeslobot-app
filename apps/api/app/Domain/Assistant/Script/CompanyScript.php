<?php

namespace App\Domain\Assistant\Script;

use App\Domain\Appointments\Booking\AlternativeSlots;
use App\Domain\Appointments\Reminders\ReminderTemplate;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Assistant\Worker\TurnWorker;
use App\Domain\Company\Company;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Documents\PriceBases\PriceBases;
use App\Domain\People\Person;
use App\Domain\PriceList\PriceListItem;
use App\Domain\Rooms\Channels\Channels;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\LocalDate;
use App\Support\Time\SpokenTime;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/** Podklady scénáře, vybrané pod RLS firmy. Scénář nic nezapisuje a nedává povolení k akci. */
final readonly class CompanyScript implements Script
{
    public function __construct(
        private AlternativeSlots $calendar,
        private AssistantPersonas $personas,
        private HandoffTemplate $handoff,
        private Channels $channels,
    ) {}

    public function for(string $companyId, ?string $personId, string $channel, CarbonImmutable $now): ScriptContent
    {
        return CompanyContext::run($companyId, function () use ($personId, $channel, $now): ScriptContent {
            $company = Company::current();
            [$slots, $return] = $this->availability($company, $personId, $now);

            return new ScriptContent(
                quickChoices: $this->quickChoices($channel),
                prices: $this->confirmedPrices($company),
                slots: $slots,
                topics: $this->topics($company, $return),
                templates: [
                    new ScriptEntry($this->handoff->name(), ['text' => $this->handoff->render($this->personas->of($company->id))]),
                    new ScriptEntry(ReminderTemplate::NAME, ['requires' => 'appointment_id']),
                ],
            );
        });
    }

    /**
     * Volby doslova z návrhu (`ui-chybi.md`), „Radši zavolám“ jen mimo hovor.
     * TODO(#586): „Kdy má pan Hájek čas“, až bude ve scénáři jméno řemeslníka.
     *
     * @return list<string>
     */
    private function quickChoices(string $channel): array
    {
        $choices = ['Mám problém, potřebuju opravu', 'Chci nabídku na větší práci', 'Kdy má řemeslník čas'];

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

    /** @return list<ScriptEntry> */
    private function topics(Company $company, ?LocalDate $return): array
    {
        return [
            new ScriptEntry('company_profile', ['company_name' => $company->name, 'vat_payer' => $company->vat_payer]),
            // TODO(#307): otázky ze seznámení podle oboru; zatím tři obecné (zakladatel 7. 11. 2026: „Nechat tři obecné (Recommended)“).
            new ScriptEntry('work_intake', ['questions' => ['Co potřebujete udělat?', 'Kde se bude pracovat?', 'Jak velká je plocha nebo rozsah práce?']]),
            ...($return === null ? [] : [new ScriptEntry('return_date', ['date' => (string) $return, 'text' => 'Řemeslník je pryč, zpátky bude: '.SpokenTime::day($return)])]),
        ];
    }

    /**
     * Volné časy zaměření a den návratu; nejasný člověk nebo řemeslník žádné nedává.
     *
     * TODO(#603): zdroje soukromého kalendáře zatím nejsou v aplikaci vázané, takže časy ani den
     * návratu v produkci nejsou. TODO(#435): volná okna pro práci. TODO(#261): dohody řemeslníka o termínech.
     *
     * @return array{list<ScriptSlot>, LocalDate|null}
     */
    private function availability(Company $company, ?string $personId, CarbonImmutable $now): array
    {
        $worker = TurnWorker::userId();
        if ($worker === null || $personId === null || ! Str::isUuid($personId) || ! Person::query()->whereKey($personId)->exists()) {
            return [[], null];
        }
        [$slots, $return] = $this->calendar->surveys($worker, $now);

        return [array_map(fn (TimeRange $slot) => new ScriptSlot($company->id, $worker, $slot, $company->timezone), $slots), $return];
    }
}
