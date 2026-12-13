<?php

namespace App\Domain\Assistant\Tools\SaveCustomerContact;

use App\Domain\Actions\Result;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\People\Actions\RecordUnverifiedContact;
use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\People\Person;
use App\Domain\Rooms\Channels\Channels;
use App\Support\Tenancy\CompanyContext;

/**
 * Věty zprávy řemeslníkovi o tom, co zákazník v `save_customer_contact` změnil (#804, #1996): kontakt, který firma má
 * u jiného člověka (jméno jen řemeslníkovi, model ho nevidí), přidaný kontakt známého zákazníka i s dosavadními
 * téhož druhu, které zůstávají, opravené jméno i s dosavadním (review #2021 S1: ať jde změnu vrátit) a přání kanálu.
 * Skládá je z výsledku {@see RecordUnverifiedContact}; zprávu založí nástroj jednou za volání.
 */
final readonly class ContactChanges
{
    /** `%s` jsou přidané kontakty, každý případně s dosavadními ({@see self::BESIDE}). */
    private const string ADDED = 'Zákazník sám uvedl kontakt, který platí hned a zprávy, které mu posíláme sami, půjdou přednostně na něj: %s.';

    private const string BESIDE = '%1$s (dosavadní %2$s zůstává)';

    private const string RENAMED = 'Zákazník opravil své jméno z %1$s na %2$s.';

    private const string CHANNEL = 'Zákazník chce zprávy dostávat %s.';

    /** Zpráva řemeslníkovi podle rodu persony: ženský, mužský tvar. */
    private const array MATCHED = [
        'Zákazník uvedl kontakt, který už firma má u jiného člověka (%s). Nespojila jsem je, kontakt je neověřený.',
        'Zákazník uvedl kontakt, který už firma má u jiného člověka (%s). Nespojil jsem je, kontakt je neověřený.',
    ];

    public function __construct(private IdentifierTypes $types, private Channels $channels, private AssistantPersonas $personas) {}

    /**
     * Věty o kontaktu a jménu z výsledku zápisu; prázdný seznam, když se nic, co má řemeslník vědět, nezměnilo.
     *
     * @return list<string>
     */
    public function of(Result $result, string $companyId, string $customerId): array
    {
        $matched = $result->data['matched_person_ids'] ?? [];
        $added = [];
        foreach (is_array($result->data['added'] ?? null) ? $result->data['added'] : [] as $contact) {
            if (is_array($contact) && is_string($contact['type'] ?? null) && is_string($contact['value'] ?? null)) {
                $added[] = $this->beside($contact['type'], $contact['value'], array_filter((array) ($contact['previous'] ?? []), is_string(...)));
            }
        }
        $previousName = $result->data['previous_name'] ?? null;
        $name = is_string($previousName) ? CompanyContext::run($companyId, fn (): mixed => Person::query()->whereKey($customerId)->value('display_name')) : null;

        return [
            ...(is_array($matched) && $matched !== [] ? [$this->matched($companyId, $matched)] : []),
            ...($added === [] ? [] : [sprintf(self::ADDED, implode(', ', $added))]),
            ...(is_string($previousName) && is_string($name) ? [sprintf(self::RENAMED, $previousName, $name)] : []),
        ];
    }

    /** Věta o přání kanálu `$channel` (jméno z registru). */
    public function channel(string $channel): string
    {
        return sprintf(self::CHANNEL, $this->channels->get($channel)->viaWords());
    }

    /**
     * Přidaný kontakt v zápisu pro čtení, s dosavadními téhož druhu, které zůstávají.
     *
     * @param  array<array-key, string>  $previous  normalizované hodnoty
     */
    private function beside(string $type, string $value, array $previous): string
    {
        $kind = $this->types->get($type);
        $shown = array_map(fn (string $old): string => $kind->shown($old), $previous);

        return $shown === [] ? $kind->shown($value) : sprintf(self::BESIDE, $kind->shown($value), implode(', ', $shown));
    }

    /** @param  array<array-key, mixed>  $personIds */
    private function matched(string $companyId, array $personIds): string
    {
        $owners = CompanyContext::run($companyId, fn () => Person::query()->with('identifiers')->whereIn('id', $personIds)->get());
        $names = $owners->map(fn (Person $person) => $person->shownName() ?? 'bez jména')->implode(', ');

        return sprintf($this->personas->of($companyId)->gender->pick(...self::MATCHED), $names);
    }
}
