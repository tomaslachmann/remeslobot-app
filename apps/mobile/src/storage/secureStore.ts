import * as SecureStore from 'expo-secure-store';
import type { SecretStore } from './SecretStore';

/**
 * Keychain (iOS) a Keystore (Android). Moje rozhodnutí (implementace): dostupné po prvním
 * odemčení, aby token přečetl i handler akce v oznámení (#33), a jen na tomto zařízení, protože
 * token patří zařízení a do zálohy nepatří.
 */
const options: SecureStore.SecureStoreOptions = { keychainAccessible: SecureStore.AFTER_FIRST_UNLOCK_THIS_DEVICE_ONLY };

export const secureStore: SecretStore = {
  get: (key) => SecureStore.getItemAsync(key, options),
  set: (key, value) => SecureStore.setItemAsync(key, value, options),
  delete: (key) => SecureStore.deleteItemAsync(key, options),
};
