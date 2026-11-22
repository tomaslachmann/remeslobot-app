<?php

namespace App\Domain\Rules;

/**
 * Odkud verze dohody přišla (ADR 0044, datový model §6): věta řemeslníka, seznámení, šablona
 * oboru, návrh parťáka, nebo sloučení lidí (#1111: dohodu přesunulo na výsledného člověka sloučení,
 * `origin_ref` je řádek `person_merges`). Vždy ji potvrdil řemeslník. Stejné hodnoty hlídá CHECK
 * `rule_versions_origin_check`.
 */
enum RuleOrigin: string
{
    case Sentence = 'sentence';
    case Onboarding = 'onboarding';
    case Template = 'template';
    case Proposal = 'proposal';
    case PersonMerge = 'person_merge';
}
