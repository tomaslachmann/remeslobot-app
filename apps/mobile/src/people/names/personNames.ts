/** Jak člověka API popisuje: celé jméno, krátké jméno od modelu a identifikátor pro čtení (#458). */
export type PersonNames = {
  readonly name: string | null;
  readonly short_name: string | null;
  readonly identifier: string | null;
};

/**
 * Místnost nebo zpráva bez člověka, tedy po hovoru ze skrytého čísla (rozhodnutí zakladatele 5. 11.).
 * TODO(#241), TODO(#242), TODO(#23): zpráva s neplatnou adresou (SMS od `VODAFONE`, e-mail, výloha bez
 * `senderPersonId`) by člověka taky neměla, ale skryté číslo to není. Zatím nemá produkční cestu.
 */
const hiddenNumber = 'Skryté číslo';

/** Člověk, který existuje a nemá jméno ani identifikátor, třeba po výmazu (rozhodnutí zakladatele 5. 11.). */
const noName = 'Bez jména';

/**
 * Celé jméno do nadpisu (17a „Jana Horáková“). Člověk bez jména se ukáže identifikátorem. Nic se tu
 * neodvozuje ani neskloňuje: krátké jméno a tvary dodává model jako data (ADR 0041).
 */
export function fullName(person: PersonNames | null): string {
  return person === null ? hiddenNumber : (person.name ?? person.identifier ?? noName);
}

/** Krátké jméno, kterým se o člověku mluví (17a „Horáková“); než ho model dodá, celé jméno. */
export function shortName(person: PersonNames | null): string {
  return person?.short_name ?? fullName(person);
}

/** Není kudy mu psát: bez člověka, nebo člověk bez jakýchkoli údajů (ten kanál taky nemá). */
export function hasNoDetails(person: PersonNames | null): boolean {
  return person === null || (person.name === null && person.identifier === null);
}
