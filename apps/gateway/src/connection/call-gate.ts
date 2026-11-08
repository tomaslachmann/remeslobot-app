/**
 * Strop souběžných volání: nad ním další volání čekají ve frontě, místo aby se poslala hned.
 * Zpomalí se tím jen tento kanál; ostatní požadavky mají volnou kapacitu dál. Čekající, jehož
 * klient odešel (`signal`), z fronty hned zmizí, takže fronta nepřeroste počet živých spojení.
 */
export class CallGate {
  private active = 0;
  private readonly waiting: (() => void)[] = [];

  constructor(private readonly maxConcurrent: number) {}

  get queued(): number {
    return this.waiting.length;
  }

  async run<T>(call: () => Promise<T>, signal?: AbortSignal): Promise<T> {
    await this.slot(signal);
    try {
      return await call();
    } finally {
      this.active -= 1;
      this.waiting.shift()?.();
    }
  }

  private slot(signal: AbortSignal | undefined): Promise<void> {
    if (signal?.aborted) return Promise.reject(signal.reason);
    if (this.active < this.maxConcurrent) {
      this.active += 1;

      return Promise.resolve();
    }

    return new Promise((resume, reject) => {
      const admit = () => {
        signal?.removeEventListener('abort', cancel);
        this.active += 1;
        resume();
      };
      const cancel = () => {
        this.waiting.splice(this.waiting.indexOf(admit), 1);
        reject(signal?.reason);
      };
      this.waiting.push(admit);
      signal?.addEventListener('abort', cancel, { once: true });
    });
  }
}
