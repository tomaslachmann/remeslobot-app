// Relé streamu rozhovoru (#219): otevřená spojení aplikací podle firmy a uživatele. Gateway
// nemá logiku ani databázi (ADR 0034): zprávu od API jen pošle spojením toho uživatele.
import type { ConversationStreamMessage } from '@remeslobot/contracts';

/** Spojení aplikace, kterým jde zpráva dál (WebSocket). */
export interface AppConnection {
  send(data: string): void;
}

export class ConversationRelay {
  private readonly connections = new Map<string, Set<AppConnection>>();

  /** Přidá spojení aplikace uživatele ve firmě; vrátí funkci, která ho odebere. */
  add(companyId: string, userId: string, connection: AppConnection): () => void {
    const key = ConversationRelay.key(companyId, userId);
    const set = this.connections.get(key) ?? new Set<AppConnection>();
    set.add(connection);
    this.connections.set(key, set);

    return () => {
      set.delete(connection);
      if (set.size === 0 && this.connections.get(key) === set) this.connections.delete(key);
    };
  }

  /** Pošle zprávu všem spojením uživatele ve firmě; vrátí, kolika spojením. */
  publish(companyId: string, userId: string, message: ConversationStreamMessage): number {
    const set = this.connections.get(ConversationRelay.key(companyId, userId));
    if (set === undefined) return 0;
    const data = JSON.stringify(message);
    for (const connection of set) connection.send(data);

    return set.size;
  }

  private static key(companyId: string, userId: string): string {
    return `${companyId.toLowerCase()}:${userId.toLowerCase()}`;
  }
}
