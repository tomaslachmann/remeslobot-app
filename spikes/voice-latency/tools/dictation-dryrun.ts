// Spike #109: zkouška skládačky nasucho, bez sítě a bez klíčů. Vygeneruje krátké WAV (tóny + ticho), mini skript a pustí
// `dictation-run` s falešným přepisovačem (s keyterms a bez, v tichu a v hluku), pak `dictation-score`. Navíc ověří pojistku
// commitu po maxSegmentMs ve VAD OpenAI. Výstup jde do data/dryrun/ (gitignorováno). Použití: node --no-warnings tools/dictation-dryrun.ts
import { execFile } from 'node:child_process';
import { mkdirSync, rmSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { promisify } from 'node:util';
import { fileURLToPath } from 'node:url';
import { settings } from '../src/config/settings.ts';
import { TurnVad } from '../src/stt/openai/turn-vad.ts';

const run = promisify(execFile);
const root = fileURLToPath(new URL('..', import.meta.url));
const dir = join(settings.dataDir, 'dryrun');
rmSync(dir, { recursive: true, force: true });
mkdirSync(dir, { recursive: true });

const RATE = 16_000;
const tone = (seconds: number): Buffer => {
  const out = Buffer.alloc(Math.round(seconds * RATE) * 2);
  for (let i = 0; i < out.length / 2; i++) out.writeInt16LE(Math.round(9000 * Math.sin((2 * Math.PI * 220 * i) / RATE)), i * 2);
  return out;
};
const silence = (seconds: number): Buffer => Buffer.alloc(Math.round(seconds * RATE) * 2);
function wav(pcm: Buffer): Buffer {
  const header = Buffer.alloc(44);
  header.write('RIFF', 0);
  header.writeUInt32LE(36 + pcm.length, 4);
  header.write('WAVEfmt ', 8);
  header.writeUInt32LE(16, 16);
  header.writeUInt16LE(1, 20);
  header.writeUInt16LE(1, 22);
  header.writeUInt32LE(RATE, 24);
  header.writeUInt32LE(RATE * 2, 28);
  header.writeUInt16LE(2, 32);
  header.writeUInt16LE(16, 34);
  header.write('data', 36);
  header.writeUInt32LE(pcm.length, 40);
  return Buffer.concat([header, pcm]);
}

// 1. Pojistka commitu: 15 s souvislého tónu s limitem 10 s dá dva segmenty, bez limitu jeden.
function segmentsOf(maxSegmentMs: number): number {
  let ended = 0;
  const vad = new TurnVad(700, { started: () => {}, speech: () => {}, ended: () => ended++ }, maxSegmentMs);
  vad.push(Buffer.concat([silence(0.5), tone(15), silence(1.5)]));
  return ended;
}
const withCap = segmentsOf(10_000);
const withoutCap = segmentsOf(0);
console.log(`VAD pojistka: s limitem 10 s ${withCap} segmenty, bez limitu ${withoutCap}`);
if (withCap !== 2 || withoutCap !== 1) throw new Error('Pojistka maxSegmentMs ve VAD nefunguje podle očekávání');

// 2. Mini skript (stejný formát jako docs/research/dictation-stt-scripts.md) a nahrávky: 3 segmenty po 8 slovech.
const scripts = `## 01: Zkouška nasucho

- **Prostředí:** ticho

**Text**

> Faktura pro paní Horákovou, hodina a půl práce. (pauza)
> Baterie čtrnáct set korun, sifon dvě stě osmdesát. (pauza)
> Doprava tři sta padesát korun, splatnost čtrnáct dní.

**Keyterms:** půl, dvě stě

**Schválně mimo keyterms:** doprava

**Entity**

- Horákovou
- hodina a půl | 1,5 hodiny
- čtrnáct set | 1400 | 1 400
- dvě stě osmdesát | 280
- tři sta padesát | 350
- čtrnáct dní | 14 dní

---
`;
const scriptsFile = join(dir, 'scripts.md');
writeFileSync(scriptsFile, scripts);
const burst = Buffer.concat([silence(0.5), tone(3), silence(1), tone(3), silence(1), tone(3), silence(1)]);
const files = ['01-ticho-iphone-m1-p1', '01-hluk-iphone-m1-p1'].map((name) => {
  const path = join(dir, `${name}.wav`);
  writeFileSync(path, wav(burst));
  return path;
});

// 3. Běhy v reálném čase (paralelně, každý ~19 s): s keyterms a bez, v tichu a v hluku.
await Promise.all(
  files.flatMap((file) =>
    [false, true].map(async (keyterms) => {
      const args = ['--no-warnings', 'tools/dictation-run.ts', file, '--candidate', 'fake', '--scripts', scriptsFile, '--out', join(dir, `${file.split('/').pop()}-${keyterms ? 'kw' : 'nokw'}.jsonl`)];
      const { stdout } = await run('node', keyterms ? [...args, '--keyterms'] : args, { cwd: root });
      console.log(stdout.trim());
    }),
  ),
);

// 4. Vyhodnocení.
const { stdout } = await run('node', ['--no-warnings', 'report/dictation-score.ts', dir, '--scripts', scriptsFile, '--out', join(dir, 'vysledky.md')], { cwd: root, maxBuffer: 10_000_000 });
console.log(stdout);
