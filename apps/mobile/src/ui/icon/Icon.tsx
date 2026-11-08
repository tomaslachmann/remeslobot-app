import { View } from 'react-native';
import { textColorStyle, type TextColor } from '@/ui/theme';
import { icons, type IconName } from './icons';

type Props = { name: IconName; size: number; tint: TextColor };

/**
 * Ikona z registru `icons` v řezu z návrhu. Je jen ozdoba vedle textu nebo uvnitř prvku
 * s vlastním popiskem, proto ji čtečka na iOS i Androidu přeskočí. Barva je barva textu.
 */
export function Icon({ name, size, tint }: Props) {
  const { glyph: Glyph, weight } = icons[name];

  return (
    <View accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
      <Glyph {...textColorStyle(tint)} size={size} weight={weight} />
    </View>
  );
}
