import type { ComponentType } from 'react';
import type { ViewStyle } from 'react-native';

/**
 * Druh widgetu: rám (podklad, okraj, zaoblení, stín) a obsah, který druh skládá ze vstupu.
 * `Content` je vstup obsahu (řádky, součet, text); druh nezná druhy dokladů. Zaoblení zvlášť,
 * aby záře při příchodu měla stejný tvar jako rám.
 */
export type WidgetKind<Content extends object> = {
  readonly frame: ViewStyle;
  readonly radius: number;
  readonly Body: ComponentType<Content>;
};
