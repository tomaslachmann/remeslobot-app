import { createApiClient } from '@remeslobot/contracts';
import { identifyWith } from './conversation/identify.ts';
import { createGateway } from './server.ts';

// Veřejný port (health a WebSocket aplikací) a interní port relé, který se ven nevystavuje.
const port = Number(process.env.PORT ?? 8080);
const internalPort = Number(process.env.INTERNAL_PORT ?? 8081);
// Adresa API včetně `/api` (jako `servers` v kontraktu) pro ověření aplikace přes `GET /me`;
// bez ní se aplikace nepřipojí.
const apiUrl = process.env.API_URL;

const gateway = createGateway({
  relaySecret: process.env.GATEWAY_RELAY_SECRET,
  identify: apiUrl === undefined || apiUrl === '' ? undefined : identifyWith(createApiClient(apiUrl)),
});
gateway.app.listen(port, () => {
  console.log(`gateway na portu ${port}`);
});
gateway.internal.listen(internalPort, () => {
  console.log(`interní relé na portu ${internalPort}`);
});
