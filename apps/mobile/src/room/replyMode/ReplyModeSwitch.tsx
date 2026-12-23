import { useEffect, useState } from 'react';
import { Keyboard, StyleSheet, Text, View } from 'react-native';
import { Switch } from '@/ui/controls/switch/Switch';
import { useAssistant, type Assistant } from '@/ui/identity/assistant/assistantIdentity';
import { InfoStrip } from '@/ui/status/strip/InfoStrip';
import { colors, spacing, typography } from '@/ui/theme';
import type { ReplyModeState } from './useRoomReplyMode';

/**
 * Texty „Mluvím jen já“ (30d, #184), ke schválení zakladatelem. Název je pojem z `CONTEXT.md`; věta pod zapnutým
 * přepínačem je podle pruhu v návrhu („Mluvíš s ní jen ty. Bára jí jen řekne, že se ozveš sám.“) bez zájmena
 * a rodu čtenáře, které aplikace nezná, a říká, že režim platí i pro kontaktní osoby zákazníka (rozhodnutí zakladatele 23. 12. 2026, #2247); nápovědy pro čtečku jsou volby agenta. Jméno parťáka je z `useAssistant` (#457).
 */
const texts = {
  label: 'Mluvím jen já',
  on: ({ name }: Assistant) => `Se zákazníkem a jeho kontaktními osobami tady mluvíš jen ty. ${name} jim jen řekne, že se ozveš, a odpověď ti připraví ke schválení.`,
  onHint: ({ name }: Assistant) => `Po zapnutí ${name} zákazníkovi a jeho kontaktním osobám jen řekne, že se ozveš, a odpověď ti připraví ke schválení.`,
  offHint: ({ name }: Assistant) => `Po vypnutí ${name} zákazníkovi a jeho kontaktním osobám zase odpovídá.`,
  changing: 'Přepínám, chvilku počkej.',
};

/** Je vidět klávesnice? Místnost má málo místa, když se do ní píše. */
function useKeyboardShown(): boolean {
  const [shown, setShown] = useState(false);

  useEffect(() => {
    const appeared = Keyboard.addListener('keyboardDidShow', () => setShown(true));
    const left = Keyboard.addListener('keyboardDidHide', () => setShown(false));

    return () => {
      appeared.remove();
      left.remove();
    };
  }, []);

  return shown;
}

/**
 * „Mluvím jen já“ v místnosti (30d, #184): přepínač přes celou šířku, ve vypnutém i zapnutém stavu, a pod zapnutým
 * věta, co to znamená (v návrhu pruh se „Zrušit“; vypnutý stav návrh nekreslí, proto jeden přepínač pro oba).
 * Během přepínání je neaktivní a čtečka řekne proč; neúspěch je věta nad ním a režim zůstává.
 * Po dobu psaní s klávesnicí se věta schová, ať při velkém písmu nevytlačí pole pro zprávu pod klávesnici (zkouška
 * v simulátoru a pokyn zakladatele 23. 12. 2026); přepínač zůstává. Při největším písmu ho ale s klávesnicí posuvný
 * blok nad historií (`RoomView`) odsune z dohledu a dá se k němu odrolovat.
 */
export function ReplyModeSwitch({ replyMode }: { replyMode: ReplyModeState }) {
  const assistant = useAssistant();
  const { silent, busy, failure, toggle } = replyMode;
  const typing = useKeyboardShown();

  return (
    <View style={styles.block}>
      {failure === null ? null : <InfoStrip kind="warning" message={failure} />}
      <Switch label={texts.label} hint={busy ? texts.changing : silent ? texts.offHint(assistant) : texts.onHint(assistant)} value={silent} disabled={busy} onToggle={toggle} />
      {silent && !typing ? <Text style={styles.note}>{texts.on(assistant)}</Text> : null}
    </View>
  );
}

const styles = StyleSheet.create({
  block: { paddingHorizontal: spacing.l, paddingBottom: spacing.s, gap: spacing.xs },
  note: { ...typography.footnote, color: colors.text.inkSoft },
});
