import type { Room } from '@/room/history/roomSource';
import type { ChannelName } from '@/ui/conversation/channel/channelKinds';

/**
 * Kanály, kterými řemeslník může napsat sám, s větou pod polem (17b). Mail a SMS odcházejí po
 * minutě na vrácení, výloha hned (rozhodnutí manažera k #180). Nový psaný kanál = nový záznam.
 */
const writableChannels = {
  sms: { hint: 'Odejde přesně takhle, pod tvým jménem, přes SMS. Minutu to půjde vrátit.' },
  email: { hint: 'Odejde přesně takhle, pod tvým jménem, e-mailem. Minutu to půjde vrátit.' },
  storefront: { hint: 'Odejde přesně takhle, pod tvým jménem, přes výlohu.' },
} as const satisfies Partial<Record<ChannelName, { hint: string }>>;

export type WritableChannel = keyof typeof writableChannels;

const isWritable = (name: string): name is WritableChannel => Object.hasOwn(writableChannels, name);

/** Kanály z nabídky místnosti, které aplikace umí; kanál, který API přidalo dřív než aplikace, se nenabídne. */
export const offeredChannels = (room: Room): readonly WritableChannel[] => room.channels.filter(isWritable);

/** Předvybraný kanál: kudy zákazník psal naposledy, když je v nabídce; jinak nic a řemeslník zvolí sám. */
export const defaultChannel = (room: Room): WritableChannel | null => offeredChannels(room).find((channel) => channel === room.reply_channel) ?? null;

export const channelHint = (channel: WritableChannel): string => writableChannels[channel].hint;
