import { StyleSheet, Text, View } from 'react-native';
import { useAnnouncement } from '@/ui/accessibility/useAnnouncement';
import { Button } from '@/ui/controls/button/Button';
import { colors, spacing, textColorStyle, typography } from '@/ui/theme';
import { pdfFile, type DocumentFile } from './documentFile';
import type { DocumentPdfNotice } from './useOpenDocumentPdf';

type Props = { onOpen: () => void; busy: boolean; notice: DocumentPdfNotice | null; title?: string | null; titleHidden?: boolean; file?: DocumentFile; waiting?: string | null };

/**
 * Tlačítko „Otevřít PDF“ a věta pod ním (#1508). Během stahování tlačítko pracuje a druhé ťuknutí
 * nic nepošle. „Připravuje se“ je obyčejná věta, chyba má barvu chyby; obě čtečka přečte, jakmile se
 * objeví, a stojí pod tlačítkem, takže je čte ve stejném pořadí jako oko. `title` (druh a číslo dokladu) stojí nad
 * tlačítkem a čtečka ho slyší i v popisku tlačítka („Otevřít PDF, Faktura 2026000018“), ať dvě tlačítka pod sebou rozliší.
 * `titleHidden`: co to je, už říká řádek nad tlačítkem, `title` zůstane jen v popisku pro čtečku. `file`: jiný formát
 * než PDF má vlastní texty (Word dokumentu, #2287). `waiting`: dokud se na soubor čeká, čtečka to slyší místo popisku.
 */
export function DocumentPdfAction({ onOpen, busy, notice, title = null, titleHidden = false, file: { texts } = pdfFile, waiting = null }: Props) {
  useAnnouncement(waiting ?? notice?.text);
  const spoken = waiting ?? texts.open;

  return (
    <View style={styles.action}>
      {title === null || titleHidden ? null : (
        <Text style={styles.title} importantForAccessibility="no-hide-descendants" accessibilityElementsHidden>
          {title}
        </Text>
      )}
      <Button
        label={texts.open}
        accessibilityLabel={title === null ? spoken : `${spoken}, ${title}`}
        icon="receipt"
        variant="secondary"
        busy={busy}
        accessibilityHint={texts.openHint}
        onPress={onOpen}
      />
      {notice ? <Text style={notice.kind === 'failed' ? styles.failed : styles.preparing}>{notice.text}</Text> : null}
    </View>
  );
}

const styles = StyleSheet.create({
  action: { gap: spacing.s },
  title: { ...typography.callout, ...textColorStyle(colors.text.ink) },
  preparing: { ...typography.callout, ...textColorStyle(colors.text.inkSoft) },
  failed: { ...typography.callout, ...textColorStyle(colors.status.irreversible.foreground) },
});
