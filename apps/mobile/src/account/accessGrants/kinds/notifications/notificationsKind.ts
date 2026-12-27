import { accessKindTitles } from '@/access/AccessKind';
import { notificationsAccess } from '@/access/kinds/notifications/notificationsAccess';
import type { AccessKindModule } from '../accessKind';

/** Oznámení telefonu (#304): po vypnutí server přestane posílat push, i když je telefon dál povoluje. */
export const notificationsKind: AccessKindModule = {
  name: 'notifications',
  title: accessKindTitles.notifications,
  sees: ({ name }) => `${name} ti pošle upozornění, když na tebe něco čeká.`,
  hidden: 'Z telefonu nic nevidí.',
  without: () => 'Karty uvidíš jen v aplikaci.',
  forgets: ({ name }) => `${name} ti přestane posílat upozornění do telefonu. Karty uvidíš jen v aplikaci.`,
  denied: () => 'Telefon oznámení nepovolil, takže karty uvidíš jen v aplikaci. Povolit je můžeš v nastavení telefonu.',
  permission: notificationsAccess,
};
