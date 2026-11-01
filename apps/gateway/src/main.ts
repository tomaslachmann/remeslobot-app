import { createGateway } from './server.ts';

const port = Number(process.env.PORT ?? 8080);
createGateway().listen(port, () => {
  console.log(`gateway na portu ${port}`);
});
