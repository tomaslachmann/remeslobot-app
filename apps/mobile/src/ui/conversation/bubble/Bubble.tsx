import { StyleSheet, Text, View } from 'react-native';
import { frameStyle } from '../../controls/frame/frameStyle';
import { spacing, textColorStyle } from '../../theme';
import { bubbleFor, type BubbleAuthor, type BubbleKindName, type BubbleKindStamp } from './bubbleKinds';
import { VoiceNote } from './voice/VoiceNote';
import { voiceNoteForReader, type Voice } from './voice/voiceText';

/**
 * Druh bubliny, co druh potřebuje o mluvčím (zákazník jméno a ID, Bára jméno, ty nic) a co tvar
 * potřebuje od obrazovky (v místnosti čas, případně kanál).
 */
type KindProps = { [Kind in BubbleKindName]: { readonly kind: Kind } & BubbleAuthor<Kind> & BubbleKindStamp<Kind> }[BubbleKindName];

type Props = KindProps & {
  text: string;
  /** Zpráva nadiktovaná hlasem: nad bublinou „hlasem“, s délkou „hlasem · 0:06“. */
  voice?: Voice;
};

/**
 * Bublina zprávy (návrh „Odpovědi a bubliny“, obrazovky místnosti) v druhu z registru
 * `bubbleKinds`: strana s ocáskem, tvar s popiskem a šířkou a barvy podle mluvčího.
 * Čtečka přečte bublinu jako jeden celek i s tím, kdo mluví, a s kanálem a časem
 * („Jana Horáková, SMS, 11:40: Šlo by to i v chodbě?“), ať je jasné, kdo co řekl, i bez barev.
 */
export function Bubble(props: Props) {
  const { text, voice } = props;
  const { side, form, look, signature } = bubbleFor(props.kind, props);
  const details = form.details.map((detail) => detail.label);
  const heard = [signature.speaker.join(', '), ...details, ...(voice ? [voiceNoteForReader(voice)] : [])].join(', ');

  return (
    <View accessible accessibilityLabel={`${heard}: ${text}`} style={[styles.message, form.message, { alignSelf: side.align, alignItems: side.align }]}>
      <form.Label signature={signature} details={form.details} />
      {voice ? <VoiceNote voice={voice} /> : null}
      <View style={[frameStyle(look), form.frame, side.tail]}>
        <Text style={[form.text, textColorStyle(look.text)]}>{text}</Text>
      </View>
    </View>
  );
}

const styles = StyleSheet.create({ message: { gap: spacing.xxs } });
