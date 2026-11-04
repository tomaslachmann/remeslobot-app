import type { IconName } from '../../icon/icons';

/** Kanál (`Channel` v CONTEXT.md), kudy zpráva přišla nebo odešla: slovo a ikona v popisku. */
export type ChannelKind = { readonly label: string; readonly icon: IconName };
