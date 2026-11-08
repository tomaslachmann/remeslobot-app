import type { Meta, StoryObj } from '@storybook/react-native';
import { StyleSheet, Text, View } from 'react-native';
import { Avatar } from '@/ui/identity/avatar/Avatar';
import { storyPeople } from '@/ui/identity/stories/people';
import { colors, spacing, typography } from '@/ui/theme';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';
import { CategoryTile } from '@/ui/drawer/category/CategoryTile';
import { categoryKinds, type CategoryName } from '@/ui/drawer/category/categoryKinds';
import { RowGroup } from '@/ui/drawer/rowGroup/RowGroup';
import { ListRow } from './ListRow';

const noop = () => undefined;
const horakova = storyPeople[3];
const jana = <Avatar kind="person" {...horakova} size="small" />;

/** Vlevo je prvek (avatar, dlaždice), který panel Storybooku neumí ovládat, proto příběh nemá ovládání. */
const meta = { title: 'Šuplík/Řádek seznamu' } satisfies Meta;

export default meta;

/** Popisky kategorií pod dlaždicí, jak je ukazuje návrh. */
const categoryCaptions: Record<CategoryName, string> = {
  job: 'zakázka',
  document: 'doklad',
  money: 'peníze',
  appointment: 'termín',
  people: 'lidé',
  reminder: 'připomínka',
  system: 'systém',
};

/**
 * Jako v návrhu „Řádek seznamu a dlaždice“: člověk se šipkou, doklad po splatnosti, termín
 * s hodnotou a přístup s akcí. Doklad má částku se stavem slovem (jako v přihrádce Doklady).
 */
export const Design: StoryObj = {
  name: 'Jako v návrhu',
  render: () => (
    <StoryPage>
      <StorySection title="Řádek seznamu" layout="column">
        <RowGroup>
          <ListRow leading={jana} title={horakova.name} subtitle="Podlaha 2026" onPress={noop} />
          <ListRow
            leading={<CategoryTile category="document" />}
            title="2026-041 · Novák"
            subtitle="splatná před 3 dny"
            trailing={{ kind: 'amount', amount: '2 375 Kč', badge: 'overdue' }}
            onPress={noop}
          />
          <ListRow leading={<CategoryTile category="appointment" />} title="Út 9:00 · Kučerová" subtitle="obhlídka kuchyně" trailing={{ kind: 'value', text: 'za 2 dny' }} />
          <ListRow leading={<CategoryTile category="system" icon="bank" />} title="Banka" subtitle="jen příchozí platby" action={{ label: 'Připojit', onPress: noop }} />
        </RowGroup>
      </StorySection>
      <StorySection title="Dlaždice · kategorie">
        {(Object.keys(categoryKinds) as CategoryName[]).map((category) => (
          <View key={category} style={styles.category}>
            <CategoryTile category={category} />
            <Text style={styles.caption}>{categoryCaptions[category]}</Text>
          </View>
        ))}
      </StorySection>
    </StoryPage>
  ),
};

const styles = StyleSheet.create({
  category: { alignItems: 'center', gap: spacing.xs },
  caption: { ...typography.note, color: colors.text.gray },
});
