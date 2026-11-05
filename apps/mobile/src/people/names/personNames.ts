/** Jak člověka API popisuje: celé jméno, krátké jméno od modelu a identifikátor pro čtení (#458). */
export type PersonNames = {
  readonly name: string | null;
  readonly short_name: string | null;
  readonly identifier: string | null;
};

/** Místnost nebo zpráva bez člověka a bez čísla: není jméno ani identifikátor, který ukázat (rozhodnutí zakladatele 5. 11.). */
const hiddenNumber = 'Skryté číslo';

/**
 * Celé jméno do nadpisu (17a „Jana Horáková“). Člověk bez jména se ukáže identifikátorem. Nic se tu
 * neodvozuje ani neskloňuje: krátké jméno a tvary dodává model jako data (ADR 0041).
 */
export function fullName(person: PersonNames | null): string {
  return person?.name ?? person?.identifier ?? hiddenNumber;
}

/** Krátké jméno, kterým se o člověku mluví (17a „Horáková“); než ho model dodá, celé jméno. */
export function shortName(person: PersonNames | null): string {
  return person?.short_name ?? fullName(person);
}
