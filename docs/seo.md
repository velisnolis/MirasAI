# Auditoria SEO i Google Search Console

Les sis eines són de lectura. WordPress i Joomla resolen l’URL pública a partir de l’`id` del contingut. El router local afegeix `site_id`. Des d’un assistent connectat directament amb OAuth, els noms són `seo__audit`, `seo__performance`, etc.

| Eina | Exemple d’arguments | Resultat |
| --- | --- | --- |
| `seo/audit` | `{"id":7}` | Estat HTTP, títol, descripció, canònica, robots, H1, imatges sense atribut alt i enllaços buits |
| `seo/performance` | `{"days":28,"limit":20}` | Pàgines, clics, impressions, CTR en fracció i posició mitjana |
| `seo/queries` | `{"id":7,"days":28}` | Consultes per URL |
| `seo/queries` | `{"overlap":true}` | Consultes amb més d’una URL del web. Cal revisar si competeixen per la mateixa intenció |
| `seo/compare` | `{"days":28,"end_date":"2026-12-11"}` | Dos períodes consecutius iguals, mètriques i diferència de clics per pàgina |
| `seo/opportunities` | `{"days":28}` | Pèrdues de clics i oportunitats ordenades per pèrdua i impressions |
| `seo/inspect` | `{"id":7}` | Versió que Google té indexada, estat de rastreig i canòniques |

## Accés

Al panell de MirasAI, seleccioneu explícitament les eines del client i els continguts o categories permesos. Les exclusions i els permisos del CMS es mantenen. Tots els perfils delegats necessiten un `id` fins i tot per als informes. Només l’accés tècnic complet pot ometre’l per consultar tot el web o demanar `overlap`. Els perfils tècnics monitor i builder no guanyen permisos.

`seo/audit` funciona sense Google. Llegeix l’HTML anònim amb les proteccions de `site/public-fetch`. Si hi ha redirecció informa de la incidència sense atribuir la pàgina final a l’ID original. Requereix DOM i mbstring. No executa JavaScript ni visita els enllaços de la pàgina.

## Configurar Google per a un web

L’autorització de Google és independent de l’[accés OAuth del client a MirasAI](oauth.md). El servidor del web necessita PHP amb cURL i HTTPS a l’arrel del domini. L’operador pot preparar la connexió des d’un ordinador amb Node 20 o posterior.

1. Feu servir un compte de Google amb accés només a la propietat d’aquest web. El permís de lectura de Google abasta totes les propietats del compte. Qui pugui llegir el fitxer de credencials podria consultar-les fora de MirasAI.
2. Al projecte de Google Cloud, activeu Search Console API, configureu el consentiment i creeu un client OAuth d’escriptori dedicat. Descarregueu el JSON en una ubicació privada.
3. Des de l’arrel del repositori, executeu l’ordre següent amb la vostra URL HTTPS exacta, inclosa la barra final, i la propietat registrada. S’admet el prefix URL exacte o el domini corresponent, també per a www.

```sh
node scripts/search-console-connect.mjs /privat/client.json https://www.example.org/ sc-domain:example.org /privat/gsc.json
```

4. Obriu l’enllaç al mateix ordinador i aproveu només `webmasters.readonly`. El procés comprova la propietat i crea un fitxer nou amb permisos 0600. No sobreescriu fitxers. Transferiu-lo per un canal segur fora del directori públic del web, sota l’usuari del CMS. No el publiqueu ni el poseu al repositori.
5. Definiu la variable d’entorn PHP `MIRASAI_GSC_FILE` amb la ruta absoluta. També es pot definir una constant PHP amb aquest nom abans de carregar MirasAI. Verifiqueu `seo/performance` amb un ID conegut. Si apareix `search_console_unconfigured`, comproveu l’origen exacte, el propietari, els permisos, la ruta i cURL.
6. Per desconnectar Google, retireu la configuració del web, revoqueu l’accés del client dedicat al compte de Google i retireu el fitxer privat. Per retirar només un usuari de MirasAI, revoqueu la seva concessió al CMS.

## Interpretació dels informes

Es consulten dades finals de cerca web. `end_date` és inclusiva, amb hora del Pacífic. Per defecte el període acaba fa tres dies i cobreix 28 dies. S’accepten d’1 a 90 dies i d’1 a 100 resultats. Les consultes globals es limiten a l’origen HTTPS del CMS, fins i tot amb una propietat de domini. Per ID es demana l’URL exacta. Si Google atribueix les dades a una altra canònica, el resultat pot ser buit.

Les comparacions i coincidències de consultes utilitzen fins a 500 files per període. Una pàgina absent d’una mostra té diferència desconeguda (`null`). Un CTR inferior al 2 % amb 100 impressions o més i posició fins a 10, o una posició superior a 10 i fins a 20 amb almenys 50 impressions, genera un avís per revisar. Són criteris orientatius. La posició mitjana no garanteix una pàgina de resultats concreta.

Referències de Google · [Search Analytics](https://developers.google.com/webmaster-tools/v1/searchanalytics/query), [inspecció d’URL](https://developers.google.com/webmaster-tools/v1/urlInspection.index/inspect) i [OAuth per a aplicacions d’escriptori](https://developers.google.com/identity/protocols/oauth2/native-app).
