import type { StripAction } from '@/ui/status/strip/InfoStrip';
import type { StripKindName } from '@/ui/status/strip/stripKinds';
import { useContactsStatus } from './contacts/contactsStatus';
import { useNotificationsStatus } from './notifications/notificationsStatus';

/** Co se u zapnutého přístupu právě děje: věta v proužku pod vypínačem a nejvýš jeden odkaz. */
export type AccessKindStatus = { readonly kind: StripKindName; readonly message: string; readonly action?: StripAction };

/** Hook stavu zapnutého přístupu ve firmě `companyId`; `null` = není co říct. */
export type UseAccessStatus = (companyId: string) => AccessKindStatus | null;

/**
 * Registr stavů zapnutých přístupů v Účtu (#238): nový druh se stavem je nový hook ve složce druhu a řádek tady. Je mimo
 * `accessKinds`, protože ten sdílí i karta nabídky v rozhovoru a stav potřebuje služby aplikace, které karta nenačítá.
 */
const statuses: Readonly<Partial<Record<string, UseAccessStatus>>> = { contacts: useContactsStatus, notifications: useNotificationsStatus };

const noStatus: UseAccessStatus = () => null;

/** Hook stavu druhu `kind`; druh bez stavu (kalendář) neříká nic. */
export const accessStatusOf = (kind: string): UseAccessStatus => (Object.hasOwn(statuses, kind) ? statuses[kind] ?? noStatus : noStatus);
