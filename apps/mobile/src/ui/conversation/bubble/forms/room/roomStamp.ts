import { channelKinds, type ChannelName } from '../../../channel/channelKinds';
import type { BubbleDetail } from '../bubbleForm';

/** Co bublina v místnosti potřebuje od obrazovky: čas zprávy a kanál, kudy přišla. */
export type RoomStamp = { readonly time: string; readonly channel?: ChannelName };

/** Podrobnosti popisku v pořadí z návrhu: kanál s ikonou, pak čas („SMS · 11:40“). */
export const roomDetails = ({ time, channel }: RoomStamp): readonly BubbleDetail[] => [
  ...(channel === undefined ? [] : [channelKinds[channel]]),
  { label: time },
];
