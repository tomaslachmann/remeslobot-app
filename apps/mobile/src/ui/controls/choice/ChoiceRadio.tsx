import { Pressable, Text, type StyleProp, type TextStyle, type ViewStyle } from 'react-native';
import { textColorStyle } from '@/ui/theme';
import { frameStyle, type FramePadding } from '@/ui/controls/frame/frameStyle';
import { choiceAccessibilityState, type ChoiceLook } from './choiceLooks';
import { CHROME_MAX_FONT_SCALE } from '@/ui/accessibility/useLargeText';

type Props = {
  label: string;
  selected: boolean;
  /** Vzhled zapnuté a vypnuté volby (segment `choiceLooks`, filtr `filterLooks`). */
  looks: { readonly selected: ChoiceLook; readonly unselected: ChoiceLook };
  /** Odsazení textu od okraje volby; okraj vypnuté volby v něm započte `frameStyle`. */
  padding: FramePadding;
  /** Rozměr a zarovnání volby podle skupiny (segment dělí šířku, filtr má šířku podle textu). */
  style: StyleProp<ViewStyle>;
  labelStyle: StyleProp<TextStyle>;
  /** Přesah dotyku, když je volba nižší než 44. */
  hitSlop?: number;
  disabled?: boolean;
  onPress: () => void;
};

/**
 * Jedna volba ze skupiny přepínačů (segment, filtr): rám a text podle stavu, pro čtečku
 * přepínač (`radio`) se stavem zvolení. Skupinu (`radiogroup`) a rozložení dává volající.
 */
export function ChoiceRadio({ label, selected, looks, padding, style, labelStyle, hitSlop, disabled = false, onPress }: Props) {
  const look = selected ? looks.selected : looks.unselected;

  return (
    <Pressable
      accessibilityRole="radio"
      accessibilityLabel={label}
      accessibilityState={choiceAccessibilityState(selected, disabled)}
      hitSlop={hitSlop}
      onPress={onPress}
      disabled={disabled}
      style={[style, frameStyle(look, padding)]}
    >
      <Text maxFontSizeMultiplier={CHROME_MAX_FONT_SCALE} style={[labelStyle, textColorStyle(look.label)]}>{label}</Text>
    </Pressable>
  );
}
