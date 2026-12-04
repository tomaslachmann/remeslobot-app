/** Jak člověka API popisuje: celé jméno, krátké jméno od modelu a identifikátor pro čtení (#458). */
export type PersonNames = {
  readonly name: string | null;
  readonly short_name: string | null;
  readonly identifier: string | null;
};

/**
 * Místnost nebo zpráva bez člověka, tedy po hovoru ze skrytého čísla (rozhodnutí zakladatele 5. 11.).
 * TODO(#242), TODO(#669): zpráva s neplatnou adresou (SMS od `VODAFONE`, e-mail, výloha bez
 * `senderPersonId`) člověka taky nemá, ale skryté číslo to není. SMS od textového odesílatele už produkční
 * cestu má (#241) a ukáže se tímhle popiskem; e-mail a výloha zatím ne.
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
