/**
 * Strop souběžných volání: nad ním další volání čekají ve frontě, místo aby se poslala hned.
 * Zpomalí se tím jen tento kanál; ostatní požadavky mají volnou kapacitu dál.
 */
export class CallGate {
  private active = 0;
  private readonly waiting: (() => void)[] = [];

  constructor(private readonly maxConcurrent: number) {}

  async run<T>(call: () => Promise<T>): Promise<T> {
    await this.slot();
    try {
      return await call();
    } finally {
      this.active -= 1;
      this.waiting.shift()?.();
    }
  }

  private slot(): Promise<void> {
    if (this.active < this.maxConcurrent) {
      this.active += 1;

      return Promise.resolve();
    }

    return new Promise((resume) => {
      this.waiting.push(() => {
        this.active += 1;
        resume();
      });
    });
  }
}
