import type { IconName } from '../../icon/icons';

/**
 * Kanál (`Channel` v CONTEXT.md), kudy zpráva přišla nebo odešla: slovo v popisku a ikona před
 * ním. Kanál, jehož ikonu návrh nekreslí, má jen slovo (ikonu si nevymýšlíme).
 */
export type ChannelKind = { readonly label: string; readonly icon?: IconName };
