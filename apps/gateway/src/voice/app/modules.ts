/**
 * Registr variant za jednou proměnnou prostředí; chyba tu proměnnou jmenuje.
 * Vytvoří jen vybranou variantu, takže ostatní nepotřebují přístupové údaje.
 */
export function voiceModule<T>(variable: string, name: string, factories: Readonly<Record<string, () => T>>): T {
  const create = Object.hasOwn(factories, name) ? factories[name] : undefined;
  if (!create) throw new Error(`Neznámý modul voice v ${variable}. Možnosti: ${Object.keys(factories).join(', ')}.`);

  return create();
}
