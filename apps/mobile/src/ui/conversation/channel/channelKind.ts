import type { IconName } from '@/ui/icon/icons';

/** Kanál zprávy v místnosti má vždy popisek a ikonu. */
export type ChannelKind = { readonly label: string; readonly icon: IconName };
