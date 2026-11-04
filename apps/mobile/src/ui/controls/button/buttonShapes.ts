import type { TextStyle, ViewStyle } from 'react-native';
import { controlSizes, minimumTouchTarget, radii, typography, type ControlSize } from '../../theme';
import type { FramePadding } from '../frame/frameStyle';

/**
 * Rozměry tlačítka ve velikosti: rám, odsazení obsahu (okraj v něm započte `frameStyle`),
 * písmo popisku, ikona a přesah dotyku.
 */
export type ButtonForm = {
  readonly frame: ViewStyle;
  readonly padding: FramePadding;
  readonly label: TextStyle;
  readonly iconSize: number;
  readonly hitSlop: number;
};

type ButtonShape = (size: ControlSize) => ButtonForm;

/** Přesah dotyku nahoru a dolů, aby měl i menší prvek cíl aspoň 44 b. */
export function touchSlop(height: number): number {
  return Math.max(0, (minimumTouchTarget - height) / 2);
}

/**
 * Registr tvarů tlačítka. Pilulka má výšku podle velikosti L 52 / M 44 / S 36 a šířku podle
 * obsahu; přes celou šířku ji roztáhne jen rozvržení obrazovky (akce dole). Odkaz je podtržený
 * text 15 s výškou dotyku 44 a stojí uprostřed, velikost na něj nemá vliv (návrh „Link“).
 */
export const buttonShapes = {
  pill: (size) => {
    const { height, paddingHorizontal, label, iconSize } = controlSizes[size];

    return {
      frame: { minHeight: height, borderRadius: radii.pill },
      padding: { horizontal: paddingHorizontal },
      label,
      iconSize,
      hitSlop: touchSlop(height),
    };
  },
  link: () => ({
    frame: { minHeight: minimumTouchTarget, alignSelf: 'center' },
    padding: {},
    label: { ...typography.calloutStrong, textDecorationLine: 'underline' },
    iconSize: controlSizes.M.iconSize,
    hitSlop: 0,
  }),
} as const satisfies Record<string, ButtonShape>;

export type ButtonShapeName = keyof typeof buttonShapes;
