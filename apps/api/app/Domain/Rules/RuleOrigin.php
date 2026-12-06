<?php

namespace App\Domain\Rules;

/**
 * Odkud verze dohody přišla (ADR 0044, datový model §6): věta řemeslníka, seznámení, šablona
 * oboru, návrh parťáka, sloučení lidí (#1111: dohodu přesunulo na výsledného člověka sloučení,
 * `origin_ref` je řádek `person_merges`), nebo výchozí dohoda od produktu (`default`, #1791: nová firma ji dostane
 * při registraci, `confirmed_by` je vlastník, který firmu založil; zakladatel „vse je dohoda my jen dodame defaulty“).
 * Ostatní potvrdil řemeslník. Stejné hodnoty hlídá CHECK `rule_versions_origin_check`.
 */
enum RuleOrigin: string
{
    case Sentence = 'sentence';
    case Onboarding = 'onboarding';
    case Template = 'template';
    case Proposal = 'proposal';
    case PersonMerge = 'person_merge';
    case Default = 'default';
}
