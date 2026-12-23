/**
 * Texty smazání účtu (#1628). Znění karet a odmítnutí píše server (#323); tady je jen to, co je kolem nich.
 * `preparing` je věta serveru o čekání na export, schválená 23. 12. 2026. Ostatní texty schválil zakladatel 23. 12. 2026.
 */
export const deletionTexts = {
  action: 'Smazat účet',
  exportTitle: 'Stáhnout si předtím data?',
  exportLead: 'Faktury si musíš podle zákona uchovat sám, i když účet smažeš. Stáhni si předtím data.',
  withExport: 'Připravit data a pokračovat',
  withoutExport: 'Pokračovat bez stažení',
  cancel: 'Zrušit',
  preparing: 'Účet se zatím nemaže, data ke stažení se ještě připravují. Až půjdou stáhnout, zeptám se znovu. Kdyby se to nepovedlo, dám ti vědět.',
  close: 'Zavřít',
  /** Pruh v ochranné lhůtě; `date` je den smazání („22. ledna“). */
  pending: (date: string) => `Účet se smaže dne ${date}.`,
  restore: 'Obnovit účet',
} as const;
