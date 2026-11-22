import { DividedRows } from '@/ui/rows/dividedRows/DividedRows';
import { colors, radii, shadows, widgetSizes } from '@/ui/theme';
import type { WidgetKind } from '@/ui/conversation/widget/widgetKind';
import { CardHeader } from './CardHeader';
import { CardQuote } from './CardQuote';
import { CardText } from './CardText';
import { CardTotal } from './CardTotal';
import type { CardContent } from './cardContent';

/** Obsah karty pod sebou: hlavička, komu a kudy, citát, text, řádky, podklad a patička se součtem; co obrazovka nepodá, není. */
function CardBody({ header, lead, quote, text, rows, source, total }: CardContent) {
  return (
    <>
      {header ? <CardHeader {...header} /> : null}
      {lead}
      {quote ? <CardQuote {...quote} /> : null}
      {text ? <CardText {...text} /> : null}
      {rows ? <DividedRows look="widget">{rows}</DividedRows> : null}
      {source ? <CardQuote {...source} /> : null}
      {total ? <CardTotal {...total} /> : null}
    </>
  );
}

/**
 * Karta (návrh „Widget“): všechno, co Bára podá, v jedné kartě s rádiusem 24, linkou a stínem.
 * Uvnitř hlavička, řádky a patička. Schvalovací tlačítko je pod kartou, ne v ní.
 */
export const cardKind: WidgetKind<CardContent> = {
  frame: {
    backgroundColor: colors.fill.paper,
    borderWidth: widgetSizes.borderWidth,
    borderColor: colors.line.divider,
    boxShadow: [shadows.card],
    overflow: 'hidden',
  },
  radius: radii.card,
  Body: CardBody,
};
