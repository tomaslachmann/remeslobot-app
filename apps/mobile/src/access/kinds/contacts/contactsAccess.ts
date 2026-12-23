import { nativeAccess } from '@/access/nativeAccess';
import { sameNumber } from '@/contacts/phone/normalizePhone';
import { UNASKED, type PhoneContacts } from '@/contacts/sync/syncContacts';

/** Kontakty telefonu (`expo-contacts`, typy a dokumentace verze 58.0.12: `requestPermissionsAsync`); synchronizace je `syncContacts` (#238). */
export const contactsAccess = nativeAccess('ExpoContactsNext', async () => (await import('expo-contacts')).requestPermissionsAsync());

/**
 * Čtení kontaktů pro synchronizaci (#238). `accessPrivileges` je `limited`, když člověk na iOS 18 a novějším dal aplikaci
 * jen vybrané kontakty; `getAllDetails` pak vrátí jen ty. Stav `undetermined` znamená, že se systém ještě neptal (nový nebo
 * přeinstalovaný telefon), ne že člověk přístup odebral. Synchronizace čte jen telefonní čísla, jména ne; jméno
 * dohledá jen `nameOf` k jednomu číslu pro kartu na obrazovce a nikam ho neposílá. Balíček se načítá až při
 * volání, jako u žádosti o oprávnění (bez nativního modulu by import shodil aplikaci).
 */
export const phoneContacts: PhoneContacts & { readonly chooseMore: () => Promise<void>; readonly nameOf: (e164: string) => Promise<string | null> } = {
  access: async () => {
    const { granted, status, accessPrivileges } = await (await import('expo-contacts')).getPermissionsAsync();
    if (accessPrivileges === 'limited') return 'limited';
    if (!granted && status === 'undetermined') return UNASKED;

    return granted ? 'all' : 'none';
  },
  numbers: async () => {
    const { Contact, ContactField } = await import('expo-contacts');
    const contacts = await Contact.getAllDetails([ContactField.PHONES]);

    return contacts.flatMap((contact) => contact.phones.flatMap((phone) => phone.number ?? []));
  },
  /** Jak má člověk číslo `e164` v telefonu pojmenované (jméno, jinak firma); `null` bez oprávnění, bez kontaktu a u kontaktu beze jména. */
  nameOf: async (e164) => {
    const { Contact, ContactField, getPermissionsAsync } = await import('expo-contacts');
    if (!(await getPermissionsAsync()).granted) return null;
    const contacts = await Contact.getAllDetails([ContactField.FULL_NAME, ContactField.COMPANY, ContactField.PHONES]);
    const names = contacts.filter(({ phones }) => phones.some(({ number }) => number !== undefined && number !== null && sameNumber(number, e164))).flatMap(({ fullName, company }) => [fullName, company]);

    return names.map((name) => name?.trim()).find(Boolean) ?? null;
  },
  /** Systémový výběr dalších kontaktů při omezeném přístupu (`Contact.presentAccessPicker`, jen iOS 18 a novější). */
  chooseMore: async () => {
    await (await import('expo-contacts')).Contact.presentAccessPicker();
  },
};
