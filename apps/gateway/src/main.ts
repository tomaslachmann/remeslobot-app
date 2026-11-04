import { createApiClient } from '@remeslobot/contracts';
import { identifyWith } from './conversation/app-socket.ts';
import { createGateway } from './server.ts';

const port = Number(process.env.PORT ?? 8080);
// Adresa API včetně `/api` (jako `servers` v kontraktu) pro ověření aplikace přes `GET /me`;
// bez ní se aplikace nepřipojí.
const apiUrl = process.env.API_URL;

createGateway({
  relaySecret: process.env.GATEWAY_RELAY_SECRET,
  identify: apiUrl === undefined || apiUrl === '' ? undefined : identifyWith(createApiClient(apiUrl)),
}).listen(port, () => {
  console.log(`gateway na portu ${port}`);
});
