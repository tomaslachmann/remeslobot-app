/** Registr jedné role. Vytvoří jen vybranou variantu, takže ostatní nepotřebují přístupové údaje. */
export function voiceModule<T>(
  role: 'telephony' | 'brain' | 'judge' | 'check' | 'speech' | 'control',
  name: string,
  factories: Readonly<Record<string, () => T>>,
): T {
  const create = Object.hasOwn(factories, name) ? factories[name] : undefined;
  if (!create) throw new Error(`Neznámý modul voice pro ${role}. Možnosti: ${Object.keys(factories).join(', ')}.`);

  return create();
}
