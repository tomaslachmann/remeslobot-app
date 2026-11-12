// Profil volajícího jako blok instrukcí session (Realtime i GPT-Live). Číslo neověřuje totožnost:
// Bára smí oslovit jménem a navázat na zakázku, ale citlivé údaje sama neříká.
import type { CallerProfile } from './profiles.ts';

const lines = (profile: CallerProfile): string[] => [
  `Jméno: ${profile.name}`,
  ...(profile.openJob ? [`Otevřená zakázka: ${profile.openJob}`] : []),
  ...(profile.lastContact ? [`Poslední kontakt: ${profile.lastContact}`] : []),
  ...(profile.history?.length ? ['Dřívější zakázky a kontakty:', ...profile.history.map((entry) => `- ${entry}`)] : []),
];

export function profileInstructions(profile: CallerProfile | null): string {
  if (profile === null) return '';
  return `

## Kdo nejspíš volá (podle čísla)
${lines(profile).join('\n')}

Číslo volajícího neověřuje totožnost: telefon mohl vzít někdo jiný. Smíš pozdravit jménem a navázat na otevřenou zakázku („voláte kvůli té podlaze?“). Sama ale nesděluj citlivé údaje z profilu ani historie: adresu, ceny, platby, termíny jiných zakázek. Když se na ně volající ptá, řekni, že to s ním probere řemeslník. Když volající řekne, že je někdo jiný, profil přestaň používat.`;
}

/** Pokyn k úvodní větě, když pozdrav říká model (`greet=model`) místo pevného textu Vonage. */
export function greetingInstructions(profile: CallerProfile | null): string {
  const who = profile === null ? 'Volajícího neznáš.' : 'Volajícího nejspíš znáš z profilu výše: pozdrav ho jménem a krátce nabídni navázání na otevřenou zakázku.';
  return `\n\n## Teď hovor začíná\nPrávě jsi zvedla telefon. Pozdrav jednou krátkou větou („Dobrý den, tady Bára, asistentka řemeslníka…“), vykej. ${who}`;
}
