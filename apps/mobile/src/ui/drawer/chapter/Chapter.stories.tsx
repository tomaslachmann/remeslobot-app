import type { Meta, StoryObj } from '@storybook/react-native';
import { StorySection } from '../../stories/StorySection';
import { Chapter } from './Chapter';

/** Kapitola má dvě podoby s různými údaji, proto příběh nemá ovládání v panelu. */
const meta = { title: 'Šuplík/Kapitola' } satisfies Meta;

export default meta;

/** Jako v návrhu „Kapitola (zakázka)“: rozdělaná karta s kroky a uzavřená sbalená na řádek. */
export const Design: StoryObj = {
  name: 'Jako v návrhu',
  render: () => (
    <StorySection title="Kapitola (zakázka)" layout="column">
      <Chapter
        state="open"
        title="Podlaha 2026"
        badge="inProgress"
        steps={[
          { state: 'done', label: 'Zaměření · 24,6 m²', note: '29. 10.' },
          { state: 'done', label: 'Nabídka · 12 546 Kč', note: '29. 10.' },
          { state: 'waiting', label: 'Pokládka', note: 'čeká na souhlas' },
        ]}
      />
      <Chapter state="closed" title="Koupelna 2024" summary="obklad · 22 300 Kč" badge="paid" />
    </StorySection>
  ),
};
