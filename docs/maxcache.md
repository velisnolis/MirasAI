# MAx Cache per a Joomla

MAx Cache desa cada pàgina com un fitxer HTML que Apache serveix sense passar per PHP i que no caduca. Per saber quan una pàgina ha canviat segueix els events dels models de Joomla, i la majoria d'eines de MirasAI escriuen directament a la base de dades, sense aquests events. Per això MirasAI li demana la purga després de cada canvi.

Només afecta el host de Joomla, i cal MAx Cache 0.1.41 o posterior. Sense MAx Cache, amb el connector desactivat o amb una versió anterior, les eines responen igual que abans.

## Què fa

Quan una crida ha canviat alguna cosa que els visitants poden veure, MirasAI llança l'event `onMaxcachePurgeAll`. És la mateixa purga que el botó de l'administració: totes les pàgines i les caches de Joomla. Es fa un sol cop per crida, després de l'última escriptura, també en els lots.

La resposta ho diu a la clau `maxcache`:

| Resposta | Significat |
| --- | --- |
| `{"state":"purged","files":3}` | El visitant següent rep la pàgina nova |
| `{"state":"failed","warning":"…"}` | El canvi està desat, però els visitants poden continuar veient la versió vella. Cal purgar des de l'administració o amb `site/cache-purge` |
| sense la clau | No hi havia res a purgar, o MAx Cache no hi és |

Amb una purga fallida l'operació no es dona per errònia: el canvi ja està fet. El motiu (`reason`) pot contenir una ruta del servidor i només el rep l'accés tècnic complet.

`site/cache-purge` també buida MAx Cache i l'inclou a `purged`. Amb una versió que no es pot avisar, el deixa a `unsupported`.

## Quan purga i quan no

- **No purga:** lectures, `dry_run`, previsualitzacions, escriptures rebutjades i canvis que no canvien res.
- **Purga encara que hi hagi error** si l'eina avisa que potser ha escrit una part.
- **Esborranys:** purga, com fa MAx Cache amb els canvis fets des de Joomla.
- **`sandbox/execute-php`:** purga sempre que el codi s'executa bé. MirasAI no pot saber què ha tocat. Una purga de més fa una mica més lenta la primera visita de cada pàgina; una de menys deixa la pàgina vella per sempre.
- **`file/write`, `file/edit` i `file/delete`:** no purguen. Només escriuen a `media/mirasai/sandbox`, que Joomla no carrega. Si una pàgina fa servir un d'aquests fitxers, cal `site/cache-purge`.
- **Estils publicats des del navegador** (`/mirasai/style`): purga després de publicar.

Una eina d'un altre connector segueix les mateixes regles: si no és de lectura i no retorna `error`, `dry_run: true`, `would_change: false` ni `action: "unchanged"`, es considera que ha escrit.

## Què no cobreix

- Una CDN o un altre sistema de pàgines al davant.
- Els canvis fets fora de les eines: SQL directe, `regenerate-introtext.php` o fitxers pujats per SSH.
- WordPress, que té el seu propi pont.

## Comprovació

`php docker/test-maxcache.php` prova cada condició amb dobles de Joomla i de MAx Cache.

El 29/12/2026 es va provar en un Joomla 6.2.2 de proves amb MAx Cache 0.1.49, `mod_maxcache` i YOOtheme Pro 5.1.0-beta.4. Una pàgina se servia estàtica, MirasAI hi escrivia i un visitant la tornava a demanar. Amb MirasAI 0.28.0 rebia la pàgina vella; amb aquest canvi, la nova. Es va repetir per l'API, per la web i per `mcp-endpoint.php`, amb la cache de Joomla activada, amb lots, traduccions i accés d'editor, amb visites simultànies, amb una purga que no podia esborrar els fitxers i amb MAx Cache 0.1.40, desactivat i sense instal·lar. No es van provar en aquell lloc ni la publicació d'estils ni `sandbox/execute-php`.
