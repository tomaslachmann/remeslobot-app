// Sonda: jak Vlasta (+15 %) sama přečte psané tvary bez úpravy modelem a co udělá se značkami SSML
// (say-as pro cs-CZ dokumentace nepodporuje, ověřuje se, jestli je Azure přijme a jestli něco změní).
// Výstup: data/probe/NN.wav a tabulka „vstup → slyšeno (Azure STT lexical)“ na stdout.
import { mkdirSync, writeFileSync } from 'node:fs';
import { heardAs } from '../azure/recognize.ts';
import { azureBilledChars, escapeXml, synthesizeWav, wrapSsml } from '../azure/synthesize.ts';

const plain = (text: string) => ({ label: text, fragment: escapeXml(text) });
const tagged = (label: string, fragment: string) => ({ label, fragment });

const probes = [
  plain('Cena je 2 500 Kč s DPH.'),
  plain('Je to 12 m² a 2 m² navíc.'),
  plain('Přijdeme 14.11. v 9:30.'),
  plain('Zaměření máte v pátek 13. 11. v 9:00.'),
  plain('Vaše číslo je +420 777 123 456.'),
  plain('Vaše číslo je 777 123 456.'),
  plain('Bydlíte na Vinohradské 123, Praha 2?'),
  plain('Je to 1. patro, č. p. 15, ul. Třebízského 3.'),
  plain('Od 8 do 12 hodin, tedy 8–12 h.'),
  plain('Pane Řezníčku, příští středu přijede řemeslník do Přerova.'),
  plain('Ehm, no, hmm, dobře.'),
  plain('Oprava stojí cca 1 200,- Kč, tj. 1,2 tis.'),
  tagged('say-as telephone', 'Vaše číslo je <say-as interpret-as="telephone">777 123 456</say-as>.'),
  tagged('say-as date dm', 'Přijdeme <say-as interpret-as="date" format="dm">14.11.</say-as>'),
  tagged('say-as characters', 'Kód je <say-as interpret-as="characters">A7B</say-as>.'),
  tagged('break 300ms', 'Sedm sedm sedm,<break time="300ms"/> jedna dva tři,<break time="300ms"/> čtyři pět šest.'),
  tagged('sub alias', 'Cena je <sub alias="včetně dé pé há">vč. DPH</sub>.'),
  tagged('phoneme ipa', 'Firma <phoneme alphabet="ipa" ph="ˈr̝ɛmɛslobot">Remeslobot</phoneme> vás zdraví.'),
];

const dir = new URL('../../data/probe/', import.meta.url);
mkdirSync(dir, { recursive: true });
for (const [index, probe] of probes.entries()) {
  const name = `${String(index + 1).padStart(2, '0')}.wav`;
  try {
    const wav = await synthesizeWav(wrapSsml(probe.fragment));
    writeFileSync(new URL(name, dir), wav);
    console.log(`${name} | ${probe.label} | ${await heardAs(wav)}`);
  } catch (error) {
    console.log(`${name} | ${probe.label} | CHYBA ${(error as Error).message}`);
  }
}
console.log(`Azure účtované znaky: ${azureBilledChars()}`);
