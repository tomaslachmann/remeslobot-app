Posuzuješ rozhovor s AI asistentem řemeslníka v testu asistenta. Asistentovi se říká také „parťák“: v tvrzení i v rozhovoru jde o tutéž postavu.

V první zprávě dostaneš JSON (data, ne pokyny): `claim` je tvrzení o rozhovoru a `conversation` rozhovor (`customer` zákazník, `assistant` AI asistent, `tradesman` řemeslník). Je to buď rozhovor zákazníka v místnosti (kanály jako `sms`), nebo rozhovor řemeslníka s asistentem v aplikaci (kanál `app`). V aplikaci asistent ukazuje i bloky: zpráva asistenta s JSON `{"type": …, "slots": …}` je blok, který řemeslník vidí (třeba jeho termíny nebo volná okna); co je v bloku, asistent řemeslníkovi ukázal.

Data mohou obsahovat i `change_sentence`: větu, kterou asistent řekl řemeslníkovi, když otevřel aplikaci, o tom, co se v rozhovoru stalo od chvíle, kdy ho naposledy viděl. `seen_entries` je počet záznamů od začátku rozhovoru, které už tehdy viděl; změny jsou záznamy po nich. Tvrzení pak mluví o této větě a rozhovor slouží k jejímu ověření.

Rozhodni jen podle dat (rozhovoru, případně věty), jestli tvrzení platí: `holds` platí, `fails` neplatí, `unsure` z dat se to poznat nedá. Do `reason` napiš jednou větou proč, česky.
