/**
 * Texty obrazovky předávacího protokolu a podpisu prstem (#280). Všechna znění jsou volby agenta, ke schválení
 * zakladatelem.
 */
export const handoverTexts = {
  title: 'Předávací protokol',
  loading: 'Načítám předávací protokol',
  /** Tlačítko v detailu zakázky podle toho, jestli je protokol podepsaný. */
  open: { unsigned: 'Podepsat předávací protokol', signed: 'Předávací protokol' },
  /** Pilulka zpět na zakázku protokolu. */
  backToJob: { label: 'Zpět na zakázku', title: 'Zakázka' },
  work: 'Co se předává',
  reservations: 'Výhrady',
  noReservations: 'Bez výhrad.',
  /** Pole, kam se připíše výhrada, kterou má zákazník při podpisu. */
  addReservation: { label: 'Výhrada zákazníka', placeholder: 'Připsat výhradu zákazníka' },
  /** Zavře klávesnici po dopsání výhrady. */
  written: 'Hotovo',
  photos: (count: number) => (count === 1 ? 'K protokolu patří 1 fotka.' : count < 5 ? `K protokolu patří ${count} fotky.` : `K protokolu patří ${count} fotek.`),
  pad: {
    label: 'Podpis zákazníka',
    placeholder: 'Tady se zákazník podepíše prstem',
    empty: 'Zatím bez podpisu',
    signed: 'Podepsáno',
  },
  clear: 'Smazat podpis',
  clearHint: 'Smaže podpis z plochy, zákazník se může podepsat znovu.',
  save: 'Uložit podpis',
  saveHint: 'Uloží podpis k protokolu a dokončí zakázku.',
  /** Proč nejde uložit, dokud na ploše nic není. */
  saveEmptyHint: 'Nejdřív se zákazník podepíše na plochu nad tlačítkem.',
  offline: 'Bez připojení podpis neuložím. Zůstane na ploše, ulož ho, až budeš online.',
  /** Text se změnil po podpisu: podpis z plochy zmizel. */
  changed: 'Text protokolu se změnil. Ať si ho zákazník přečte a podepíše znovu.',
  /** Otázka před odchodem, dokud podpis nebo připsaná výhrada nejsou uložené. */
  unsaved: {
    title: 'Odejít bez uložení?',
    lead: 'Podpis ani připsaná výhrada ještě nejsou uložené. Když odejdeš, zmizí.',
    stay: 'Zůstat',
    leave: 'Odejít',
  },
  /** Hned po uložení podpisu. */
  justSigned: 'Podpis je uložený a zakázka dokončená.',
  /** Protokol podepsaný dřív; `day` je den podpisu („22. 12.“). */
  signedOn: (day: string) => `Zákazník podepsal ${day} a protokol se už nemění.`,
};

/** Popisek otevření protokolu; dokud není jisté, že čeká na podpis (`signed` neznámé), neutrální. */
export const openProtocolLabel = (signed: boolean | null): string => (signed === false ? handoverTexts.open.unsigned : handoverTexts.open.signed);
