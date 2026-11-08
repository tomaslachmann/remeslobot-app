import type { TextStyle, ViewStyle } from 'react-native';
import { bubbleSizes, controlSizes, minimumTouchTarget, radii, shadows, typography, type ControlSize } from '@/ui/theme';
import type { FramePadding } from '@/ui/controls/frame/frameStyle';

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
 * Písmo odkazu podle velikosti: L a M 15 s výškou dotyku 44 (návrh „Link“), S 12 jako „Vrátit“
 * ve stopě widgetu; menší odkaz dorovná cíl dotyku 44 přesahem, ať nenafoukne řádek.
 */
const linkForms = {
  L: { label: typography.calloutStrong, height: minimumTouchTarget },
  M: { label: typography.calloutStrong, height: minimumTouchTarget },
  S: { label: typography.caption, height: typography.caption.lineHeight },
} as const;

/**
 * Registr tvarů tlačítka. Pilulka má výšku podle velikosti L 52 / M 44 / S 36 a šířku podle
 * obsahu; přes celou šířku ji roztáhne jen rozvržení obrazovky (akce dole). Odkaz je podtržený
 * text a stojí uprostřed (návrh „Link“). Odpověď je bílá bublina se stínem a ocáskem vpravo
 * dole jako tvoje zprávy, vysoká aspoň 48, velikost na ni nemá vliv (návrh 7e „Odpověď“).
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
  link: (size) => {
    const { label, height } = linkForms[size];

    return {
      frame: { minHeight: height, alignSelf: 'center' },
      padding: {},
      label: { ...label, textDecorationLine: 'underline' },
      iconSize: controlSizes.M.iconSize,
      hitSlop: touchSlop(height),
    };
  },
  reply: () => ({
    frame: {
      minHeight: bubbleSizes.reply.minHeight,
      borderRadius: radii.card,
      borderBottomRightRadius: radii.bubbleTail,
      boxShadow: [shadows.reply],
    },
    padding: { horizontal: bubbleSizes.reply.paddingHorizontal },
    label: typography.calloutStrong,
    iconSize: bubbleSizes.reply.iconSize,
    hitSlop: 0,
  }),
} as const satisfies Record<string, ButtonShape>;

export type ButtonShapeName = keyof typeof buttonShapes;
