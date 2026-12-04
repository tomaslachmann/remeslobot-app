import { amountTrailing } from './amount/amountTrailing';
import { badgeTrailing } from './badge/badgeTrailing';
import { chevronTrailing } from './chevron/chevronTrailing';
import { externalTrailing } from './external/externalTrailing';
import { priceTrailing } from './price/priceTrailing';
import type { TrailingKind } from './trailingKind';
import { valueTrailing } from './value/valueTrailing';

/**
 * Registr obsahu vpravo v řádku seznamu (návrh „Řádek seznamu a dlaždice“: hodnota, odznak
 * nebo šipka; v dokladech částka se stavem, v kartě widgetu částka položky). Nový druh = nový modul a záznam tady; řádek se
 * podle druhu nevětví.
 */
const kinds = {
  value: valueTrailing,
  badge: badgeTrailing,
  amount: amountTrailing,
  price: priceTrailing,
  chevron: chevronTrailing,
  external: externalTrailing,
} as const;

type KindName = keyof typeof kinds;

type InputOf<Kind extends KindName> = (typeof kinds)[Kind] extends TrailingKind<infer Input> ? Input : never;

/** Obsah vpravo v řádku: druh a jeho údaje (`{ kind: 'value', text: 'za 2 dny' }`). */
export type RowTrailing = { [Kind in KindName]: { readonly kind: Kind } & InputOf<Kind> }[KindName];

const kindOf = (trailing: RowTrailing) => kinds[trailing.kind] as TrailingKind<RowTrailing>;

/** Co obsah vpravo ukáže. */
export const renderTrailing = (trailing: RowTrailing) => kindOf(trailing).render(trailing);

/** Co z obsahu vpravo přečte čtečka (`null` = nic). */
export const spokenTrailing = (trailing: RowTrailing) => kindOf(trailing).spoken(trailing);
