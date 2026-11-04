import { StyleSheet, Text, View } from 'react-native';
import { frameStyle } from '../../controls/frame/frameStyle';
import { spacing, textColorStyle } from '../../theme';
import { bubbleFor, type BubbleAuthor, type BubbleKindName } from './bubbleKinds';
import { VoiceNote } from './voice/VoiceNote';
import { voiceNoteForReader, type Voice } from './voice/voiceText';

/** Druh bubliny a to, co druh o mluvčím potřebuje (zákazník jméno a ID, Bára jméno, ty nic). */
type KindProps = { [Kind in BubbleKindName]: { readonly kind: Kind } & BubbleAuthor<Kind> }[BubbleKindName];

type Props = KindProps & {
  text: string;
  /** Zpráva nadiktovaná hlasem: nad bublinou „hlasem · 0:06“. */
  voice?: Voice;
};

/**
 * Bublina zprávy (návrh „Odpovědi a bubliny“) v druhu z registru `bubbleKinds`: strana
 * s ocáskem, velikost a barvy podle mluvčího. Čtečka přečte bublinu jako jeden celek i s tím,
 * kdo mluví („Jana Horáková: Šlo by to i v chodbě?“), ať je jasné, kdo co řekl, i bez barev.
 */
export function Bubble(props: Props) {
  const { text, voice } = props;
  const { side, form, look, speaker } = bubbleFor(props.kind, props);
  const how = voice ? `, ${voiceNoteForReader(voice)}` : '';

  return (
    <View accessible accessibilityLabel={`${speaker}${how}: ${text}`} style={[styles.message, { alignItems: side.align }]}>
      {voice ? <VoiceNote voice={voice} /> : null}
      <View style={[frameStyle(look), form.frame, side.tail]}>
        <Text style={[form.text, textColorStyle(look.text)]}>{text}</Text>
      </View>
    </View>
  );
}

const styles = StyleSheet.create({ message: { gap: spacing.xxs } });
