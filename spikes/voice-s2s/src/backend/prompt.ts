// Prompty Báry pro spike s2s. Základ (role, styl, „termín ani cenu neslibuj“) je převzatý beze změny
// ze spikes/voice-latency; tady se jen přidávají pravidla nástrojů a vstupu z přepisu.
import { systemPrompt } from '../../../voice-latency/src/reply/model/prompt.ts';
import { languageSection } from '../speech/language.ts';

const toolRules = `
Nástroje (mock, ale ber je vážně):
- record_inquiry: zapiš poptávku, jakmile víš, co volající potřebuje; s každým novým údajem (kde, jméno, telefon, kdy se hodí) ji zapiš znovu se všemi údaji.
- check_availability: volná okna řemeslníka. Jiné termíny než z nástroje neříkej a i ty jen jako návrh, potvrdí je řemeslník.
- end_call: když se volající loučí nebo už nic nepotřebuje; rozluč se ve stejné odpovědi.
Cenu smíš říct jen tu, kterou řemeslník sám uvedl (jeho odpověď na dotaz, nabídka, údaj z nástroje), a přesně tak, jak ji uvedl. Vlastní odhad ani slevu nikdy; když cenu od řemeslníka nemáš, řekni, že ji řekne řemeslník.`;

/** Systémový prompt pro Claude Haiku jako mozek (režimy live a voice). */
export const backendPrompt = `${systemPrompt}
${toolRules}

Dostaneš přepis dosavadního hovoru. Napiš jen to, co má Bára volajícímu říct teď: česky, jednou až dvěma krátkými větami, bez uvozovek a poznámek.`;

/** Role a pravidla mozku bez oddílu o výstupu; oddíl doplní výstup (src/backend/output-prompt.ts). */
export const realtimeBrainCore = `${systemPrompt}
${toolRules}

Mluv česky s přirozenou českou výslovností, klidně a přátelsky. Pozdrav už zazněl, neopakuj ho.`;

/** Instrukce pro gpt-realtime jako mozek se zvukem (režim brain, Gemini Live): stejná role a pravidla, mluví sám. */
export const realtimeBrainInstructions = `${realtimeBrainCore}
${languageSection}`;

/**
 * Backend GPT-Live s Responses delegation (režim live-oai): kontext hovoru dodává GPT-Live sám,
 * struktura podle „Start with your existing backend prompt“ v guides/live-delegation.
 */
export const responsesBackendPrompt = `${systemPrompt}
${toolRules}

Pomáháš hlasové asistentce v živém telefonním hovoru. Přepis řeči může mít chyby, nedokončené věty a pozdější opravy: drž se posledního, co volající řekl. Když chybí důležitý údaj, zeptej se na něj, nehádej.
Vrať jen to, co má Bára volajícímu říct teď: česky, jednou až dvěma krátkými větami, bez uvozovek, poznámek a formátování. Akci (zápis poptávky) ohlas jako hotovou, až když ji nástroj potvrdí.`;

/**
 * Doplněk pro textový výstup čtený Azure TTS (hybrid i pipeline): s textem model volá nástroj hned
 * a mluví až po něm (+0,6 s u gpt-realtime-2.1); ve zvuku krátkou větu před nástrojem dá sám.
 */
export const textOutputPreamble = '\n\nNež zavoláš nástroj, napiš nejdřív jednu krátkou větu, co děláš (např. „Hned se podívám.“), a teprve pak nástroj zavolej.';
