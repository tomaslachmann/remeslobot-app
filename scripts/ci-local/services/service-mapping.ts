import type { ComposeService } from '../compose.ts';
import type { Service } from '../workflow.ts';

// Služba jobu z ci.yml (`services:`) a její lokální náhrada ze služby Compose.
export type ServiceMapping = {
  // Klíč služby v ci.yml.
  name: string;
  // Služba runneru z docker/ci-local/compose.yml, která službu vidí jako Actions.
  runnerService: string;
  // Ověří, že služba Compose odpovídá službě z ci.yml; rozdíl je chyba.
  verify(service: Service, compose: Record<string, ComposeService>): void;
};
