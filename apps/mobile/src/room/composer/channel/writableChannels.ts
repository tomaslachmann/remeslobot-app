import type { Room } from '@/room/history/roomSource';
import { roomTexts } from '@/room/roomTexts';
import type { ChannelName } from '@/ui/conversation/channel/channelKinds';

/** Kanály, kterými řemeslník může napsat sám, s větou pod polem (17b). Nový psaný kanál = nový záznam. */
const writableChannels = roomTexts.composer.channelHints satisfies Partial<Record<ChannelName, string>>;

export type WritableChannel = keyof typeof writableChannels;

const isWritable = (name: string): name is WritableChannel => Object.hasOwn(writableChannels, name);

/** Kanály z nabídky místnosti, které aplikace umí; kanál, který API přidalo dřív než aplikace, se nenabídne. */
export const offeredChannels = (room: Room): readonly WritableChannel[] => room.channels.filter(isWritable);

/** Předvybraný kanál: kudy zákazník psal naposledy, když je v nabídce; jinak nic a řemeslník zvolí sám. */
export const defaultChannel = (room: Room): WritableChannel | null => offeredChannels(room).find((channel) => channel === room.reply_channel) ?? null;

export const channelHint = (channel: WritableChannel): string => writableChannels[channel];
