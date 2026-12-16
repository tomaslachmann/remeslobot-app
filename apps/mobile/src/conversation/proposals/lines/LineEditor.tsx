import { useEffect, useRef, useState, type ComponentRef } from 'react';
import { AccessibilityInfo, StyleSheet, Text, View } from 'react-native';
import { decimalOf, hellersOf, plainAmountOf, quantityFrom } from '@/text/figures';
import { Button } from '@/ui/controls/button/Button';
import { TextField } from '@/ui/controls/field/TextField';
import { Segment } from '@/ui/controls/segment/Segment';
import { colors, spacing, textColorStyle, typography } from '@/ui/theme';
import { proposalTexts } from '@/conversation/proposals/proposalTexts';
import { vatCodes, type CardLine, type VatCode } from './cardLines';

const texts = proposalTexts.invoice.edit;

type Props = {
  readonly line: CardLine;
  /** Odesílá se: pole i tlačítka jsou neaktivní. */
  readonly busy: boolean;
  readonly onSave: (line: CardLine) => void;
  readonly onCancel: () => void;
};

const isVatCode = (code: string | null): code is VatCode => vatCodes.some((each) => each === code);

/**
 * Přepsání jedné položky přímo na kartě (#1510): cena, množství a u plátce sazba. Číslo se jen přepíše, nic se
 * nepočítá: částky po úpravě přijdou z nové karty. Neplatný zápis uloží až po opravě; beze změny se nic neposílá.
 */
export function LineEditor({ line, busy, onSave, onCancel }: Props) {
  const [price, setPrice] = useState(plainAmountOf(line.unit_price));
  const shownQuantity = decimalOf(line.quantity) ?? line.quantity;
  const [quantity, setQuantity] = useState(shownQuantity);
  const [vat, setVat] = useState(line.vat_code);
  // Ťuknutí na sazbu je volba, i když je táž: odhadnutou sazbu (`vat_estimated`) řemeslník potvrdí právě tím.
  // TODO(#2055): server zatím odhad při stejném kódu nechává; potvrzení se dotáhne tam, mobil kód pošle.
  const [chosen, setChosen] = useState(false);
  const heading = useRef<ComponentRef<typeof View>>(null);
  useEffect(() => {
    if (heading.current) AccessibilityInfo.sendAccessibilityEvent(heading.current, 'focus');
  }, []);
  const hellers = hellersOf(price);
  const amount = quantityFrom(quantity);
  const valid = hellers !== undefined && amount !== undefined;
  const save = () => {
    if (hellers === undefined || amount === undefined) return;
    // Množství, které se nepřepsalo, odejde přesně, jak přišlo („24.000“), ne přeformátované.
    const next: CardLine = { ...line, unit_price: hellers, quantity: quantity === shownQuantity ? line.quantity : amount, vat_code: vat };
    if (next.unit_price === line.unit_price && next.quantity === line.quantity && next.vat_code === line.vat_code && !chosen) onCancel();
    else onSave(next);
  };

  return (
    <View style={styles.editor}>
      <View ref={heading} accessible accessibilityRole="header" accessibilityLabel={line.name}>
        <Text style={styles.name}>{line.name}</Text>
      </View>
      <Text accessibilityElementsHidden importantForAccessibility="no-hide-descendants" style={styles.label}>
        {texts.price}
      </Text>
      <TextField label={texts.price} value={price} onChangeText={setPrice} keyboardType="decimal-pad" editable={!busy} error={hellers === undefined ? texts.invalidPrice : null} />
      <Text accessibilityElementsHidden importantForAccessibility="no-hide-descendants" style={styles.label}>
        {texts.quantity}
      </Text>
      <TextField label={texts.quantity} value={quantity} onChangeText={setQuantity} keyboardType="decimal-pad" editable={!busy} error={amount === undefined ? texts.invalidQuantity : null} />
      {line.vat_code === null ? null : (
        <>
          <Text accessibilityElementsHidden importantForAccessibility="no-hide-descendants" style={styles.label}>
            {texts.vat}
          </Text>
          <Segment
            label={texts.vat}
            options={vatCodes.map((value) => ({ value, label: texts.vatCodes[value] }))}
            value={isVatCode(vat) ? vat : null}
            onChange={(value) => {
              if (busy) return;
              setVat(value);
              setChosen(true);
            }}
          />
        </>
      )}
      <View style={styles.actions}>
        <Button variant="primary" size="M" label={texts.save} onPress={save} disabled={!valid || busy} busy={busy} />
        <Button variant="outline" size="M" label={texts.cancel} onPress={onCancel} disabled={busy} />
      </View>
    </View>
  );
}

const styles = StyleSheet.create({
  editor: { gap: spacing.s, paddingHorizontal: spacing.l, paddingVertical: spacing.m },
  name: { ...typography.calloutStrong, ...textColorStyle(colors.text.ink) },
  label: { ...typography.footnote, ...textColorStyle(colors.text.gray) },
  actions: { flexDirection: 'row', gap: spacing.s },
});
