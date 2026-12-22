import { nativeAccess } from '@/access/nativeAccess';
import { UNASKED, type PhoneContacts } from '@/contacts/sync/syncContacts';

/** Kontakty telefonu (`expo-contacts`, typy a dokumentace verze 58.0.12: `requestPermissionsAsync`); synchronizace je `syncContacts` (#238). */
export const contactsAccess = nativeAccess('ExpoContactsNext', async () => (await import('expo-contacts')).requestPermissionsAsync());

/**
 * Čtení kontaktů pro synchronizaci (#238). `accessPrivileges` je `limited`, když člověk na iOS 18 a novějším dal aplikaci
 * jen vybrané kontakty; `getAllDetails` pak vrátí jen ty. Stav `undetermined` znamená, že se systém ještě neptal (nový nebo
 * přeinstalovaný telefon), ne že člověk přístup odebral. Čtou se jen telefonní čísla, jména ne. Balíček se načítá až při
 * volání, jako u žádosti o oprávnění (bez nativního modulu by import shodil aplikaci).
 */
export const phoneContacts: PhoneContacts & { readonly chooseMore: () => Promise<void> } = {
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
  /** Systémový výběr dalších kontaktů při omezeném přístupu (`Contact.presentAccessPicker`, jen iOS 18 a novější). */
  chooseMore: async () => {
    await (await import('expo-contacts')).Contact.presentAccessPicker();
  },
};
