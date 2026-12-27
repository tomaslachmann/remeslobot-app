import { accessKindTitles } from '@/access/AccessKind';
import { notificationsAccess } from '@/access/kinds/notifications/notificationsAccess';
import type { AccessKindModule } from '../accessKind';

/** Oznámení telefonu (#304): po vypnutí server přestane posílat push, i když je telefon dál povoluje. */
export const notificationsKind: AccessKindModule = {
  name: 'notifications',
  title: accessKindTitles.notifications,
  sees: ({ name }) => `${name} ti pošle oznámení, když od tebe něco potřebuje nebo pro tebe má zprávu.`,
  without: () => 'Oznámení teď nechodí. Co je nového, uvidíš, až otevřeš aplikaci.',
  forgets: ({ name }) => `${name} ti přestane posílat oznámení. Co je nového, uvidíš, až otevřeš aplikaci.`,
  denied: () => 'Telefon oznámení nepovolil, takže ti žádná nepřijdou. Povolit je můžeš v nastavení telefonu.',
  permission: notificationsAccess,
};
