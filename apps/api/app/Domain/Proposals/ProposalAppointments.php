<?php

namespace App\Domain\Proposals;

use App\Domain\Actions\Rejection;
use App\Domain\Appointments\Calendar\AppointmentParts;
use App\Domain\Company\Company;
use App\Domain\Proposals\Types\ProposalTypes;

/**
 * Termíny, na které návrhy odkazují, v jejich aktuálním stavu a s časem v pásmu firmy z kontextu
 * (RLS): který termín to je, říká druh návrhu, jak vypadá, {@see AppointmentParts}. Termín, který
 * ve firmě není, v seznamu návrhu chybí. Pro výpis čekajících karet i výtah historie rozhovoru.
 *
 * @phpstan-import-type AppointmentPart from AppointmentParts
 */
final readonly class ProposalAppointments
{
    public function __construct(private ProposalTypes $types, private AppointmentParts $parts) {}

    /**
     * Termíny vyřízených kart z historie rozhovoru (#805). Druh nebo obsah, který registr už nezná,
     * termín prostě nemá, ať jedna stará karta neshodí tah.
     *
     * @param  list<Proposal>  $proposals
     * @return array<string, list<AppointmentPart>> podle ID návrhu
     */
    public function ofSettled(array $proposals): array
    {
        $referenced = [];
        foreach ($proposals as $proposal) {
            try {
                $referenced[$proposal->id] = $this->types->find($proposal->type)?->appointmentIds($proposal) ?? [];
            } catch (Rejection) {
                $referenced[$proposal->id] = [];
            }
        }

        return $this->read($referenced);
    }

    /**
     * Termíny pro víc seznamů ID jedním čtením; každý seznam bez opakování a v původním pořadí.
     *
     * @template TKey of array-key
     *
     * @param  array<TKey, list<string>>  $referenced
     * @return array<TKey, list<AppointmentPart>>
     */
    public function read(array $referenced): array
    {
        // Databáze vrací ID malými písmeny.
        $lists = array_map(fn (array $ids) => array_values(array_unique(array_map(strtolower(...), $ids))), $referenced);
        $ids = array_values(array_unique(array_merge(...array_values($lists))));
        $found = $ids === [] ? [] : $this->parts->ofAppointments($ids, Company::current()->timezone);

        return array_map(fn (array $list) => array_values(array_filter(array_map(fn (string $id) => $found[$id] ?? null, $list), is_array(...))), $lists);
    }
}
