import { useState, type ReactElement } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import { Button } from '@/ui/controls/button/Button';
import { ListRow } from '@/ui/drawer/listRow/ListRow';
import { DividedRows } from '@/ui/rows/dividedRows/DividedRows';
import { colors, spacing, textColorStyle, typography } from '@/ui/theme';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import type { DocumentFigure, DocumentFigures } from './documentFigures';

const texts = proposalTexts.document;

/** Část celého náhledu nad rámec položek (odběratel, platba, upozornění): nadpis a popisky s hodnotami. */
export type DocumentSection = { readonly title: string; readonly figures: readonly DocumentFigure[] };

/** Úprava položky ťuknutím (#1510): která se právě upravuje (pořadí mezi řádky karty) a pole, které se pod ní ukáže. Bez něj jsou položky jen k čtení. */
export type LineEdit = {
  readonly onPress: (index: number) => void;
  readonly hint: string;
  readonly disabled: boolean;
  readonly editing: number | null;
  readonly editor: ReactElement;
};

type Props = {
  readonly figures: DocumentFigures;
  /** Co celý náhled ukáže pod položkami a součty; každý doklad si skládá své. */
  readonly sections: readonly DocumentSection[];
  readonly lineEdit?: LineEdit | undefined;
};

/** Položky a rekapitulace DPH jako řádky seznamu; podržení kteréhokoli otevře celý náhled. */
function figureRows({ lines, recap }: DocumentFigures, onHold: () => void, lineEdit: LineEdit | undefined) {
  return [
    ...lines.flatMap(({ name, quantity, vat, estimated, discount, total }, index) => [
      <ListRow
        key={`line-${index}`}
        title={name}
        subtitle={[...(quantity === undefined ? [] : [quantity]), ...(vat === undefined ? [] : [vat]), ...(estimated ? [texts.estimated] : [])].join(' · ')}
        trailing={{ kind: 'price', price: total }}
        onLongPress={onHold}
        // Řádek slevy tvoří server (#2444): je vidět, ale ťuknutím se neupravuje.
        {...(lineEdit && !discount ? { onPress: () => lineEdit.onPress(index), hint: lineEdit.hint, disabled: lineEdit.disabled } : {})}
      />,
      ...(lineEdit?.editing === index ? [lineEdit.editor] : []),
    ]),
    ...recap.map(({ vat, base, tax }, index) => <ListRow key={`recap-${index}`} title={vat} subtitle={base} trailing={{ kind: 'value', text: tax }} onLongPress={onHold} />),
  ];
}

/** Popisky s hodnotou vpravo jako řádky seznamu (součty, odběratel, „komu a kudy“ nad položkami). */
export const figureList = (figures: readonly DocumentFigure[]) =>
  figures.map(({ label, value }, index) => <ListRow key={index} title={label} {...(value === undefined ? {} : { trailing: { kind: 'value', text: value } as const })} />);

/**
 * Položky dokladu v kartě schválení (#1507; karta nabídky #1532 ji použije jako další modul): u každé název,
 * „množství × cena“, sazba a částka, u odhadnuté sazby viditelně „sazba je odhad“, pod nimi rekapitulace DPH.
 * S `lineEdit` jde položku ťuknutím přepsat (#1510; pole se ukáže pod ní). Podržení položky ukáže celý náhled (příběh 41; jen rozbalí, sbalí ho tlačítko): součty a části, které podá doklad, rozbalené přímo v kartě, takže
 * je vidí i potvrzovací list před podpisem. Náhled ukáže jen to, co karta nahoře neříká; když nic takového není, tlačítko ani podržení nic nedělá. Podržení je jen zkratka: totéž udělá viditelné tlačítko „Celý náhled“,
 * které najde i čtečka, a „Skrýt náhled“ ho zase sbalí. Nic se nepočítá, všechno jsou hotové texty
 * z {@link documentFigures}.
 */
export function DocumentLines({ figures, sections: all, lineEdit }: Props) {
  const [open, setOpen] = useState(false);
  const sections = all.filter(({ figures: each }) => each.length > 0);
  const hasPreview = figures.sums.length > 0 || sections.length > 0;

  return (
    <View>
      <DividedRows look="widget">{figureRows(figures, () => hasPreview && setOpen(true), lineEdit)}</DividedRows>
      {open && hasPreview ? (
        <View style={styles.preview}>
          <DividedRows look="widget">{figureList(figures.sums)}</DividedRows>
          {sections.map(({ title, figures: each }) => (
            <View key={title}>
              <Text accessibilityRole="header" style={styles.title}>
                {title}
              </Text>
              <DividedRows look="widget">{figureList(each)}</DividedRows>
            </View>
          ))}
        </View>
      ) : null}
      {hasPreview ? (
        <View style={styles.action}>
          <Button variant="outline" size="S" label={open ? texts.hidePreview : texts.preview} {...(open ? {} : { accessibilityHint: texts.previewHint })} onPress={() => setOpen(!open)} />
        </View>
      ) : null}
    </View>
  );
}

const styles = StyleSheet.create({
  preview: { gap: spacing.s, paddingTop: spacing.s },
  action: { alignItems: 'flex-start', paddingHorizontal: spacing.l, paddingBottom: spacing.m },
  title: { ...typography.calloutStrong, ...textColorStyle(colors.text.ink), paddingHorizontal: spacing.l, paddingTop: spacing.s },
});
