import { inPhoneSettings, type AccessKindModule } from '../accessKind';

/** Oznámení telefonu: zapíná a vypíná se v nastavení telefonu, oprávnění drží systém (rozhodnutí orchestrátora 17. 12. 2026). */
export const notificationsKind: AccessKindModule = {
  name: 'notifications',
  title: 'Oznámení',
  sees: 'Bára ti může poslat oznámení, třeba o nové poptávce.',
  hidden: 'Oznámení z jiných aplikací neuvidí.',
  without: 'Bez oznámení se o novinkách dozvíš, až aplikaci otevřeš. Zapíná se v nastavení telefonu.',
  turnOn: inPhoneSettings,
  turnOff: inPhoneSettings,
};
