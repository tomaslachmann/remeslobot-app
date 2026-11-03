import type { ApiClient, components } from '@remeslobot/contracts';

/** Otevřený dokument k přečtení: jméno, verze a otisk znění, které aplikace ukázala (kontrakt, #342). */
export type OpenedDocument = components['schemas']['DocumentViewRequest'];

/**
 * Zapíše u přihlášeného uživatele, že si dokument otevřel (`POST /me/document-views`, #342).
 * Vrací, jestli se to povedlo. Opakované otevření téhož znění server jen posune v čase.
 */
export async function recordDocumentView(api: ApiClient, { name, version, hash }: OpenedDocument): Promise<boolean> {
  const { response } = await api.POST('/me/document-views', { body: { name, version, hash } });

  return response.ok;
}
