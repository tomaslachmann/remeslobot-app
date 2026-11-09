import { createApiClient } from '@remeslobot/contracts';
import { identifyWith } from './conversation/identify.ts';
import { log } from './logging/logger.ts';
import { createGateway } from './server.ts';

// Veřejný port (health a WebSocket aplikací) a interní port relé, který se ven nevystavuje.
const port = Number(process.env.PORT ?? 8080);
const internalPort = Number(process.env.INTERNAL_PORT ?? 8081);
// Adresa API včetně `/api` (jako `servers` v kontraktu) pro ověření aplikace přes `GET /me`;
// bez ní se aplikace nepřipojí.
const apiUrl = process.env.API_URL;
const api = apiUrl ? createApiClient(apiUrl) : undefined;

const gateway = createGateway({
  relaySecret: process.env.GATEWAY_RELAY_SECRET,
  identify: api === undefined ? undefined : identifyWith(api),
  storefront: {
    api,
    origin: process.env.STOREFRONT_ORIGIN,
    trustedProxies: Number(process.env.STOREFRONT_TRUSTED_PROXIES ?? 0) || 0,
  },
});
gateway.app.listen(port, () => {
  log.info('gateway_listening', { port });
});
gateway.internal.listen(internalPort, () => {
  log.info('relay_listening', { port: internalPort });
});
