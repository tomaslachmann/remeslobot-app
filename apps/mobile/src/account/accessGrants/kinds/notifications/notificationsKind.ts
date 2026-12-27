import { accessKindTitles } from '@/access/AccessKind';
import { notificationsAccess } from '@/access/kinds/notifications/notificationsAccess';
import type { AccessKindModule } from '../accessKind';

/**
 * Oznámení telefonu (#304): server z nich nic nedrží, takže vypnutí nemá co mazat (`forgets` chybí) a vypínač otevře
 * nastavení telefonu, které jediné oznámení opravdu zastaví.
 */
export const notificationsKind: AccessKindModule = {
  name: 'notifications',
  title: accessKindTitles.notifications,
  sees: ({ name }) => `${name} ti pošle upozornění, když na tebe něco čeká.`,
  hidden: 'Z telefonu nic nevidí. Upozornění zastaví jen vypnutí v nastavení telefonu.',
  without: () => 'Když je v telefonu vypneš, karty uvidíš jen v aplikaci.',
  denied: () => 'Telefon oznámení nepovolil, takže karty uvidíš jen v aplikaci. Povolit je můžeš v nastavení telefonu.',
  permission: notificationsAccess,
};
