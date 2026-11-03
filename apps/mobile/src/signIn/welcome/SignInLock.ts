/**
 * Jedno přihlášení najednou. Dvě souběžná (Apple a Google, nebo poskytovatel a telefon) by
 * sdílela ID zařízení a druhé by po `device_taken` zařízení vyměnilo pod uloženým tokenem.
 * Stav drží uvítací obrazovka v jednom zámku; tlačítka z něj jen čtou, kdo právě běží.
 */
export class SignInLock {
  private running: string | null = null;
  private readonly listeners = new Set<() => void>();

  /** Jméno právě běžícího způsobu přihlášení, nebo `null`. */
  readonly current = (): string | null => this.running;

  readonly subscribe = (listener: () => void): (() => void) => {
    this.listeners.add(listener);

    return () => this.listeners.delete(listener);
  };

  /** Spustí akci, jen když žádné jiné přihlášení neběží; jinak vrátí `null` a nic nespustí. */
  async run<T>(name: string, action: () => Promise<T>): Promise<T | null> {
    if (this.running !== null) return null;
    this.set(name);
    try {
      return await action();
    } finally {
      this.set(null);
    }
  }

  private set(name: string | null): void {
    this.running = name;
    this.listeners.forEach((listener) => listener());
  }
}
