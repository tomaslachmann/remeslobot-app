import { expect, it } from 'vitest';
import appConfig from '../../../../app.config';
import { cardsChannel } from './cardsChannel';

/* Oznámení ze serveru kanál nenesou, FCM je dá do výchozího ze sestavení: musí to být ten, který aplikace zakládá (#304). */

it('výchozí kanál sestavení je kanál, který aplikace zakládá', () => {
  const { plugins } = appConfig({ config: {} } as Parameters<typeof appConfig>[0]);

  expect(plugins).toContainEqual(['expo-notifications', expect.objectContaining({ defaultChannel: cardsChannel.id })]);
});
