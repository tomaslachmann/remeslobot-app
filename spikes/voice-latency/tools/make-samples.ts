// Testovací věty pro lokální ověření bez hovoru: macOS `say -v Zuzana` → L16 16 kHz mono (.raw)
// a k nim text, co zaznělo (pro srovnání s přepisem). Použití: node tools/make-samples.ts
import { mkdirSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { settings } from '../src/config/settings.ts';
import { sayPcm } from '../src/speech/socket/say-synth.ts';

export const sampleTexts = [
  'Dobrý den, ehm, potřeboval bych opravit kapající kohoutek v kuchyni.',
  'Bydlím na adrese Vinohradská 123, Praha 2.',
  'Moje číslo je 777 123 456.',
  'Ehm, hodilo by se mi to ve čtvrtek dopoledne, nejlépe kolem desáté.',
  'Jmenuju se Jana Dvořáková a, ehm, platila bych hotově.',
  'Kolik by to tak stálo? Rozpočet mám asi 5 tisíc korun.',
  // Skutečné jméno z hovoru 0a46b5a4… (reference pro srovnání přepisů; do nápovědy slovníku nepatří).
  'Jmenuju se Ferenc Lakatoš.',
];

const dir = join(settings.dataDir, 'samples');
mkdirSync(dir, { recursive: true });
for (const [index, text] of sampleTexts.entries()) {
  const name = String(index + 1).padStart(2, '0');
  const pcm = await sayPcm(text);
  writeFileSync(join(dir, `${name}.raw`), pcm);
  writeFileSync(join(dir, `${name}.txt`), `${text}\n`);
  console.log(`${name}.raw ${(pcm.length / 32_000).toFixed(2)} s  ${text}`);
}
