import type { ComponentType } from 'react';
import type { ViewStyle } from 'react-native';

/**
 * Druh widgetu: rám (podklad, okraj, stín), zaoblení a obsah, který druh skládá ze vstupu.
 * `Content` je vstup obsahu (řádky, součet, text); druh nezná druhy dokladů. Zaoblení je jen
 * v `radius`: doplní ho rám i záře při příchodu, takže mají vždy stejný tvar.
 */
export type WidgetKind<Content extends object> = {
  readonly frame: ViewStyle;
  readonly radius: number;
  readonly Body: ComponentType<Content>;
};
