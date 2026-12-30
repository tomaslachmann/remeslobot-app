import type { ComponentRef, Ref } from 'react';
import { Animated, Pressable, StyleSheet, Text, View } from 'react-native';
import { ApprovalButton, type Approval } from '@/ui/controls/button/ApprovalButton';
import { arrivalGlow, colors, outlineWidths, spacing, textColorStyle, typography } from '@/ui/theme';
import { SuggestedReplies, type SuggestedReply } from '@/ui/conversation/suggestedReply/SuggestedReplies';
import { useArrival } from './arrival/useArrival';
import { widgetKinds, type WidgetContent, type WidgetKindName } from './widgetKinds';

/** Druh widgetu a jeho obsah jako vstup (řádky a součet karty, věta tiché varianty, stopa). */
type KindProps = { [Kind in WidgetKindName]: { readonly kind: Kind; readonly content: WidgetContent<Kind> } }[WidgetKindName];

/**
 * Karta, ke které se odpovídá (7j, „ťukni a řekni“): ťuknutí na rám widget připojí k tomu, co řemeslník
 * řekne, druhé ho pustí. Připojený rám je orámovaný. `hint` řekne čtečce, co ťuknutí udělá. Není to
 * připnutí nahoře v rozhovoru (#650, `PinnedCard`).
 */
type Attachment = { readonly attached: boolean; readonly onPress: () => void; readonly hint: string; readonly disabled?: boolean };

type Props = KindProps & {
  /** Widget právě přišel: karta jednou vyjede a zazáří (bez „Omezit pohyb“). */
  arriving?: boolean;
  approval?: Approval;
  /** Věta mezi rámem a tlačítky, která se týká volby („Je noc. …“). */
  choicesNote?: string | undefined;
  /** Odpovědi pod schválením („Ještě ne.“). */
  replies?: { readonly options: readonly SuggestedReply[]; readonly onReply: (reply: SuggestedReply) => void; readonly disabled?: boolean; readonly hint?: string | undefined };
  /** Čtečka může přejít na rám: je pak jeden prvek, který přečte celý. */
  anchor?: Ref<ComponentRef<typeof View>> | undefined;
  /** Rám jde ťuknutím připojit k odpovědi; pro čtečku je pak jedno tlačítko, které přečte celý. */
  attachment?: Attachment | undefined;
};

/**
 * Widget (návrh „Widget“): co Bára podá, v rámu druhu z registru `widgetKinds`, pod ním
 * nanejvýš jedno schválení a odpovědi jako bubliny. Obsah skládá druh ze vstupu, widget nezná
 * druhy dokladů ani se podle druhu nevětví.
 */
export function Widget(props: Props) {
  const { arriving = false, approval, choicesNote, replies, anchor, attachment } = props;
  const arrival = useArrival(arriving);

  return (
    <View style={styles.widget}>
      <Animated.View style={arrival.card}>
        <WidgetGlow kind={props.kind} opacity={arrival.glow.opacity} />
        {attachment ? (
          <Pressable
            ref={anchor}
            accessibilityRole="button"
            accessibilityState={{ selected: attachment.attached, disabled: attachment.disabled === true }}
            accessibilityHint={attachment.hint}
            disabled={attachment.disabled}
            onPress={attachment.onPress}
          >
            <WidgetFrame kind={props.kind} content={props.content} />
            {attachment.attached ? <View pointerEvents="none" style={[StyleSheet.absoluteFill, styles.attached, { borderRadius: widgetKinds[props.kind].radius }]} /> : null}
          </Pressable>
        ) : (
          <View ref={anchor} accessible={anchor !== undefined} collapsable={anchor === undefined}>
            <WidgetFrame kind={props.kind} content={props.content} />
          </View>
        )}
      </Animated.View>
      {choicesNote ? <Text style={styles.choicesNote}>{choicesNote}</Text> : null}
      {approval ? <ApprovalButton {...approval} /> : null}
      {replies ? <SuggestedReplies replies={replies.options} onReply={replies.onReply} disabled={replies.disabled} hint={replies.hint} /> : null}
    </View>
  );
}

/** Rám druhu se zaoblením druhu a obsahem ze vstupu. */
function WidgetFrame<Kind extends WidgetKindName>({ kind, content }: { readonly kind: Kind; readonly content: WidgetContent<Kind> }) {
  const { frame, radius, Body } = widgetKinds[kind];

  return (
    <View style={[frame, { borderRadius: radius }]}>
      <Body {...content} />
    </View>
  );
}

/** Záře pod rámem ve tvaru druhu; viditelná jen během příchodu. */
function WidgetGlow({ kind, opacity }: { kind: WidgetKindName; opacity: Animated.AnimatedInterpolation<number> }) {
  return (
    <Animated.View
      pointerEvents="none"
      style={[StyleSheet.absoluteFill, { borderRadius: widgetKinds[kind].radius, boxShadow: arrivalGlow, opacity }]}
    />
  );
}

const styles = StyleSheet.create({
  widget: { gap: spacing.sm },
  choicesNote: { ...typography.footnote, ...textColorStyle(colors.text.inkSoft) },
  // Okraj přes rám, ne kolem něj: připojení k odpovědi kartou nepohne.
  attached: { borderWidth: outlineWidths.pressed, borderColor: colors.line.strong },
});
