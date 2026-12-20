import type { ReactElement } from 'react';
import { channelKinds, type ChannelName } from '@/ui/conversation/channel/channelKinds';
import { ListRow } from '@/ui/drawer/listRow/ListRow';
import { spacedAddress } from './spacedAddress';
import { Icon } from '@/ui/icon/Icon';
import { colors, widgetSizes } from '@/ui/theme';

/** Adresa a příjemce, jak je pošle server (`recipient` u návrhu): číslo či e-mail a jméno, když je to jiný člověk než zákazník. */
export type RecipientAddress = { readonly address?: string; readonly name?: string };

/**
 * Řádek kanálu, kterým odejde zpráva z karty (7j): ikona a název kanálu z registru, pod ním adresa (číslo, e-mail),
 * když ji server pošle; s jménem příjemce, když je to jiný člověk než zákazník (kontaktní osoba). Sdílí karta staženého
 * textu i karta schválení zprávy zákazníkovi (#788). Kanál bez ikony v registru má jen slovo.
 */
export function channelRow(channel: ChannelName, { address, name }: RecipientAddress = {}): ReactElement {
  const { label, icon } = channelKinds[channel];
  const subtitle = [name, address === undefined ? undefined : spacedAddress(address)].filter((part) => part !== undefined).join(', ');

  return <ListRow key="channel" leading={icon ? <Icon name={icon} size={widgetSizes.headerIconSize} tint={colors.text.ink} /> : undefined} title={label} {...(subtitle === '' ? {} : { subtitle })} />;
}
