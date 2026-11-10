import { StyleSheet, View } from 'react-native';
import { AskBar } from '@/ui/bar/AskBar';
import { SearchingBar } from '@/ui/bar/searching/SearchingBar';
import { InfoStrip } from '@/ui/status/strip/InfoStrip';
import { spacing } from '@/ui/theme';
import type { DrawerQuestion } from './ask/useDrawerQuestion';

const noop = () => undefined;

/** Lišta, která nic nepřijme: pohled bez otázky. */
const resting: DrawerQuestion = { text: '', changeText: noop, send: noop, searching: null, failure: null, disabled: true };

type Props = {
  /** Otázka z `useDrawerQuestion`. Bez ní lišta nic nepřijme. */
  question?: DrawerQuestion | undefined;
};

/**
 * Lišta hledání dole na obrazovkách šuplíku (návrh 10a, 10b, 11, 12a) nad otázkou odkudkoli
 * (obrazovka, Storybook): v šuplíku se nehledá filtrem, otázka jde Báře. Dokud je otázka na cestě,
 * lišta říká, kde Bára hledá. Když se otázku poslat nepovedlo, řekne to nad lištou a otázka zůstane
 * v poli. Bez signálu nic nepřijme; že aplikace není online, říká lišta nad obrazovkami (ADR 0043).
 *
 * TODO(#282): mikrofon začne nahrávat, zatím nedělá nic (stejně jako v rozhovoru).
 * TODO(#68): křížek v poli, kterým se otázka smaže (návrh 11i); čeká na rozhodnutí zakladatele (otázky z #934).
 */
export function DrawerSearchBar({ question = resting }: Props) {
  const { text, changeText, send, searching, failure, disabled } = question;

  if (searching !== null) return <SearchingBar status={searching} />;

  return (
    <View style={styles.bar}>
      {failure === null ? null : <InfoStrip kind="warning" message={failure} />}
      <AskBar kind="search" text={text} disabled={disabled} onChangeText={changeText} onSend={send} onMicrophonePress={noop} onCancelRecording={noop} onLockRecording={noop} />
    </View>
  );
}

const styles = StyleSheet.create({ bar: { gap: spacing.s } });
