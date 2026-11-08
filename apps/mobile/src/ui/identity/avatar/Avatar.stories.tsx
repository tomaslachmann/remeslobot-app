import type { Meta, StoryObj } from '@storybook/react-native';
import { StyleSheet, View } from 'react-native';
import { identitySizes, personSoftFill, spacing } from '@/ui/theme';
import { StorySection } from '@/ui/stories/StorySection';
import { identitySizeNames } from '@/ui/identity/identitySize';
import { storyPeople } from '@/ui/identity/stories/people';
import { Avatar } from './Avatar';

const [svoboda, , , horakova] = storyPeople;

const meta = {
  title: 'Identita/Avatar',
  component: Avatar,
  args: { kind: 'person', ...horakova, size: 'small' },
  argTypes: { size: { control: 'select', options: identitySizeNames } },
} satisfies Meta<typeof Avatar>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Jako v návrhu „Identita“: vlastní avatar FH ve velikosti 48, JH a PS ve velikosti 40. */
export const Design: Story = {
  name: 'Jako v návrhu',
  render: () => (
    <StorySection title="Avatar">
      <Avatar kind="self" initials="FH" name="František Hájek (ty)" size="medium" />
      <Avatar kind="person" {...horakova} size="small" />
      <Avatar kind="person" {...svoboda} size="small" />
    </StorySection>
  ),
};

/** Velikosti 96 / 48 / 40 / 18 jako koule. */
export const Sizes: Story = {
  name: 'Velikosti',
  render: () => (
    <StorySection title="Velikosti">
      {identitySizeNames.map((size) => (
        <Avatar key={size} kind="person" {...horakova} size={size} />
      ))}
    </StorySection>
  ),
};

/** Šest odstínů lidí z 8a (barva z otisku ID). */
export const People: Story = {
  name: 'Lidé',
  render: () => (
    <View style={styles.column}>
      {identitySizeNames.map((size) => (
        <StorySection key={size} title={`Velikost ${identitySizes[size]}`}>
          {storyPeople.map((person) => (
            <Avatar key={person.personId} kind="person" {...person} size={size} />
          ))}
        </StorySection>
      ))}
    </View>
  ),
};

/** Papírový prstenec 2 nad podkladem v barvě člověka, jako v hlavičce místnosti (17a). */
export const Ring: Story = {
  name: 'Prstenec',
  render: () => (
    <View style={[styles.wash, { backgroundColor: personSoftFill(horakova.personId) }]}>
      <StorySection title="Bez prstence / papírový">
        <Avatar kind="person" {...horakova} size="small" />
        <Avatar kind="person" {...horakova} size="small" ring="paper" />
      </StorySection>
    </View>
  ),
};

export const Playground: Story = { name: 'Jeden avatar' };

const styles = StyleSheet.create({ column: { gap: spacing.xxl }, wash: { padding: spacing.l } });
