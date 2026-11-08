/** Co se ukáže před textem řádku a co z toho přečte čtečka. */
export type LineMark = { readonly shown: string; readonly heardPrefix: string };

/**
 * Druh řádku podle značky na jeho začátku. `pattern` má dvě skupiny: značku a text za ní.
 * Řádek, který žádný druh nepozná, je obyčejný text. Rozpoznává se tvar Markdownu, ne jazyk.
 */
export type LineKind = { readonly pattern: RegExp; readonly mark: (written: string) => LineMark };
