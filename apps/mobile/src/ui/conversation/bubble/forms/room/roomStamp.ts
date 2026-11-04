/** Co bublina v místnosti potřebuje od obrazovky: čas zprávy a kanál, kudy přišla („SMS“, „výloha“). */
export type RoomStamp = { readonly time: string; readonly channel?: string };

/** Podrobnosti popisku v pořadí z návrhu: kanál, pak čas („SMS · 11:40“). */
export const roomDetails = ({ time, channel }: RoomStamp) => [...(channel === undefined ? [] : [channel]), time];
