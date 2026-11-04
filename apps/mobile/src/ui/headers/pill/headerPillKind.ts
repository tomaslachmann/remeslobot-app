import type { ReactElement } from 'react';
import type { FillColor } from '../../theme';

/**
 * Druh pilulky v hlavičce: značka před textem (ikona, nebo koule Báry), odsazení zleva
 * a zprava a podklad v klidu a při stisku.
 */
export type HeaderPillKind = {
  readonly mark: ReactElement;
  readonly paddingStart: number;
  readonly paddingEnd: number;
  readonly background: FillColor;
  readonly pressedBackground: FillColor;
};
