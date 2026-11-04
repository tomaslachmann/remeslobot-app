import type { ComponentType } from 'react';
import { stepLogKinds, type StepLogRowProps } from './stepLogKinds';

/**
 * Řádek deníku (návrh „Řádek deníku“ a obrazovka 11h, `CONTEXT.md` Deník): čas, krok, odkud
 * je a ikona. Podobu (udělaný, nebo zahozený krok) bere z registru `stepLogKinds`, sám se
 * podle ní nevětví.
 */
export function StepLogRow(props: StepLogRowProps) {
  const Kind = stepLogKinds[props.state] as ComponentType<StepLogRowProps>;

  return <Kind {...props} />;
}
