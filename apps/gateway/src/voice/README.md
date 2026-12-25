# Hlas v rozhovoru (#2446)

Lokálně nastav v kořenovém .env VOICE_CREDENTIALS_FILE na absolutní cestu k JSON servisního účtu mimo repo. Spusť `docker compose --profile voice up -d voice` vedle běžícího API. GET /health ověřuje proces. Syntéza přes Google v EU je placená.

Mobil s EXPO_PUBLIC_VOICE_URL volá GET /companies/{company}/speech/{seq}/{entry}.wav s hlavičkou Authorization aplikace. Na simulátoru iOS je adresa http://localhost:8082. Na zařízení použij HTTPS proxy bez bufferování, ukládání a logování URL nebo hlaviček. Zachovej zrušení při odpojení. K adrese se nepřidává text ani token.

Služba ověří členství a načte jeden uložený záznam z rozhovoru uživatele přes stávající API. Do syntézy jde jen čitelný text odpovědi. Prozatím je vybraný hlas Kore pouze pro Báru. Bez dostupného hlasu zůstává text.

Vývojová varianta V1 posílá průběžný WAV bez známé velikosti. Před nasazením ověř na iOS i Androidu čas prvního zvuku, přerušení a nové přehrání. Ověř také výslovnost částek. Omezení pro jeden proces jsou 2 000 znaků, 120 s na přehrání a 600 s za den UTC na uživatele. Restart počítadlo vynuluje. Před pilotem zbývá trvalé účtování, společné limity, ověření nativní dopravy a výběr dalších hlasů. Mikrofon čeká na #282.
