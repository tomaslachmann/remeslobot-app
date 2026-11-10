import type { Meta, StoryObj } from '@storybook/react-native';
import { useState, type ComponentProps } from 'react';
import { StyleSheet, View } from 'react-native';
import { networkFailure } from '@/api/rejection';
import { Button } from '@/ui/controls/button/Button';
import { drawerTexts } from './drawerTexts';
import { DrawerEntryView } from './entry/DrawerEntryScreen';
import { idleQuestion } from './search/ask/idleQuestion';
import type { DrawerQuestion } from './search/ask/useDrawerQuestion';
import type { Drawer } from './source/drawerSource';
import type { DrawerState } from './source/useDrawer';
import { WholeDrawerView } from './whole/WholeDrawerScreen';

/**
 * Vstup do šuplíku (10a) a celý šuplík (10b) nad daty v paměti, bez serveru a navigace. Údaj na
 * dlaždici mají zatím jen Zakázky (#913), ostatní dlaždice jsou bez něj a řádek dne bez věty dne
 * (rozhodnutí zakladatele 9. 11. 2026). Řádky dnů zatím nikam nevedou, proto nejsou tlačítka
 * (TODO(#290)). Dlaždice tlačítka jsou, přihrádku ale otevírá až navigace; kostru přihrádek
 * ukazuje `section/DrawerSection.stories.tsx`. Do lišty dole jde psát, odeslání tu nic nespustí;
 * výsledek hledání ukazuje `search/DrawerSearch.stories.tsx`.
 */
const noop = () => undefined;

const drawer: Drawer = {
  today: '2026-10-29',
  recent_days: [
    { date: '2026-10-29', things: 11, line: 'Dnes · 11 věcí' },
    { date: '2026-10-28', things: 9, line: 'středa · 9 věcí' },
    { date: '2026-10-27', things: 6, line: 'úterý · 6 věcí' },
  ],
  sections: ['people', 'jobs', 'documents', 'money', 'days', 'notebook', 'price_list', 'agreements', 'step_log'].map((name): Drawer['sections'][number] => (name === 'jobs' ? { name, count: 3 } : { name })),
};

const loaded: DrawerState = { drawer, loading: false, failure: null, retry: noop };
const noDays: DrawerState = { ...loaded, drawer: { ...drawer, recent_days: [] } };
const loading: DrawerState = { drawer: null, loading: true, failure: null, retry: noop };
const failed: DrawerState = { drawer: null, loading: false, failure: networkFailure.message, retry: noop };

/** Otázka je na cestě k Báře z místa mimo přihrádku. */
const asking: DrawerQuestion = { text: '', changeText: noop, send: noop, searching: drawerTexts.search.searching, failure: null, disabled: false };

/** Lišta, do které jde psát; `fixed` ji nahradí pevným stavem příběhu. */
function useStoryQuestion(fixed: DrawerQuestion | undefined): DrawerQuestion {
  const [text, setText] = useState('');

  return fixed ?? { text, changeText: setText, send: noop, searching: null, failure: null, disabled: false };
}

/**
 * List jde zavřít a znovu otevřít, ať ve Storybooku nezůstane viset přes nabídku příběhů. V aplikaci
 * povrch listu drží průhledná trasa, tady vrstva přes celý příběh.
 */
function Entry({ state, offline = false, question }: { state: DrawerState; offline?: boolean; question?: DrawerQuestion }) {
  const [open, setOpen] = useState(true);
  const shown = useStoryQuestion(question);

  return (
    <View style={styles.under}>
      <Button label="Otevřít Šuplík" variant="secondary" onPress={() => setOpen(true)} />
      {open ? (
        <View style={styles.over}>
          <DrawerEntryView state={state} question={shown} offline={offline} onClose={() => setOpen(false)} onOpenWhole={() => setOpen(false)} />
        </View>
      ) : null}
    </View>
  );
}

function Whole({ question, ...props }: ComponentProps<typeof WholeDrawerView>) {
  return <WholeDrawerView {...props} question={useStoryQuestion(question === idleQuestion ? undefined : question)} />;
}

const meta = {
  title: 'Obrazovky/Šuplík',
  component: WholeDrawerView,
  parameters: { layout: 'fullscreen' },
  args: { state: loaded, question: idleQuestion, onBack: noop, onOpenSection: noop },
  render: (args) => <Whole {...args} />,
} satisfies Meta<typeof WholeDrawerView>;

export default meta;

type Story = StoryObj<typeof meta>;

/** 10a: poslední tři dny s věcmi, dnešek tmavý. */
export const Vstup: Story = { name: 'Vstup · poslední dny', render: () => <Entry state={loaded} /> };

export const VstupBezDnu: Story = { name: 'Vstup · bez dnů', render: () => <Entry state={noDays} /> };

export const VstupNacita: Story = { name: 'Vstup · načítá se', render: () => <Entry state={loading} /> };

export const VstupBezSignalu: Story = { name: 'Vstup · první čtení spadlo', render: () => <Entry state={failed} /> };

/** Bez signálu nad načtenými dny na iOS: lišta aplikace je pod ztmavením, řekne to list. */
export const VstupOffline: Story = { name: 'Vstup · nejsi online', render: () => <Entry state={loaded} offline /> };

/** 12a: otázka ze vstupu je na cestě, lišta říká, kde Bára hledá. */
export const VstupHleda: Story = { name: 'Vstup · Bára hledá', render: () => <Entry state={loaded} question={asking} /> };

/** 10b: devět přihrádek v pořadí ze serveru. */
export const Cely: Story = { name: 'Celý šuplík' };

/** Jiný počet než devět: dlaždice drží šířku třetiny řádku. */
export const CelySedm: Story = { name: 'Celý šuplík · sedm přihrádek', args: { state: { ...loaded, drawer: { ...drawer, sections: drawer.sections.slice(0, 7) } } } };

export const CelyHleda: Story = { name: 'Celý šuplík · Bára hledá', args: { question: asking } };

export const CelyNacita: Story = { name: 'Celý šuplík · načítá se', args: { state: loading } };

export const CelyBezSignalu: Story = { name: 'Celý šuplík · první čtení spadlo', args: { state: failed } };

const styles = StyleSheet.create({
  under: { flex: 1, alignItems: 'center', justifyContent: 'center' },
  over: { ...StyleSheet.absoluteFill },
});
