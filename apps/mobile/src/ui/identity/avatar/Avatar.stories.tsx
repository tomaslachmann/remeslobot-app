import type { Meta, StoryObj } from '@storybook/react-native';
import { StyleSheet, View } from 'react-native';
import { identitySizes, spacing } from '../../theme';
import { StorySection } from '../../stories/StorySection';
import { identitySizeNames } from '../identitySize';
import { storyPeople } from '../stories/people';
import { Avatar } from './Avatar';

const [svoboda, , , horakova] = storyPeople;

const meta = {
  title: 'Identita/Avatar',
  component: Avatar,
  args: { ...horakova, size: 'small' },
  argTypes: { size: { control: 'select', options: identitySizeNames } },
} satisfies Meta<typeof Avatar>;

export default meta;

type Story = StoryObj<typeof meta>;

/** Jako v návrhu „Identita“: JH a PS ve velikosti 40. */
export const Design: Story = {
  name: 'Jako v návrhu',
  render: () => (
    <StorySection title="Avatar">
      <Avatar {...horakova} size="small" />
      <Avatar {...svoboda} size="small" />
    </StorySection>
  ),
};

/** Velikosti 96 / 48 / 40 / 18 jako koule. */
export const Sizes: Story = {
  name: 'Velikosti',
  render: () => (
    <StorySection title="Velikosti">
      {identitySizeNames.map((size) => (
        <Avatar key={size} {...horakova} size={size} />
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
            <Avatar key={person.personId} {...person} size={size} />
          ))}
        </StorySection>
      ))}
    </View>
  ),
};

export const Playground: Story = { name: 'Jeden avatar' };

const styles = StyleSheet.create({ column: { gap: spacing.xxl } });
