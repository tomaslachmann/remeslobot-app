import { once } from 'node:events';
import { createServer, type IncomingMessage, type ServerResponse } from 'node:http';
import { heardSentence, type ApiClient } from '@remeslobot/contracts';
import { log } from '../../logging/logger.ts';
import { attachCallMedia } from '../media/socket.ts';
import type { Telephony } from '../telephony/telephony.ts';
import { SpeechFailed, type SpeechSynthesizer, type SpeechUsage } from '../synthesis/speech.ts';
import type { ReportSpeech } from './spend.ts';

const route = /^\/companies\/([a-f0-9-]{36})\/speech\/([a-f0-9-]{36})\.wav$/i;
/** Technické meze jednoho přečtení (zaseknutá syntéza), ne strop útraty. */
const maxText = 2000;
const maxSeconds = 120;
const apiTimeoutMs = 5_000;
const readingTimeoutMs = 135_000;

type Reading = { entry: string; cancel: AbortController };

/**
 * Řeč k uložené odpovědi pro aplikaci (#2446): `GET /companies/{firma}/speech/{záznam}.wav` s tokenem
 * řemeslníka. Co se smí přečíst a jakým hlasem, rozhodne API jedním dotazem; služba text jen převede.
 */
export function voiceServer(api: ApiClient, synthesize: SpeechSynthesizer, sampleRate: number, report: ReportSpeech, phone?: Telephony) {
  const bytesPerSecond = sampleRate * 2;
  const readings = new Map<string, Reading>();

  async function serve(req: IncomingMessage, res: ServerResponse, cancel: AbortController) {
    res.setHeader('Cache-Control', 'private, no-store');
    const end = (status: number) => { res.writeHead(status).end(); };
    if (req.method === 'GET' && req.url === '/health') return end(200);
    if (phone && req.url?.startsWith('/phone/')) return phone(req, res, reserve);
    const match = route.exec(req.url ?? '');
    if (req.method !== 'GET' || !match) return end(404);
    const [company, entry] = [match[1]!, match[2]!.toLowerCase()];
    const authorization = req.headers.authorization;
    if (!authorization?.startsWith('Bearer ')) return end(401);
    const signal = AbortSignal.any([cancel.signal, AbortSignal.timeout(readingTimeoutMs)]);

    const answer = await api.GET('/companies/{company}/conversation/entries/{entry}/speech', {
      params: { path: { company, entry } }, headers: { Authorization: authorization },
      signal: AbortSignal.any([signal, AbortSignal.timeout(apiTimeoutMs)]),
    }).catch((error: unknown) => {
      if (cancel.signal.aborted) throw error;
      // Nedostupné API se v logu nesmí tvářit jako selhání hlasu.
      log.error('speech_api_failed', { error });
    });
    if (!answer) return end(502);
    const { data, response } = answer;
    if (!data) {
      // 422 je úsporný režim firmy (#2471, #2475), ne porucha.
      if ([401, 403, 404, 422].includes(response.status)) return end(response.status);
      log.error('speech_api_failed', { status: response.status });
      return end(502);
    }
    const text = heardSentence(data.text);
    if (!text || text.length > maxText) return end(422);

    const running = readings.get(data.user_id);
    // Druhý dotaz na totéž přečtení posílá přehrávač; jak mu odpovídat, rozhodne spike dopravy (#2446).
    if (running?.entry === entry) return end(429);
    running?.cancel.abort();
    const reading: Reading = { entry, cancel };
    readings.set(data.user_id, reading);
    const started = Math.floor(Date.now() / 1000);
    let bytes = 0;
    let complete = false;
    let usage: SpeechUsage | undefined;
    try {
      for await (const frame of synthesize({ text, voice: data.voice, language: data.language, sampleRate, signal, observe: (reported) => { usage = reported; } })) {
        if (!frame.length) continue;
        const first = bytes === 0;
        // Zaplacený je i rámec, který už telefonu neodejde.
        bytes += frame.length;
        signal.throwIfAborted();
        if (bytes > maxSeconds * bytesPerSecond) throw new SpeechFailed('speech_failed');
        if (first) {
          res.writeHead(200, { 'Content-Type': 'audio/wav', 'X-Accel-Buffering': 'no', 'Accept-Ranges': 'none' });
          res.write(waveHeader(sampleRate));
        }
        if (!res.write(frame)) await once(res, 'drain', { signal });
      }
      if (!bytes) throw new SpeechFailed('speech_failed');
      complete = true;
      res.end();
    } finally {
      if (readings.get(data.user_id) === reading) readings.delete(data.user_id);
      if (bytes || usage) {
        log.info('speech_synthesized', { seconds: bytes / bytesPerSecond, complete, ...usage });
        // Nečekáme na účetnictví při ukončení streamu a odpojení telefonu výkaz nezruší.
        void report(company, started, Math.round(bytes / bytesPerSecond * 1000), usage);
      }
    }
  }

  const server = createServer((req, res) => {
    const cancel = new AbortController();
    res.once('close', () => cancel.abort());
    void serve(req, res, cancel).catch((error: unknown) => {
      // Odpojený telefon ani přečtení nahrazené novým není chyba.
      if (!cancel.signal.aborted) {
        if (error instanceof SpeechFailed) log.error(error.event, { status: error.status, error });
        else log.error('speech_failed', { error });
      }
      if (res.destroyed) return;
      if (res.headersSent) res.destroy();
      else res.writeHead(502).end();
    });
  });
  const reserve = attachCallMedia(server);
  return server;
}

/** Průběžný WAV pro přehrávač aplikace (varianta V1 #2446). Velikost dat při prvním rámci ještě není známá. */
function waveHeader(sampleRate: number) {
  const header = Buffer.alloc(44);
  header.write('RIFF');
  header.writeUInt32LE(0xffffffff, 4);
  header.write('WAVEfmt ', 8);
  header.writeUInt32LE(16, 16);
  header.writeUInt16LE(1, 20);
  header.writeUInt16LE(1, 22);
  header.writeUInt32LE(sampleRate, 24);
  header.writeUInt32LE(sampleRate * 2, 28);
  header.writeUInt16LE(2, 32);
  header.writeUInt16LE(16, 34);
  header.write('data', 36);
  header.writeUInt32LE(0xffffffff, 40);
  return header;
}
