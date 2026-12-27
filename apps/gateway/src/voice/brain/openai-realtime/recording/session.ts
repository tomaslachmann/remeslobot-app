import { WebSocket } from 'ws';
import { redact } from './redact.ts';

/** Událost v tom tvaru, v jakém jde po drátě. */
export type WireEvent = { type: string; [key: string]: any };
/** Řádek nahrávky: `at` jsou milisekundy od otevření, `step` krok scénáře. */
export type RecordedLine = { at: number; step: string; dir: 'in' | 'out'; event: Record<string, unknown> };
export type Limits = { durationMs: number; responses: number };

/** Jediná chyba, jejíž text smí do veřejného logu běhu: skládáme ho sami. */
export class RecordingError extends Error {}

/** Kódy chyb serveru, které smí do logu; cokoli jiného by mohlo nést údaje o účtu. */
const knownCodes: ReadonlySet<unknown> = new Set([
  'invalid_request_error', 'invalid_value', 'invalid_type', 'missing_required_parameter', 'unknown_parameter',
  'invalid_api_key', 'model_not_found', 'insufficient_quota', 'rate_limit_exceeded', 'session_expired', 'server_error',
  'conversation_already_has_active_response',
]);

type Waiter = { match(event: WireEvent): boolean; resolve(event: WireEvent): void; reject(error: Error): void };

export type RecordingSession = {
  /** Další krok scénáře; `received` pak hledá jen v událostech od jeho začátku. */
  step(name: string): void;
  /** `mayFail` = chyba k téhle události je součást scénáře. Jiná chyba serveru nahrávání ukončí. */
  send(event: WireEvent, options?: { mayFail: boolean }): string;
  /** První odpovídající událost kroku, ať už přišla, nebo teprve přijde. */
  received(match: (event: WireEvent) => boolean): Promise<WireEvent>;
  /** Přijaté události kroku i se zvukem. */
  events(): readonly WireEvent[];
  readonly lines: readonly RecordedLine[];
  close(): void;
};

/** Otevře relaci a zapisuje ji už očištěnou. Po stropu času nebo odpovědí spojení ukončí a všechno čekání selže. */
export function openRecording(url: string, apiKey: string, limits: Limits): RecordingSession {
  const socket = new WebSocket(url, { headers: { Authorization: `Bearer ${apiKey}` }, handshakeTimeout: 10_000 });
  const startedAt = Date.now();
  const lines: RecordedLine[] = [];
  const tolerated = new Set<string>();
  let events: WireEvent[] = [];
  let waiters: Waiter[] = [];
  let step = '';
  let sent = 0;
  let responses = 0;
  let ended: RecordingError | undefined;

  const deadline = setTimeout(() => end(`překročen strop ${limits.durationMs} ms`), limits.durationMs);
  // Do veřejného logu běhu jde jen druh chyby, zpráva by mohla nést údaje o účtu.
  socket.on('error', (error: NodeJS.ErrnoException) => end(`spojení selhalo (${error.code ?? error.name})`));
  socket.on('unexpected-response', (_request, response) => end(`spojení odmítnuto (HTTP ${response.statusCode})`));
  socket.on('close', (code) => end(`spojení zavřeno (${code})`));
  socket.on('message', (data, isBinary) => {
    // Po konci může ještě dojít, co už bylo na cestě.
    if (ended) return;
    try {
      const event = JSON.parse(isBinary ? '' : data.toString());
      if (typeof event?.type !== 'string') throw new TypeError();
      receive(event);
    } catch {
      // Neošetřená výjimka by vypsala obsah zprávy a nahrávka by se nezapsala.
      end('neplatná zpráva');
    }
  });

  function end(reason: string): void {
    if (ended) return;
    ended = new RecordingError(`Krok ${step}: ${reason}`);
    clearTimeout(deadline);
    for (const waiter of waiters.splice(0)) waiter.reject(ended);
    socket.terminate();
  }

  function write(dir: RecordedLine['dir'], event: WireEvent): void {
    lines.push({ at: Date.now() - startedAt, step, dir, event: redact(event, apiKey) });
  }

  function receive(event: WireEvent): void {
    write('in', event);
    events.push(event);
    if (event.type === 'error' && !tolerated.has(event.error?.event_id)) {
      const code = [event.error?.code, event.error?.type].find((candidate) => knownCodes.has(candidate));
      end(code ? `chyba serveru (${code})` : 'neznámá chyba serveru');
      return;
    }
    // Odpověď umí po promluvě vytvořit i server, strop proto počítá vzniklé odpovědi, ne odeslané povely.
    if (event.type === 'response.created' && ++responses > limits.responses) {
      end(`překročen strop ${limits.responses} odpovědí`);
      return;
    }
    waiters = waiters.filter((waiter) => {
      if (!waiter.match(event)) return true;
      waiter.resolve(event);
      return false;
    });
  }

  return {
    lines,
    step(name) {
      step = name;
      events = [];
    },
    send(event, options) {
      if (ended) throw ended;
      const eventId = `evt_client_${++sent}`;
      const body = { ...event, event_id: eventId };
      if (options?.mayFail) tolerated.add(eventId);
      write('out', body);
      socket.send(JSON.stringify(body));
      return eventId;
    },
    received(match) {
      const earlier = events.find(match);
      if (earlier) return Promise.resolve(earlier);
      if (ended) return Promise.reject(ended);
      return new Promise((resolve, reject) => waiters.push({ match, resolve, reject }));
    },
    events: () => events,
    close() {
      end('zavřeno');
    },
  };
}
