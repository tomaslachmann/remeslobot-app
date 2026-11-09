import type { Meta, StoryObj } from '@storybook/react-native';
import { useState } from 'react';
import { StyleSheet, View } from 'react-native';
import { networkFailure } from '@/api/rejection';
import { Button } from '@/ui/controls/button/Button';
import { DrawerEntryView } from './entry/DrawerEntryScreen';
import type { Drawer } from './source/drawerSource';
import type { DrawerState } from './source/useDrawer';
import { WholeDrawerView } from './whole/WholeDrawerScreen';

/**
 * Vstup do šuplíku (10a) a celý šuplík (10b) nad daty v paměti, bez serveru a navigace. Dlaždice
 * jsou zatím bez údaje a řádek dne bez věty dne (rozhodnutí zakladatele 9. 11. 2026).
 */
const noop = () => undefined;

const drawer: Drawer = {
  today: '2026-10-29',
  recent_days: [
    { date: '2026-10-29', things: 11, line: 'Dnes · 11 věcí' },
    { date: '2026-10-28', things: 9, line: 'středa · 9 věcí' },
    { date: '2026-10-27', things: 6, line: 'úterý · 6 věcí' },
  ],
  sections: ['people', 'jobs', 'documents', 'money', 'days', 'notebook', 'price_list', 'agreements', 'step_log'].map((name) => ({ name })),
};

const loaded: DrawerState = { drawer, loading: false, failure: null, retry: noop };
const noDays: DrawerState = { ...loaded, drawer: { ...drawer, recent_days: [] } };
const loading: DrawerState = { drawer: null, loading: true, failure: null, retry: noop };
const failed: DrawerState = { drawer: null, loading: false, failure: networkFailure.message, retry: noop };

/** List jde zavřít a znovu otevřít, ať ve Storybooku nezůstane viset přes nabídku příběhů. */
function Entry({ state }: { state: DrawerState }) {
  const [open, setOpen] = useState(true);

  return (
    <View style={styles.under}>
      <Button label="Otevřít Šuplík" variant="secondary" onPress={() => setOpen(true)} />
      {open ? <DrawerEntryView state={state} onClose={() => setOpen(false)} onOpenWhole={() => setOpen(false)} onOpenDay={noop} /> : null}
    </View>
  );
}

const meta = {
  title: 'Obrazovky/Šuplík',
  component: WholeDrawerView,
  parameters: { layout: 'fullscreen' },
  args: { state: loaded, onBack: noop, onOpenSection: noop },
} satisfies Meta<typeof WholeDrawerView>;

export default meta;

type Story = StoryObj<typeof meta>;

/** 10a: poslední tři dny s věcmi, dnešek tmavý. */
export const Vstup: Story = { name: 'Vstup · poslední dny', render: () => <Entry state={loaded} /> };

export const VstupBezDnu: Story = { name: 'Vstup · bez dnů', render: () => <Entry state={noDays} /> };

export const VstupNacita: Story = { name: 'Vstup · načítá se', render: () => <Entry state={loading} /> };

export const VstupBezSignalu: Story = { name: 'Vstup · první čtení spadlo', render: () => <Entry state={failed} /> };

/** 10b: devět přihrádek v pořadí ze serveru. */
export const Cely: Story = { name: 'Celý šuplík' };

export const CelyNacita: Story = { name: 'Celý šuplík · načítá se', args: { state: loading } };

export const CelyBezSignalu: Story = { name: 'Celý šuplík · první čtení spadlo', args: { state: failed } };

const styles = StyleSheet.create({
  under: { flex: 1, alignItems: 'center', justifyContent: 'center' },
});
