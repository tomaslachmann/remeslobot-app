import { useRef, useState } from 'react';
import { StyleSheet, Text, View, type GestureResponderEvent, type LayoutChangeEvent } from 'react-native';
import Svg, { Path } from 'react-native-svg';
import { colors, radii, spacing, textColorStyle, typography } from '@/ui/theme';
import { hasInk, strokePath, STROKE_WIDTH, type Signature, type Stroke, type StrokePoint } from './strokes';

type Props = {
  /** Co je na ploše; drží volající, plocha jen kreslí. */
  signature: Signature;
  /** Po každém dokončeném tahu: podpis s novým tahem a s rozměrem plochy. */
  onChange: (signature: Signature) => void;
  /** Plocha tahy nebere (běží ukládání); rozdělaný tah zahodí. */
  disabled?: boolean;
  /** Věta uprostřed prázdné plochy, kam se podepsat. */
  placeholder: string;
  /** Co plocha je, pro čtečku („Podpis zákazníka“). */
  accessibilityLabel: string;
  /** Co o ploše řekne čtečka podle toho, jestli na ní něco je. */
  valueText: { empty: string; signed: string };
};

export const SIGNATURE_PAD_HEIGHT = 180;

/** Větu na ploše nezvětšujeme nad tento násobek systémového písma: plocha má pevnou výšku a delší věta by se uřízla. */
const PLACEHOLDER_MAX_FONT_SCALE = 1.6;

const clamp = (value: number, max: number) => Math.min(Math.max(value, 0), max);

/**
 * Plocha pro podpis prstem. Tah začne dotykem a skončí zvednutím prstu; hotový tah předá volajícímu, který
 * podpis drží a může ho smazat. Plocha si dotyk nenechá vzít (posouvání stránky pod prstem by tah přerušilo),
 * proto patří mimo posuvný obsah. Čtečka ji přečte jako jeden prvek s tím, jestli je podepsaná.
 */
export function SignaturePad({ signature, onChange, disabled = false, placeholder, accessibilityLabel, valueText }: Props) {
  const [size, setSize] = useState({ width: 0, height: 0 });
  const [drawing, setDrawing] = useState<Stroke | null>(null);
  // Tah se sbírá mimo stav: dva pohyby mezi dvěma vykresleními nesmí přijít o bod.
  const points = useRef<StrokePoint[]>([]);

  const pointOf = ({ nativeEvent }: GestureResponderEvent): StrokePoint => ({ x: clamp(nativeEvent.locationX, size.width), y: clamp(nativeEvent.locationY, size.height) });
  const extend = (event: GestureResponderEvent) => {
    points.current.push(pointOf(event));
    setDrawing([...points.current]);
  };
  const begin = (event: GestureResponderEvent) => {
    points.current = [];
    extend(event);
  };
  const finish = () => {
    const stroke = points.current;
    points.current = [];
    setDrawing(null);
    // Tah začatý před vypnutím plochy se po zvednutí prstu zahodí: podpis, který se právě ukládá, už se nemění.
    if (stroke.length > 0 && !disabled) onChange({ ...size, strokes: [...signature.strokes, stroke] });
  };
  const measure = ({ nativeEvent }: LayoutChangeEvent) => setSize({ width: nativeEvent.layout.width, height: nativeEvent.layout.height });
  const strokes = drawing === null ? signature.strokes : [...signature.strokes, drawing];

  return (
    <View
      accessible
      accessibilityLabel={accessibilityLabel}
      accessibilityValue={{ text: hasInk(signature) ? valueText.signed : valueText.empty }}
      accessibilityState={{ disabled }}
      onLayout={measure}
      onStartShouldSetResponder={() => !disabled}
      onMoveShouldSetResponder={() => !disabled}
      onResponderTerminationRequest={() => false}
      onResponderGrant={begin}
      onResponderMove={extend}
      onResponderRelease={finish}
      onResponderTerminate={finish}
      style={[styles.pad, disabled && styles.disabled]}
    >
      {strokes.length === 0 ? (
        <View pointerEvents="none">
          <Text maxFontSizeMultiplier={PLACEHOLDER_MAX_FONT_SCALE} style={styles.placeholder}>{placeholder}</Text>
        </View>
      ) : null}
      <View style={StyleSheet.absoluteFill} pointerEvents="none">
        <Svg width={size.width} height={size.height}>
          {strokes.map((stroke, index) => (
            <Path key={index} d={strokePath(stroke)} stroke={colors.text.ink} strokeWidth={STROKE_WIDTH} strokeLinecap="round" strokeLinejoin="round" fill="none" />
          ))}
        </Svg>
      </View>
    </View>
  );
}

const styles = StyleSheet.create({
  pad: {
    height: SIGNATURE_PAD_HEIGHT,
    borderRadius: radii.tile,
    borderWidth: 1,
    borderColor: colors.line.control,
    backgroundColor: colors.fill.paper,
    alignItems: 'center',
    justifyContent: 'center',
    padding: spacing.l,
    overflow: 'hidden',
  },
  disabled: { backgroundColor: colors.fill.surfaceSoft },
  placeholder: { ...typography.callout, ...textColorStyle(colors.text.gray), textAlign: 'center' },
});
