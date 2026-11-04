import type { ComponentType } from 'react';
import { priceItemKinds, type PriceListItemRowProps } from './priceItemKinds';

/**
 * Položka ceníku (návrh „Ceník a pravidlo“ a obrazovka 11f, `CONTEXT.md` Položka ceníku).
 * Podobu (s cenou, nebo bez ní) bere z registru `priceItemKinds`, sama se podle ní nevětví.
 */
export function PriceListItemRow(props: PriceListItemRowProps) {
  const Kind = priceItemKinds[props.state] as ComponentType<PriceListItemRowProps>;

  return <Kind {...props} />;
}
