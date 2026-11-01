# AI pracuje jen přes doménové akce a vytváří koncepty

AI (v MVP diktát, později plný asistent) nemá vlastní vrstvu přístupu k datům. Volá stejné doménové akce jako UI a se stejnými oprávněními. Sama nikdy nevystavuje doklad ani nic neodesílá zákazníkovi: vytváří koncepty, které potvrdí člověk. Každá AI akce se loguje. Starý systém měl čtyři generace asistenta s vlastními gateway a tool vrstvami (OpenClaw v1 má ~29k řádků) a právě to bylo největší zdroj mrtvého a duplicitního kódu.
