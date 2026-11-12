// Testovací klient ze s2s (tools/ws-client.ts, jen čtení) nad tímto spikem: port 8790, data/ a deník google-*.
// Použití: node tools/client.ts gemini [ticho po Báře, ms] [short|job|r|barge|long] [barge=mai&tools=customer…]
import '../src/config/env.ts';

await import('../../voice-s2s/tools/ws-client.ts');
