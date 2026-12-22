<?php

namespace App\Domain\Company\Persona\Pairs;

use App\Domain\Company\Persona\AssistantGender;

/**
 * Čtyři hotové dvojice jméno a hlas parťáka (#1649, story #75 příběh 5): Bára, Eva, Tomáš, Petr. Jména a popisy hlasu
 * jsou z návrhu obrazovek (`PERS` v `docs/design/bara/Remeslobot - Bára.dc.html`). Dvojice jsou data, ne chování,
 * proto je to výčet s tabulkou; druh se nikde nevětví. Pády jména jsou psaná data (nic se neskloňuje, ADR 0041):
 * stejná čtyři pole jako `NameCase` u jmen lidí a navíc přivlastňovací tvar množného čísla („Bářiny zprávy“,
 * #457). Tvary vlastního jména z přejmenování větou jsou #1645.
 *
 * `assistant_voice` ve firmě je klíč dvojice ({@see self::value}). Identifikátor hlasu u poskytovatele
 * ({@see self::providerVoice()}) a odkaz na ukázku ({@see self::sampleUrl()}) jsou prázdné, dokud není hlas (#18) ani
 * ukázka (#1650); TODO(#18).
 */
enum AssistantPair: string
{
    case Bara = 'bara';
    case Eva = 'eva';
    case Tomas = 'tomas';
    case Petr = 'petr';

    /** Výchozí dvojice nově založené firmy: Bára. */
    public const self DEFAULT = self::Bara;

    private const array DATA = [
        'bara' => ['name' => 'Bára', 'gender' => 'female', 'voice' => 'ženský hlas', 'description' => 'klidná, vlídná', 'sample_url' => null, 'provider_voice' => null,
            'forms' => ['genitive' => 'Báry', 'dative' => 'Báře', 'accusative' => 'Báru', 'instrumental' => 'Bárou', 'possessive_plural' => 'Bářiny']],
        'eva' => ['name' => 'Eva', 'gender' => 'female', 'voice' => 'ženský hlas', 'description' => 'rázná, rychlá', 'sample_url' => null, 'provider_voice' => null,
            'forms' => ['genitive' => 'Evy', 'dative' => 'Evě', 'accusative' => 'Evu', 'instrumental' => 'Evou', 'possessive_plural' => 'Eviny']],
        'tomas' => ['name' => 'Tomáš', 'gender' => 'male', 'voice' => 'mužský hlas', 'description' => 'klidný, hluboký', 'sample_url' => null, 'provider_voice' => null,
            'forms' => ['genitive' => 'Tomáše', 'dative' => 'Tomášovi', 'accusative' => 'Tomáše', 'instrumental' => 'Tomášem', 'possessive_plural' => 'Tomášovy']],
        'petr' => ['name' => 'Petr', 'gender' => 'male', 'voice' => 'mužský hlas', 'description' => 'věcný, stručný', 'sample_url' => null, 'provider_voice' => null,
            'forms' => ['genitive' => 'Petra', 'dative' => 'Petrovi', 'accusative' => 'Petra', 'instrumental' => 'Petrem', 'possessive_plural' => 'Petrovy']],
    ];

    /** Dvojice podle klíče uloženého v `companies.assistant_voice`; `null`, když to není klíč dvojice. */
    public static function fromKey(?string $key): ?self
    {
        return $key === null ? null : self::tryFrom($key);
    }

    public function personaName(): string
    {
        return self::DATA[$this->value]['name'];
    }

    public function gender(): AssistantGender
    {
        return AssistantGender::from(self::DATA[$this->value]['gender']);
    }

    /** @return array{genitive: string, dative: string, accusative: string, instrumental: string, possessive_plural: string} */
    public function forms(): array
    {
        return self::DATA[$this->value]['forms'];
    }

    /**
     * Slot bloku s nabídkou: klíč, jméno, rod, popis hlasu a odkaz na ukázku.
     *
     * @return array{key: string, name: string, gender: string, voice: string, description: string, sample_url: string|null}
     */
    public function slot(): array
    {
        return [
            'key' => $this->value,
            'name' => $this->personaName(),
            'gender' => $this->gender()->value,
            'voice' => self::DATA[$this->value]['voice'],
            'description' => self::DATA[$this->value]['description'],
            'sample_url' => $this->sampleUrl(),
        ];
    }

    /** Odkaz na ukázku hlasu; prázdný, dokud ukázky nejsou (#1650). */
    public function sampleUrl(): ?string
    {
        return self::row($this)['sample_url'];
    }

    /** Identifikátor hlasu u poskytovatele; prázdný, dokud není převod textu na řeč (TODO(#18)). */
    public function providerVoice(): ?string
    {
        return self::row($this)['provider_voice'];
    }

    /** @return array{name: string, gender: string, voice: string, description: string, forms: array{genitive: string, dative: string, accusative: string, instrumental: string, possessive_plural: string}, sample_url: string|null, provider_voice: string|null} */
    private static function row(self $pair): array
    {
        return self::DATA[$pair->value];
    }
}
