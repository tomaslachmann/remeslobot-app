import type { Meta, StoryObj } from '@storybook/react-native';
import { StoryPage, StorySection } from '@/ui/stories/StorySection';
import { SharePortalLinkAction } from './SharePortalLinkAction';

/**
 * Sdílení odkazu do portálu u dokladu (#2038) bez obrazovky a bez serveru: zatím ho nenese žádné místo
 * v aplikaci, použije ho Šuplík Doklady (#292). Klid, vydávání a chyba (text je ze serveru).
 */
const noop = () => undefined;

const meta = {
  title: 'Doklady/Sdílet odkaz',
  component: SharePortalLinkAction,
  args: { onShare: noop, busy: false, failure: null },
} satisfies Meta<typeof SharePortalLinkAction>;

export default meta;

type Story = StoryObj<typeof meta>;

export const States: Story = {
  name: 'Stavy',
  render: () => (
    <StoryPage>
      <StorySection title="Klid">
        <SharePortalLinkAction onShare={noop} busy={false} failure={null} />
      </StorySection>
      <StorySection title="Vydává odkaz">
        <SharePortalLinkAction onShare={noop} busy failure={null} />
      </StorySection>
      <StorySection title="Zakázka skončila (odmítnutí serveru)">
        <SharePortalLinkAction onShare={noop} busy={false} failure="Odkaz do portálu by zákazníkovi už nic neukázal: zakázka skončila před víc než 90 dny." />
      </StorySection>
    </StoryPage>
  ),
};
