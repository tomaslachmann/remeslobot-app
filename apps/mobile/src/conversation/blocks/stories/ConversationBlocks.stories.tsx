import type { Meta, StoryObj } from '@storybook/react-native';
import { DocumentPdfAction } from '@/documents/pdf/DocumentPdfAction';
import { openProtocolLabel } from '@/handover/handoverTexts';
import { Button } from '@/ui/controls/button/Button';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';
import { BlockView } from '@/conversation/blocks/conversationBlocks';
import { blockSamples, sampleToday } from './blockSamples';

/** Ve Storybooku odkaz do šuplíku nikam nevede. */
const noop = () => undefined;

/** Odkaz pod kartou protokolu, který v aplikaci skládá obrazovka rozhovoru. */
const protocolLink = () => <Button variant="link" label={openProtocolLabel(false)} onPress={noop} />;

/** Tlačítko PDF pod kartou dokumentu, které v aplikaci skládá obrazovka rozhovoru. */
const paperPdf = () => <DocumentPdfAction onOpen={noop} busy={false} notice={null} />;

/** Co bloky potřebují od rozhovoru. */
const context = { today: sampleToday, openSection: noop, openPerson: noop, protocolLink, paperPdf, sendText: () => Promise.resolve(true), busy: false };

const meta = { title: 'Rozhovor/Bloky kalendáře a návštěv', component: BlockView, args: { block: blockSamples.day, ...context } } satisfies Meta<typeof BlockView>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Bloky z návrhu 7f pod sebou, jak je Bára podá v rozhovoru (#531, #602): lidé v barvě z jejich ID. */
export const Design: Story = {
  name: 'Jako v návrhu 7f',
  render: () => (
    <StoryPage>
      <StorySection title="„Co mám zítra?“ · den" layout="column">
        <BlockView block={blockSamples.day} {...context} />
      </StorySection>
      <StorySection title="„Co mám tenhle týden?“ · týden" layout="column">
        <BlockView block={blockSamples.week} {...context} />
      </StorySection>
      <StorySection title="„Kdy mám volno?“ · volná okna" layout="column">
        <BlockView block={blockSamples.freeTime} {...context} />
      </StorySection>
      <StorySection title="„Jak vypadá listopad?“ · měsíc" layout="column">
        <BlockView block={blockSamples.month} {...context} />
      </StorySection>
      <StorySection title="„Kdy jsem byl u Malého?“ · historie" layout="column">
        <BlockView block={blockSamples.visits} {...context} />
      </StorySection>
      <StorySection title="Po konci týdne · co se Bára naučila" layout="column">
        <BlockView block={blockSamples.learnedWeek} {...context} />
      </StorySection>
      <StorySection title="„Udělej protokol“ · předávací protokol" layout="column">
        <BlockView block={blockSamples.handoverProtocol} {...context} />
      </StorySection>
      <StorySection title="„Napiš záruční list“ · dokument" layout="column">
        <BlockView block={{ type: 'paper', slots: { paper_id: '0192f0c1-7a3e-7000-8000-000000000022', title: 'Záruční list' } }} {...context} />
      </StorySection>
      <StorySection title="Začátek seznámení · jméno a hlas" layout="column">
        <BlockView block={blockSamples.assistantPairs} {...context} />
      </StorySection>
    </StoryPage>
  ),
};

/** Bloky ze staršího serveru (bez lidí, míst, mezer a počtu návštěv) a termín bez zákazníka: vzhled jen podle stavu. */
export const WithoutPeople: Story = {
  name: 'Bez lidí',
  render: () => (
    <StoryPage>
      <BlockView block={blockSamples.dayWithoutPeople} {...context} />
      <BlockView block={blockSamples.weekWithoutPeople} {...context} />
      <BlockView block={blockSamples.visitsWithoutPerson} {...context} />
    </StoryPage>
  ),
};

/** Karta, která právě přišla: jednou vyjede a zazáří (bez „Omezit pohyb“). */
/** Den s víc termíny se rozbalí v kartě: týden pod řádkem dne, měsíc pod mřížkou (#606); klepnutím na den ho jde rozbalit a sbalit. */
export const BusyDay: Story = {
  name: 'Den s víc termíny',
  render: () => (
    <StoryPage>
      <StorySection title="Týden · čtvrtek má dva termíny" layout="column">
        <BlockView block={blockSamples.week} {...context} />
      </StorySection>
      <StorySection title="Měsíc · 5. 11. má tři termíny" layout="column">
        <BlockView block={blockSamples.monthWithBusyDay} {...context} />
      </StorySection>
    </StoryPage>
  ),
};

export const Arriving: Story = { name: 'Přichází', args: { block: blockSamples.visits, arriving: true } };

/** Prázdné bloky: den, týden a měsíc bez termínů, žádné volné okno, zákazník bez návštěv. */
export const Empty: Story = {
  name: 'Prázdné',
  render: () => (
    <StoryPage>
      <BlockView block={{ type: 'schedule_day', slots: { date: '2026-10-30', appointments: [] } }} {...context} />
      <BlockView block={{ type: 'schedule_week', slots: { from: '2026-11-02', to: '2026-11-08', appointments: [] } }} {...context} />
      <BlockView block={{ type: 'schedule_month', slots: { month: '2026-11', appointments: [] } }} {...context} />
      <BlockView block={{ type: 'free_time', slots: { from: '2026-11-02', to: '2026-11-08', windows: [], unknown: ['busy_time', 'absence'] } }} {...context} />
      <BlockView block={{ type: 'visits', slots: { customer: 'Eva Kučerová', visits: [] } }} {...context} />
    </StoryPage>
  ),
};

export const Playground: Story = { name: 'Jeden blok' };
