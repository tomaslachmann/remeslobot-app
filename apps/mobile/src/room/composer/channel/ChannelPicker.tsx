import { useState } from 'react';
import { Pressable, StyleSheet, Text, View } from 'react-native';
import { touchSlop } from '@/ui/controls/button/buttonShapes';
import { ChoiceRadio } from '@/ui/controls/choice/ChoiceRadio';
import { choiceLooks } from '@/ui/controls/choice/choiceLooks';
import { channelKinds } from '@/ui/conversation/channel/channelKinds';
import { Icon } from '@/ui/icon/Icon';
import { BottomSheet } from '@/ui/sheet/BottomSheet';
import { choiceSizes, colors, controlSizes, opacity, radii, spacing, typography } from '@/ui/theme';
import { roomTexts } from '@/room/roomTexts';
import type { WritableChannel } from './writableChannels';
import { CHROME_MAX_FONT_SCALE } from '@/ui/accessibility/useLargeText';

type Props = {
  offered: readonly WritableChannel[];
  selected: WritableChannel | null;
  onChoose: (channel: WritableChannel) => void;
  disabled: boolean;
};

const texts = roomTexts.composer;

/**
 * Čip kanálu v poli (17b): ukáže zvolený kanál a ťuknutím otevře nabídku místnosti. Jediný
 * předvybraný kanál není co přepínat, proto je to jen popisek. Nic nezvoleného se nepředvybírá.
 */
export function ChannelPicker({ offered, selected, onChoose, disabled }: Props) {
  const [open, setOpen] = useState(false);
  const kind = selected === null ? null : channelKinds[selected];
  const content = (
    <>
      {kind?.icon ? <Icon name={kind.icon} size={iconSize} tint={colors.text.ink} /> : null}
      <Text maxFontSizeMultiplier={CHROME_MAX_FONT_SCALE} style={styles.label}>{kind?.label ?? texts.chooseChannel}</Text>
    </>
  );

  if (offered.length === 1 && selected !== null) return <View style={styles.chip}>{content}</View>;

  return (
    <>
      <Pressable
        accessibilityRole="button"
        accessibilityLabel={kind ? texts.channel(kind.label) : texts.chooseChannel}
        accessibilityState={{ disabled }}
        disabled={disabled}
        hitSlop={touchSlop(chip.height)}
        onPress={() => setOpen(true)}
        style={[styles.chip, disabled && styles.disabled]}
      >
        {content}
        <Icon name="caretDown" size={iconSize} tint={colors.text.ink} />
      </Pressable>
      <BottomSheet visible={open} title={texts.channelsTitle} onClose={() => setOpen(false)}>
        <View accessibilityRole="radiogroup" accessibilityLabel={texts.channelsTitle} style={styles.options}>
          {offered.map((channel) => (
            <ChoiceRadio
              key={channel}
              label={channelKinds[channel].label}
              selected={channel === selected}
              looks={choiceLooks}
              padding={optionPadding}
              style={styles.option}
              labelStyle={styles.label}
              onPress={() => {
                onChoose(channel);
                setOpen(false);
              }}
            />
          ))}
        </View>
      </BottomSheet>
    </>
  );
}

const chip = controlSizes.S;
const iconSize = 13;
const optionPadding = { horizontal: spacing.m };

const styles = StyleSheet.create({
  // Při velkém písmu se čip zalomí a pole nestlačí.
  chip: { flexShrink: 1, maxWidth: '50%', minHeight: chip.height, borderRadius: radii.pill, paddingHorizontal: spacing.sm, backgroundColor: colors.fill.surface, flexDirection: 'row', alignItems: 'center', gap: spacing.xs },
  label: { ...typography.choice, flexShrink: 1 },
  disabled: { opacity: opacity.disabled },
  options: { gap: spacing.s },
  option: { minHeight: choiceSizes.segmentHeight, borderRadius: radii.pill, alignItems: 'center', justifyContent: 'center' },
});
