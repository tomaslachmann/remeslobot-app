import type { Meta, StoryObj } from '@storybook/react-native';
import { Markdown } from './Markdown';

/** Ukázka ve tvaru dokumentu z API (bez skutečného znění): nadpisy, odstavec, seznam, odkaz a tabulka. */
const sample = `# Nadpis dokumentu

Odstavec běžného textu s **tučným** slovem. Písmo roste se systémovým nastavením.

## Podnadpis

- První bod seznamu.
- Druhý bod seznamu.

Odkaz otevře systém: [příklad](https://example.com).

| Sloupec | Hodnota |
| --- | --- |
| První řádek | Ukázka |
| Druhý řádek | Široká tabulka se posouvá vodorovně |
`;

const meta = { title: 'Obsah/Markdown', component: Markdown, args: { content: sample } } satisfies Meta<typeof Markdown>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Nadpisy, text, odkaz a vodorovně posuvná tabulka v tokenech písma a barev. */
export const FullDocument: Story = { name: 'Dokument' };
