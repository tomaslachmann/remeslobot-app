import type { Meta, StoryObj } from '@storybook/react-native';
import { StyleSheet, View } from 'react-native';
import { Aura } from '@/ui/identity/aura/Aura';
import { storyPeople } from '@/ui/identity/stories/people';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';
import { radii, spacing } from '@/ui/theme';
import { ConversationHeader } from './conversation/ConversationHeader';
import { DetailHeader } from './detail/DetailHeader';
import { PageHeader } from './page/PageHeader';
import { RoomHeader } from './room/RoomHeader';
import { RoomWash } from './room/RoomWash';

const noop = () => undefined;

/** Ráno v Praze (aura „ráno“ jako v hlavičce návrhu). */
const morning = new Date('2026-02-21T07:12:00+01:00');

const jana = storyPeople.find((person) => person.name === 'Jana Horáková') ?? storyPeople[0];
/** Hlavička místnosti bere iniciálu z API, jako v 17a jednu („H“). */
const horakova = { personId: jana.personId, name: jana.name, initial: 'H' };

const meta = { title: 'Hlavičky/Hlavičky', component: ConversationHeader } satisfies Meta<typeof ConversationHeader>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Návrh „Vstup a hlavička“, hlavička místnosti (17a), „Hlavička stránky“ a „Hlavička detailu“. */
export const Hlavicky: Story = {
  name: 'Hlavičky',
  args: { baraState: 'silent', action: { kind: 'drawer', label: 'Šuplík', onPress: noop } },
  render: () => (
    <StoryPage>
      <StorySection title="Hlavička rozhovoru · Šuplík / Zpět" layout="column">
        <View style={styles.aura}>
          <Aura at={morning} />
          <ConversationHeader baraState="speaking" action={{ kind: 'drawer', label: 'Šuplík', onPress: noop }} />
        </View>
        <ConversationHeader baraState="silent" action={{ kind: 'back', label: 'Zpět k Báře', onPress: noop }} />
        <ConversationHeader baraState="silent" subtitle="jsi pryč do pátku 6. listopadu" action={{ kind: 'drawer', label: 'Šuplík', onPress: noop }} />
      </StorySection>
      <StorySection title="Hlavička místnosti · všechno / zúženo" layout="column">
        <View style={styles.aura}>
          <RoomWash personId={horakova.personId} />
          <RoomHeader back={{ label: 'Zpět k Báře', title: 'Bára', onPress: noop }} person={horakova} context="Místnost · Jana Horáková vidí tvoje i Bářiny zprávy" />
        </View>
        <RoomHeader back={{ label: 'Zpět k Báře', title: 'Bára', onPress: noop }} person={horakova} context="Místnost · zúženo na Podlaha 2026" />
      </StorySection>
      <StorySection title="Hlavička stránky" layout="column">
        <PageHeader title="Doklady" lead="62 faktur a nabídek od března." back={{ label: 'Zpět k Báře', onPress: noop }} />
      </StorySection>
      <StorySection title="Hlavička detailu" layout="column">
        <DetailHeader
          person={jana}
          context="Na Ořechovce 14 · od 2024"
          actions={[
            { label: 'Zavolat', icon: 'phone', onPress: noop },
            { label: 'Do místnosti', icon: 'usersThree', onPress: noop },
          ]}
        />
      </StorySection>
    </StoryPage>
  ),
};

const styles = StyleSheet.create({ aura: { borderRadius: radii.group, overflow: 'hidden', paddingBottom: spacing.xxl } });
