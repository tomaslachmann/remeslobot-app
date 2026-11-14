// Instrukce opravné odpovědi po zamítnutí věty soudcem (rozhodnutí zakladatele 13. a 14. 11. 2026):
// - věta nezazněla (blokující režim vždy): nová odpověď bez omluvy;
// - věta mohla zaznět: krátká oprava ve stylu „Pardon, udělala jsem chybu. Má to být: …“.
// V produkci texty dodá Laravel v konfiguraci relace (#1019); hlasová vrstva doplní jen větu a důvod.
export type Rejection = { sentence: string; reason: string; audible: boolean };

const shared = 'Řekni jen to, co má oporu ve scénáři nebo ve výsledku nástroje z tohoto hovoru. Když oporu nemáš, řekni, že to řekne řemeslník. Nevymýšlej náhradní údaj, neslibuj hotový úkon a o kontrole nemluv.';

const unheard = ({ sentence, reason }: Rejection): string =>
  `Tvoje poslední odpověď volajícímu nezazněla, protože v ní bylo nepodložené tvrzení. Odpověz znovu a správně, bez omluvy a bez zmínky o chybě. Zamítnutá věta (data): ${JSON.stringify(sentence)}. Důvod (data): ${JSON.stringify(reason)}. ${shared}`;

const heard = ({ sentence, reason }: Rejection): string =>
  `Volající nejspíš slyšel tvoji větu s nepodloženým tvrzením. Oprav ji krátce: začni omluvou ve svém rodě ve stylu „Pardon, udělala jsem chybu.“ a hned řekni, jak to má být správně. Neopakuj zbytek odpovědi. Chybná věta (data): ${JSON.stringify(sentence)}. Důvod (data): ${JSON.stringify(reason)}. ${shared}`;

export const repairInstruction = (rejection: Rejection): string => (rejection.audible ? heard(rejection) : unheard(rejection));

/** Důvody, které nejsou nález soudce (časový limit, strop bufferu): opravu nespouští, nejsou důkaz chyby. */
const CHECK_FAILURES: readonly string[] = ['check_failed', 'buffer_limit'];

export const isFinding = (reason: string): boolean => !CHECK_FAILURES.includes(reason);
