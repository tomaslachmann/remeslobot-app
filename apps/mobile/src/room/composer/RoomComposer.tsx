import { StyleSheet, Text, TextInput, View } from 'react-native';
import { askFieldLooks } from '@/ui/bar/field/askFieldLooks';
import { hasText } from '@/ui/bar/field/hasText';
import { frameStyle } from '@/ui/controls/frame/frameStyle';
import { IconButton } from '@/ui/controls/iconButton/IconButton';
import { InfoStrip } from '@/ui/status/strip/InfoStrip';
import { barSizes, colors, placeholderColorProps, spacing, typography } from '@/ui/theme';
import type { Room } from '@/room/history/roomSource';
import { roomTexts } from '@/room/roomTexts';
import { ChannelPicker } from './channel/ChannelPicker';
import { channelHint } from './channel/writableChannels';
import type { ComposerState } from './useRoomComposer';
import { CHROME_MAX_FONT_SCALE } from '@/ui/accessibility/useLargeText';

type Props = {
  room: Room;
  composer: ComposerState;
  /** Otevřeno k psaní („Napíšu sám“ z karty, #184): pole má hned kurzor a klávesnici. */
  writing?: boolean;
};

const texts = roomTexts.composer;
const look = askFieldLooks.typing;

/**
 * Psaní zákazníkovi pod historií (17b „Píšu sám“): pole, čip kanálu, šipka Odeslat a věta, kudy
 * a jak zpráva odejde. Když není kudy psát, řekne proč a pole neukáže (rozhodnutí manažera k #180).
 * Po „Napíšu sám“ z karty v rozhovoru má pole hned kurzor (`writing`).
 * TODO(#184): nad polem přepínač Píšu sám / Diktuju Báře (#181, čeká na #282).
 */
export function RoomComposer({ room, composer, writing = false }: Props) {
  const { text, signOff, offered, channel, sending, canSend, failure, changeText, chooseChannel, send } = composer;

  return (
    <View style={styles.composer}>
      {failure ? <InfoStrip kind="warning" message={failure} /> : null}
      {offered.length === 0 ? (
        <>
          <InfoStrip kind="info" message={texts.unreachable(room.person?.name_forms?.dative ?? null)} />
          {/* Vrácený text se bez pole nesmí ztratit: je vidět a jde zkopírovat. */}
          {hasText(text) ? <Text maxFontSizeMultiplier={CHROME_MAX_FONT_SCALE} selectable style={styles.returned}>{text}</Text> : null}
        </>
      ) : (
        <>
          <View style={styles.row}>
            <View style={[styles.field, frameStyle(look, fieldPadding)]}>
              <View style={styles.input}>
                {/* Výšku dává neviditelná kopie textu, viz `inputMaxHeight`; mezera drží prázdný a poslední odřádkovaný řádek. */}
                <Text maxFontSizeMultiplier={CHROME_MAX_FONT_SCALE} accessibilityElementsHidden importantForAccessibility="no-hide-descendants" style={[styles.inputText, look.font, styles.sizer]}>
                  {`${text} `}
                </Text>
                <TextInput
                  maxFontSizeMultiplier={CHROME_MAX_FONT_SCALE}
                  accessibilityLabel={texts.placeholder}
                  multiline
                  autoFocus={writing}
                  textAlignVertical="top"
                  placeholder={texts.placeholder}
                  {...placeholderColorProps(look.placeholder)}
                  value={text}
                  onChangeText={changeText}
                  selectionColor={colors.line.strong}
                  cursorColor={colors.line.strong}
                  style={[StyleSheet.absoluteFill, styles.inputText, look.font, styles.inputColor]}
                />
              </View>
              <ChannelPicker offered={offered} selected={channel} onChoose={chooseChannel} disabled={sending} />
            </View>
            <IconButton kind="send" onPress={send} disabled={!canSend} />
          </View>
          {signOff === null ? null : (
            <Text maxFontSizeMultiplier={CHROME_MAX_FONT_SCALE} accessible accessibilityLabel={texts.signOffLabel(signOff)} style={styles.signOff}>{signOff}</Text>
          )}
          <Text maxFontSizeMultiplier={CHROME_MAX_FONT_SCALE} style={styles.hint}>{channel === null ? texts.chooseHint : channelHint(channel)}</Text>
        </>
      )}
    </View>
  );
}

/**
 * Dlouhá zpráva se v poli posouvá, ať nezakryje historii. Výšku samotný `TextInput` po změně
 * textu z kódu netrefí: React Native 0.88 ho změří podle stavu z minulé změny a stav obnoví až
 * po měření (`BaseTextInputShadowNode::layout`), iOS pak ani nepošle `onContentSizeChange`.
 * Pole po odeslání zůstalo vysoké a vrácený text oříznutý, proto výšku určuje `Text` se stejným
 * obsahem a `TextInput` ji jen vyplní.
 */
const inputMaxHeight = typography.calloutStrong.lineHeight * 6;
const fieldPadding = { start: barSizes.keyboardPaddingStart, end: spacing.s };

const styles = StyleSheet.create({
  composer: { paddingTop: spacing.s, paddingBottom: spacing.xs, paddingHorizontal: spacing.l, gap: spacing.s, backgroundColor: colors.fill.paper, borderTopWidth: 1, borderTopColor: colors.line.control },
  row: { flexDirection: 'row', alignItems: 'flex-end', gap: barSizes.gap },
  field: { flex: 1, minWidth: 0, minHeight: barSizes.height, borderRadius: barSizes.height / 2, flexDirection: 'row', alignItems: 'center', gap: spacing.s },
  input: { flex: 1, minWidth: 0, maxHeight: inputMaxHeight, overflow: 'hidden' },
  inputText: { paddingVertical: spacing.sm, paddingHorizontal: 0 },
  inputColor: { color: colors.text.ink },
  sizer: { opacity: 0 },
  returned: { ...typography.callout, color: colors.text.ink },
  signOff: { ...typography.callout, color: colors.text.inkSoft, paddingHorizontal: spacing.xs },
  hint: { ...typography.footnote, color: colors.text.inkSoft, paddingHorizontal: spacing.xs },
});
