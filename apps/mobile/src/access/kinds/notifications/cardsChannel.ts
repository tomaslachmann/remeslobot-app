/**
 * Kanál oznámení na Androidu (#304): `name` vidí člověk v nastavení telefonu (volba agenta ke schválení zakladatelem);
 * jméno parťáka v něm není, to si řemeslník volí. `id` zapisuje `app.config.ts` i jako výchozí kanál pro FCM, takže oznámení ze serveru jdou do něj. Kanál se po založení
 * v telefonu kromě názvu nedá změnit, jen založit nový s jiným `id`.
 */
export const cardsChannel = { id: 'cards', name: 'Karty a upozornění' } as const;
