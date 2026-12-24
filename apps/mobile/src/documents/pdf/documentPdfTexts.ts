/**
 * Texty otevření PDF dokladu (#1508). „PDF se ještě připravuje“ je z tabulky chování ticketu, ostatní
 * znění jsou volby agenta, ke kontrole zakladatelem.
 */
export const documentPdfTexts = {
  open: 'Otevřít PDF',
  openHint: 'Stáhne PDF a otevře ho v telefonu, odtud jde sdílet.',
  /** 404 u vystaveného dokladu: PDF se renderuje na pozadí po vystavení (#1453). Není to chyba. */
  preparing: 'PDF se ještě připravuje. Zkus to za chvilku.',
  offline: 'Bez připojení PDF nestáhnu. Zkus to, až budeš online.',
  /** Telefon soubor stáhl, ale náhled ani sdílení se neotevřely. */
  viewerFailed: 'PDF se v telefonu nepodařilo otevřít. Zkus to znovu.',
};

/** Totéž pro Word dokumentu (#2287). Ťuknutí si o něj řekne a počká; `preparing` je odpověď, když to nestihne. */
export const paperWordTexts: typeof documentPdfTexts = {
  open: 'Stáhnout jako Word',
  openHint: 'Stáhne dokument jako Word a otevře ho v telefonu, odtud jde sdílet.',
  preparing: 'Word připravuji. Zkus to za chvilku.',
  offline: 'Bez připojení Word nestáhnu. Zkus to, až budeš online.',
  viewerFailed: 'Word se v telefonu nepodařilo otevřít. Zkus to znovu.',
};

/** Co slyší čtečka, dokud aplikace na vyžádaný Word čeká. */
export const paperWordWaiting = 'Word připravuji';
