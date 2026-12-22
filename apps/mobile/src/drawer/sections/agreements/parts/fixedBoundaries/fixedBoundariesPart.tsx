import { StyleSheet, Text, View } from 'react-native';
import { countForm } from '@/text/countForm';
import { Icon } from '@/ui/icon/Icon';
import { ListRow } from '@/ui/drawer/listRow/ListRow';
import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import { defaultAssistant, useAssistant, type Assistant } from '@/ui/identity/assistant/assistantIdentity';
import { colors, drawerSizes, spacing, typography } from '@/ui/theme';
import type { AgreementsPart, AgreementsPartProps, DrawerAgreements } from '../../agreementsParts';
import { agreementsTexts } from '../../agreementsTexts';

const texts = agreementsTexts.fixedBoundaries;

type Boundary = DrawerAgreements['fixed_boundaries'][number];

/**
 * Věta pevné hranice podle stálého kódu ze serveru; čísla ve větě jsou ze serveru (`per_day`, `from`, `until`),
 * aplikace si je nedomýšlí. Bez čísla, které věta potřebuje, věta není. Nová hranice = nový záznam tady.
 */
const sentences: Readonly<Record<string, (boundary: Boundary, assistant: Assistant) => string | undefined>> = {
  money_never_alone: (_boundary, assistant) => texts.moneyNeverAlone(assistant),
  says_it_is_ai: () => texts.saysItIsAi,
  quiet_hours: ({ from, until }, assistant) => (from === undefined || until === undefined ? undefined : texts.quietHours(from, until, assistant)),
  initiated_daily_limit: ({ per_day: perDay }, assistant) =>
    perDay === undefined ? undefined : perDay === 0 ? texts.neverInitiates(assistant) : texts.initiatedDailyLimit(countForm(perDay, texts.messages), assistant),
  no_discount_cancel_document: (_boundary, assistant) => texts.noDiscountCancelDocument(assistant),
};

/** Hranice, které aplikace umí říct větou, v pořadí ze serveru; kód, který nezná, nebo bez čísla pro větu se přeskočí. */
function sentencesOf({ fixed_boundaries: boundaries }: DrawerAgreements, assistant: Assistant): readonly { readonly code: string; readonly sentence: string }[] {
  return boundaries.flatMap((boundary) => {
    const sentence = Object.hasOwn(sentences, boundary.code) ? sentences[boundary.code]?.(boundary, assistant) : undefined;

    return sentence === undefined ? [] : [{ code: boundary.code, sentence }];
  });
}

/**
 * Pevné hranice (návrh 33b): co Bára nikdy neudělá sama, jen ty, které pošle server, v jeho pořadí. Nejdou
 * vypnout ani změnit, proto u nich „Změnit“ není a pod nimi je zámek s „Tyhle nejdou vypnout.“ Kód, který
 * aplikace nezná, se přeskočí; bez jediné věty se oddíl neukáže. Okno zpráv firmy (8–18) mezi nimi není: mění se, patří k pravidlům (#295).
 */
function FixedBoundariesBody({ agreements }: AgreementsPartProps) {
  const assistant = useAssistant();

  return (
    <View style={styles.boundaries}>
      <RowGroup>
        {sentencesOf(agreements, assistant).map(({ code, sentence }) => (
          <ListRow key={code} title={sentence} />
        ))}
      </RowGroup>
      <View style={styles.locked}>
        <Icon name="lock" size={drawerSizes.logIconSize} tint={colors.text.gray} />
        <Text style={styles.note}>{texts.locked}</Text>
      </View>
    </View>
  );
}

const styles = StyleSheet.create({
  boundaries: { gap: spacing.s },
  locked: { flexDirection: 'row', alignItems: 'center', gap: spacing.xs },
  note: { ...typography.footnote, color: colors.text.gray },
});

// `shown` věty jen počítá; počet na jménu ani rodě parťáka nezávisí, proto stačí výchozí.
export const fixedBoundariesPart: AgreementsPart = { name: 'fixed_boundaries', title: texts.title, shown: (agreements) => sentencesOf(agreements, defaultAssistant).length > 0, Body: FixedBoundariesBody };
