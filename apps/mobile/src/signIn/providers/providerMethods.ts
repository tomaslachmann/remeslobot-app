import type { ProviderMethod } from './ProviderMethod';
import { appleMethod } from './apple/appleMethod';
import { googleMethod } from './google/googleMethod';

/** Registr způsobů přihlášení přes poskytovatele v pořadí tlačítek na uvítací obrazovce. */
export const providerMethods: readonly ProviderMethod[] = [appleMethod, googleMethod];
