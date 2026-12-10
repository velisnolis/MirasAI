# Còpies de layouts abans d'escriure i restauració

2026-12-09. Disseny, versió final, després de cinc rondes de revisió de Codex
(GPT-6.2 Sol). Surt del punt 1 de `docs/competencia-proposta-2026-12-09.md`
(idea de l'historial de NovaMira 2.0 i del `backup_file` de GMC; no se'n porta
codi).

Decisions de l'Àlex (09/12):

- emmagatzematge: taula pròpia als dos hosts;
- retenció: 20 còpies per destí i un màxim de 30 dies;
- abast: tot el que reescriu un layout, en dues versions. Després de la segona
  revisió, la **v1** cobreix les eines d'element, les traduccions de plantilles
  i widgets i la restauració; la **v2** (disseny propi) cobreix les eines que
  reescriuen contingut: `content/translate`, `content/check-links` i
  `theme/extract-to-modules` (vegeu «v2»).

El contracte es limita a les eines MCP. Els scripts auxiliars del repo (per
exemple `packages/mirasai-joomla/regenerate-introtext.php`) no deixen còpia.

## Problema

Avui una escriptura confirmada de MirasAI no es pot desfer des de MirasAI:

| Host | Destí | On viu el layout | ETag de lectura (`if_match` de les eines d'element) | Historial del CMS |
| --- | --- | --- | --- | --- |
| WordPress | plantilla | opció `yootheme`, `templates[key]` | el registre de la plantilla | cap |
| WordPress | entrada o pàgina | la primera meta de `POST_LAYOUT_META_KEYS` amb layout, o el comentari a `post_content` | el layout descodificat | revisions, només si estan activades i només per a `post_content` |
| WordPress | widget del Builder | opció `widget_builderwidget`, camp `content` (JSON en text) | el registre del widget | cap |
| Joomla | plantilla | `#__extensions.custom_data`, `templates[key]` | el registre de la plantilla, ordenat | cap |
| Joomla | article | `#__content.fulltext` (+ `introtext` regenerat) | els bytes de `fulltext` | cap: `UPDATE` directe, no passa per les versions |
| Joomla | mòdul | `#__modules.content` (JSON cru o comentari) | els bytes de `content` | cap |

## Què es copia: els camps bruts que l'escriptura canvia

La còpia desa **els valors bruts dels camps que l'escriptura sobreescriu**, tal
com eren abans, i el tipus de suport (`kind`):

| Destí | `kind` | Camps copiats | Com es tornen a desar en restaurar |
| --- | --- | --- | --- |
| plantilla (tots dos hosts) | `template` | el valor descodificat de `layout` del registre | es posa al registre actual i es desa la col·lecció (`writeState` / `writeTemplates`) |
| widget (WordPress) | `widget` | el text de `content` | es posa tal qual al registre actual i es desa `widget_builderwidget` |
| entrada amb meta (WordPress) | `post_meta` | la clau de meta i el valor que en llegeix YOOtheme (`get_post_meta(..., true)`) | `update_post_meta()` amb `wp_slash()` del valor |
| entrada amb comentari (WordPress) | `post_content` | `post_content` sencer (text pla, `<!--more-->` i comentari) | `wp_update_post()` amb `wp_slash()`, sense regenerar el text pla |
| article (Joomla) | `article` | `fulltext` i `introtext` | un sol `UPDATE` amb tots dos, sense regenerar `introtext` |
| mòdul (Joomla) | `module` | `content` | `UPDATE` de `content` tal qual |

Per a cada camp es desa també si existia (`array_key_exists()` al registre,
`metadata_exists()` per a la meta), independentment de si el seu valor és
vàlid. Un camp absent es torna a suprimir en restaurar; un camp present amb un
valor buit o JSON malmès es torna a escriure amb aquell valor.

Les API de WordPress (`update_post_meta()`, `wp_update_post()`) treuen una capa
de barres inverses de l'entrada: sense `wp_slash()`, un layout amb cometes
escapades o `\n` dins d'un element HTML es corromp (el mateix tipus d'error que
F-048 a la 0.14.0). **L'escriptor d'element d'avui ja té aquest error a la
meta:** `writePostLayout()` passa el JSON a `update_post_meta()` sense
`wp_slash()` (`YoothemeWpHelper.php:385`), de manera que un layout amb barres
inverses desat en una meta queda invàlid i YOOtheme passa a llegir el comentari
de `post_content`. Es corregeix a la mateixa branca, en un commit a part.

Les eines d'element de la v1 només escriuen el suport actiu del destí (a
WordPress, la primera meta de `POST_LAYOUT_META_KEYS` amb layout, i si no el
comentari), de manera que aquests camps són tot el que canvien. Després de
restaurar es buiden les mateixes memòries cau que després d'una escriptura
d'element.

Dues garanties que no són «byte a byte»:

- **Plantilles:** els dos hosts llegeixen la col·lecció amb
  `json_decode(..., true)`, que no distingeix `{}` de `[]`. La còpia i la
  restauració fan el mateix recorregut que les escriptures d'element d'avui:
  la garantia és el mateix valor descodificat, no el mateix text JSON.
- **Meta duplicada:** si una entrada té diverses files amb la mateixa clau, es
  copia la que llegeix YOOtheme. `update_post_meta()` sense `$prev_value` ja les
  iguala avui en cada escriptura d'element; la restauració no recupera les
  altres.

La restauració **no passa pels escriptors de layout** (`writePostLayout`,
`setWidgetLayout`, `writeArticleLayout` + `regenerateArticleIntrotext`), que
recodifiquen el JSON o regeneren el text pla: escriu els camps copiats.

## Eines

### `template/snapshot-list` (lectura)

Filtre opcional per destí (`key`, `post_id`, `widget_id` a WordPress; `key`,
`article_id`, `module_id` a Joomla) i `limit`. Per a cada còpia: `snapshot_id`,
destí, `kind`, `created_at` (UTC), eina, client, `outcome`, `etag_before`,
`etag_after`, mida i `matches_current_state`: cert només si la còpia té
`outcome = written`, l'`etag_after` no és nul i és l'ETag de lectura actual del
destí, que tampoc és nul. Només vol dir que l'estat és igual, no que ningú no
l'hagi tocat. No torna el contingut. No llista les còpies de més de 30 dies.

Torna també el `restore_etag` actual de cada còpia (`null` si el destí ja no
existeix), perquè la previsualització de la restauració ja pugui portar
`if_match`: el `preview_token` d'una previsualització sense `if_match` no
serviria per a la confirmació, que sí que el porta. A WordPress, per a una
entrada, diu també de quin suport és la còpia (`post_storage`: la clau de meta o
`post_content`), llegit del començament del `payload` sense carregar-lo sencer.
És una lectura: no purga res.

### `template/snapshot-restore` (`guarded_write`)

Arguments: `snapshot_id`, `if_match`, `dry_run`, `confirm_guarded_write`.

- **`if_match` propi de la restauració (`restore_etag`).** La previsualització
  llegeix els valors bruts actuals dels camps que es sobreescriuran (els de la
  taula de dalt, per al `kind` de la còpia) i torna
  `restore_etag = sha256(JSON canònic de [kind, camps])`. La confirmació ha de
  portar aquest valor. Així el guard cobreix tot el que es trepitjarà (també
  l'`introtext` d'un article o el text pla d'una entrada) i funciona encara que
  el destí hagi perdut el layout, cas en què l'ETag de lectura no existeix. Les
  altres eines conserven els seus ETags. La confirmació el comprova dues
  vegades: abans de preparar la previsualització i, de nou, dins de `begin()`,
  sobre els camps que captura la còpia d'abans d'escriure, perquè una edició
  feta mentre es llegeix l'historial no quedi trepitjada. A WordPress, la
  petició pot tenir encara a la memòria cau el valor d'abans de l'edició, i els
  complements de memòria cau persistent no es comporten tots igual en buidar-la
  (n'hi ha que no declaren `flush_runtime` i n'hi ha que hi fan `FLUSHDB`). Per
  això, la primera comprovació desa també una empremta de les files tal com són
  a la base de dades, llegides amb `$wpdb` (l'opció, o `post_content`,
  `post_modified_gmt` i les metes de layout de l'entrada; `wp_update_post()`
  torna a desar tots els camps de l'entrada, i la data de modificació delata
  un desament de qualsevol d'ells), i `begin()` la torna a llegir i la compara. A
  més, `begin()` comprova que la còpia que la petició té a la memòria cau
  (`get_option()`, `get_post()`, `get_post_meta()`) coincideix amb aquestes
  files: l'ETag, la còpia d'abans i l'escriptura llegeixen aquesta còpia, i un
  desament d'una altra petició fet abans de prendre l'empremta seria a la base
  de dades però no a la memòria cau. No es buida cap memòria cau. Si alguna
  comprovació falla, torna `stale_etag` sense escriure i sense afegir cap fila,
  de manera que la retenció no pot purgar la còpia que es volia restaurar.
- **La previsualització diu:**
  - el destí, si encara existeix i si encara té layout;
  - `later_snapshots`: les còpies posteriors del mateix destí, amb l'eina;
  - `current_state_in_history`: si alguna còpia disponible compleix la mateixa
    condició que `matches_current_state` (si no, l'estat actual no l'ha deixat cap
    escriptura que es recordi: el Builder, una còpia ja purgada o una altra
    via);
  - `partial_restore` (plantilles i widgets): la còpia desa una empremta de la
    resta del registre (tots els camps menys `layout` o `content`, amb les
    claus ordenades); si la del registre actual és diferent, el nom, les
    condicions, l'idioma o l'estat han canviat i no tornen enrere;
  - per a una còpia de `template/translate`, la còpia desa la clau de la
    plantilla d'origen i si l'escriptura n'havia d'acotar l'idioma; si el pas 5
    ho va confirmar, un avís: la restauració no desfà aquell canvi de l'origen
    (i, si la verificació va fallar, que no se sap si es va fer);
  - el recompte d'elements per tipus, abans i després.
- **Rebutja:** una còpia que no té exactament els camps del seu `kind`, amb
  `exists` booleà, cap valor si el camp no existia i un text on la columna és
  de text (`post_content`, l'article i el mòdul de Joomla): `snapshot_unreadable`,
  abans de tocar res. Un valor d'opció o de plantilla es restaura tal com es va
  capturar, sigui del tipus que sigui (també `null`); el d'una meta ha de ser
  un text o un array (vegeu el pas 2 de l'escriptura). També rebutja una revisió de WordPress (`revision_not_writable`), una còpia vençuda (`snapshot_expired`), un destí que no existeix
  (`target_not_found`), un `if_match` que no és el `restore_etag` actual
  (`stale_etag`) i, a WordPress, una entrada on el suport de la còpia no
  tornaria a ser l'actiu després de restaurar (`storage_changed`). La regla
  segueix l'ordre de prioritat del lector (`POST_LAYOUT_META_KEYS` i, al final,
  el comentari): es rebutja només si un suport **de més prioritat** que el de
  la còpia té ara un layout vàlid. Un suport de menys prioritat no compta,
  perquè el de la còpia hi tornarà a passar per davant; tampoc compta que el
  suport de la còpia estigui ara malmès o buit (és el cas que la restauració ha
  de poder arreglar). El `restore_etag` es calcula sempre sobre els camps del
  suport de la còpia.
- Després d'escriure, rellegeix **tots** els camps restaurats i els compara amb
  la còpia (a WordPress, sense la capa de `wp_slash()`). Si un filtre del CMS
  els ha canviat, torna `write_not_persisted` amb l'`snapshot_id` de la còpia
  nova.
- Deixa còpia, com qualsevol escriptura (es pot desfer una restauració). Torna
  `new_etag` (l'ETag que dona el lector del destí després de restaurar, amb la
  mateixa regla que `etag_before`: `null` només si el lector no en dona cap),
  `old_etag` (l'ETag de l'estat que la restauració ha substituït, perquè el
  registre d'accions encadeni les escriptures) i l'`snapshot_id` de la còpia
  nova.

No hi ha `snapshot-read` a la v1.

### `template/read` amb `since` (lectura)

No és una eina de còpies, però en depèn. `template/read` amb `since` i un ETag
d'abans respon què ha canviat des d'aleshores, element per element (`changes`:
`update` amb les props que canvien, `add` amb l'element, `remove`), en lloc del
layout. El layout d'aquell ETag surt de la còpia més nova que el té com a
`etag_before`, és a dir, de l'estat just abans d'una escriptura o restauració de
MirasAI. Si `since` és l'ETag actual, respon `unchanged`. Si cap còpia
conservada no el té, com passa amb l'ETag que deixa una escriptura després d'un
desat al Builder, respon la lectura normal amb `since.found: false`. Per a
plantilles i widgets diu també `rest_changed` (nom, condicions, idioma o estat),
comparant el `rest_fingerprint` de la còpia amb l'actual. La comparació és a
`LayoutDiff`, en mirall als dos hosts; al Joomla, `template/read` només llegeix
plantilles.

## Quines escriptures deixen còpia (v1)

| Eina | Hosts | Còpia |
| --- | --- | --- |
| Totes les de `AbstractTemplateElementWriteTool` (add, update-props, delete, move, clone, batch, replace-children, source-set, source-delete) | tots dos | sí |
| `template/translate` amb `overwrite=true` sobre una plantilla existent | tots dos | sí, de la plantilla de destí |
| `template/widget-translate` amb `overwrite=true` | WordPress | sí, del widget de destí |
| `template/snapshot-restore` | tots dos | sí |
| `template/layout-init` | tots dos | no: el destí era buit per definició |
| Crear una plantilla, una traducció o un widget nous | tots dos | no: no hi havia res abans |
| `template/create`, `duplicate`, `set-status`, `move` | tots dos | no: no canvien cap layout |
| `template/style-update` | tots dos | no (Style té el seu registre de procedència) |
| `content/translate`, `content/translate-batch`, `content/check-links` amb `fix`, `theme/extract-to-modules` | — | no a la v1 (vegeu «v2») |

## Ordre de les operacions

1. Cada eina conserva la seva validació d'ara: les d'element comproven
   l'`if_match` contra l'ETag de lectura del destí; `template/translate`, contra
   la plantilla d'origen; `widget-translate`, contra el seu. La còpia no hi
   afegeix cap comprovació. Un `dry_run` no deixa còpia.
2. Just abans d'escriure (on les eines ja rellegeixen el destí), es llegeixen
   els camps bruts del destí i l'ETag que en dona el lector d'aquell destí (el
   mateix que tornen `template/read` o `template/element-list`), que és
   l'`etag_before`. És `NULL` quan el lector no en dona cap: un destí sense
   layout llegible (a Joomla, un article o un mòdul; una plantilla sense
   `layout` conserva l'ETag del registre, com el dona `template/read`, i la
   previsualització en diu `target_has_layout: false` pel layout descodificat). A WordPress, una
   revisió es rebutja aquí (`revision_not_writable`): `update_post_meta()` desa
   la meta d'una revisió a l'entrada mare, i l'escriptura canviaria la pàgina
   publicada, no el destí de la còpia. També es rebutja (`snapshot_failed`)
   una meta que no és ni un text ni un array (un enter o un booleà
   serialitzats): `update_post_meta()` la tornaria com a text i la còpia no
   podria posar-la tal com era.
3. **S'insereix la còpia** amb `outcome = pending`. Si no es pot inserir,
   l'eina no escriu i torna `snapshot_failed` amb el motiu.
4. S'escriu el destí.
5. **Es verifica que s'ha desat.** A WordPress, `update_option()` torna `false`
   tant si falla com si el valor no canvia: es rellegeix l'opció i es compara
   el registre del destí amb el que s'ha volgut escriure; per a
   `template/translate`, també la plantilla d'origen quan se n'ha acotat
   l'idioma. `wp_update_post()` ja torna `WP_Error`; a Joomla, l'`UPDATE` llança
   una excepció. Es rellegeixen els camps del destí i:
   - només compta com a canvi el layout descodificat: si el layout que es vol
     desar és el mateix que el de la còpia, l'escriptura no ha de canviar res,
     encara que el text JSON surti amb un altre format (un widget indentat que
     es desa compacte, un mòdul que passa de comentari a JSON cru);
   - si l'escriptura havia de canviar-los i continuen iguals que a la còpia,
     l'escriptura no s'ha desat: `outcome = uncertain` i error
     `write_not_persisted` amb l'`snapshot_id` (així es detecta també un
     `update_post_meta()` que torna `false`, que l'escriptor d'avui no mira);
   - si són els previstos, `outcome = written`;
   - si són diferents dels previstos per efecte d'un filtre del CMS (com ja té
     en compte `template/layout-init`), s'accepta només si el lector encara
     troba el layout **al suport que s'ha escrit** i, quan l'escriptura havia
     de canviar el layout, el layout llegit és diferent de l'anterior. Si un
     filtre ha tret el comentari del Builder, o el lector ja no troba layout,
     `outcome = uncertain` i `write_not_persisted`;
   - si el lector ja no troba layout al destí, mai no és `written`, encara que
     el layout que es volia desar fos el mateix que el de la còpia;
   - quan és `written`, `etag_after` és l'ETag del lector sobre el que s'ha
     desat, i la resposta de l'eina torna **aquest mateix valor** a
     `new_etag`, perquè el següent `if_match` encadenat coincideixi. Avui
     `new_etag` és el valor calculat abans d'escriure
     (`AbstractTemplateElementWriteTool`); el `dry_run` el continua calculant
     així;
   - a `template/translate` i `widget-translate`, a més, es rellegeix la resta
     del registre de destí (nom, idioma, condicions: la mateixa empremta que
     `partial_restore`) i, a `template/translate`, la plantilla d'origen quan
     se n'havia d'acotar l'idioma. Si alguna cosa no és com s'ha escrit,
     `outcome = uncertain` i `write_not_persisted`; l'acotament confirmat es
     desa a la còpia.
6. Purga de retenció.

**La còpia no s'esborra mai perquè l'escriptura falli.** Si el pas 4 o el 5
fallen, la còpia queda amb `outcome = uncertain` i la resposta d'error porta
l'`snapshot_id`; també quan salta una excepció després d'inserir-la
(`write_failed`), si la base de dades encara respon per marcar-la, i aquell
camí també purga. Una fallada
de la purga no fa fallar l'escriptura: la següent purga ho torna a provar. Una fallada en buidar la memòria cau o regenerar el text pla
no toca la còpia. L'ETag i l'estat són camps separats: `etag_after` pot ser
`NULL` amb `outcome = written` si el destí ha quedat sense layout llegible.

Cap de les eines de la v1 escriu dins d'una transacció de base de dades, així
que la còpia i l'escriptura fan servir la connexió normal.

## Emmagatzematge

DDL per a Joomla (`#__`) i, sense `IF NOT EXISTS`, per a `dbDelta()` a
WordPress (`{$wpdb->prefix}`; `dbDelta()` necessita el nom just després de
`CREATE TABLE`, cada camp en una línia i dos espais després de `PRIMARY KEY`):

```sql
CREATE TABLE `{prefix}mirasai_layout_snapshots` (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  storage      VARCHAR(20)  CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  target_id    VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  kind         VARCHAR(20)  CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  tool         VARCHAR(100) NOT NULL,
  client       VARCHAR(191) NOT NULL,
  user_id      BIGINT UNSIGNED NOT NULL,
  outcome      VARCHAR(10)  CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  etag_before  CHAR(64)     CHARACTER SET ascii COLLATE ascii_bin NULL,
  etag_after   CHAR(64)     CHARACTER SET ascii COLLATE ascii_bin NULL,
  rest_fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  payload      LONGTEXT     NOT NULL,
  bytes        INT UNSIGNED NOT NULL,
  created_at   DATETIME     NOT NULL,
  PRIMARY KEY  (id),
  KEY target (storage, target_id, id),
  KEY created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

Sense comentaris dins de l'SQL: `dbDelta()` reutilitza la línia sencera quan
genera un `ADD COLUMN`.

- `storage`: `template | widget | post | article | module`. `kind`:
  `template | widget | post_meta | post_content | article | module`.
  `outcome`: `pending | written | uncertain`.
- `rest_fingerprint`: l'empremta de la resta del registre per a
  `partial_restore` (només plantilles i widgets).
- `payload`: JSON amb els camps de la taula «Què es copia» i, per a cadascun,
  si existia; per a `template/translate`, també la clau de la plantilla
  d'origen i si se n'havia d'acotar l'idioma (i si es va confirmar). Es
  codifica amb `JSON_PRESERVE_ZERO_FRACTION` i, abans d'inserir-lo, es
  comprova que es descodifica exactament igual: un valor que el JSON no pot
  guardar tal qual (un objecte dins d'una meta desada com a array) torna
  `snapshot_failed` i l'escriptura no es fa. També es compara el
  `serialize()` d'abans i de després, perquè `===` no veu les referències de
  PHP que pot tenir una meta serialitzada i que el JSON perd. Així una meta
  serialitzada torna exactament com era.
- El JSON canònic de `restore_etag` i de les comparacions (`would_change`, la
  verificació d'una escriptura o d'una restauració) ordena les claus dels
  objectes sense convertir-los en llistes: `{"1":"B","0":"A"}` no és
  `["A","B"]`. Compara els valors tal com els desa el suport:
  - els camps bruts que WordPress desa amb `serialize()` (la meta i el
    `content` del widget, dins l'opció `widget_builderwidget`) es comparen pel
    seu `serialize()`, que conserva tipus, ordre de claus i objectes: `1.0` i
    `1`, `-0.0` i `0` o dues ordres de claus hi són diferents. Només `-0.0` i
    `0.0` hi són iguals, perquè `update_option()` i `update_metadata()` els
    comparen amb `===` i no escriuen. L'empremta de la resta d'un widget també
    es calcula amb `serialize()`;
  - la resta (plantilles, text) passa abans pel JSON dels escriptors, que és el
    del Builder: `1.0` i `1`, o `-0.0` i `0`, hi donen el mateix text, perquè
    l'escriptor desa `1` i `-0` i en rellegir-los surten `1` i `0`;
  - en verificar una escriptura, el layout descodificat es compara amb
    `serialize()` només si és una meta desada com a array (l'escriptor la desa
    tal qual); si no, passa pel JSON dels escriptors.
  Els escriptors, el `preview_token` i els ETags de lectura no canvien.
- `created_at`: sempre UTC, escrit i comparat des de PHP.
- Les claus són ASCII binari: l'índex `target` fa 120 bytes i dues claus que
  PHP distingeix per majúscules no es barregen. Si un `target_id` no és ASCII o
  passa de 100 caràcters, `snapshot_failed`.
- `user_id`: l'usuari del token MCP (a Joomla, el que rep `McpActionLog::setUser`,
  no la identitat de l'aplicació). `client`: el mateix que el registre
  d'accions, retallat a 191 caràcters.
- **Mida:** límit de 2 MB per còpia, i menys si `max_allowed_packet` del
  servidor no deixa marge (es llegeix un cop per petició). Per sobre,
  `snapshot_too_large` i l'escriptura no es fa.
- **Retenció:** a cada còpia nova s'esborren les d'aquell destí que passen de
  20 i les de tot el web amb més de 30 dies. Les de
  més de 30 dies tampoc es llisten ni es restauren encara que no s'hagin
  esborrat. Sense tasca programada: en un web sense escriptures, les còpies
  velles es queden a la taula fins a la següent crida.

### Creació i desinstal·lació

La taula no es crea mai durant una escriptura de layout:

- **Joomla:** el DDL (amb `IF NOT EXISTS`) va a
  `com_mirasai/admin/sql/install/mysql.sql` i a
  `sql/updates/mysql/0.18.0.sql`; `<uninstall><sql>` al manifest fa el
  `DROP TABLE`. El magatzem i la façana són a `lib_mirasai` (`Mirasai\Library\Tool`),
  com `YooThemeHelper`; el client i l'usuari els treuen de `McpActionLog`.
- **WordPress:** `dbDelta()` quan l'opció `mirasai_snapshots_schema` no
  coincideix amb la versió de l'esquema, a l'activació i a `plugins_loaded`
  (les actualitzacions automàtiques no criden el hook d'activació). La versió
  es desa només després de comprovar que la taula existeix amb les columnes
  esperades; si `dbDelta()` falla, es torna a provar al cap de 10 minuts (no a
  cada petició), o tot seguit en reactivar el plugin. Reactivar-lo també torna
  a crear la taula quan l'opció de versió hi és però la taula no (una migració
  que copia `wp_options` i se la deixa); en una activació de xarxa, la
  comprovació de la taula es fa per a cada lloc. `uninstall.php` esborra la
  taula i l'opció; en un multilloc, de cada lloc.
- **En temps d'execució**, si la taula no hi és, les escriptures que han de
  deixar còpia tornen `snapshot_failed` amb `fix` (reinstal·lar o actualitzar
  el paquet). `system/diagnose` només diu si la taula hi és
  (`yootheme.layout_snapshots.available`; a Joomla, també la comprovació
  `layout_snapshots`).

## Respostes i registre d'accions

- Tota escriptura que deixa còpia afegeix `snapshot_id` a la resposta, també a
  les d'error dels passos 4 i 5.
- `McpActionRecord` afegeix `snapshot=<id>` al destí de l'entrada, a partir de
  la resposta.

## Error trobat: la còpia de `theme/extract-to-modules` es perd

`storeThemeAreaBackup()` llegeix els `params` de l'estil, hi afegeix la còpia i
els desa; després, `replaceThemeAreaWithModulePosition()` desa els `params` que havia llegit
**abans**, amb la configuració nova, i trepitja la còpia. Es corregeix a part,
a la mateixa branca: la còpia s'afegeix als mateixos `params` que es desen.

## Proves

- `docker/test-layout-snapshots.php`, plain PHP: retenció per destí i per edat,
  còpies vençudes fora de la llista i de la restauració, `outcome = uncertain`
  quan l'escriptura falla o no es desa, `snapshot_failed` sense taula,
  `snapshot_too_large`, `restore_etag`, `matches_current_state`,
  `current_state_in_history`, `partial_restore`, `storage_changed`.
- `docker/test-joomla-layout-snapshots-live.php`: el mateix a Joomla, sobre un
  web de proves amb el paquet instal·lat (no hi ha arnès de Joomla amb stubs):
  camps vàlids, valors exactes, ETags de lectura, què compta com a escrit,
  `abandon()` i la retenció. Tot el que escriu (fixtures, còpies i les purgues
  de retenció) va dins d'una transacció que sempre es desfà, i al final
  comprova que el `custom_data` és igual byte a byte, que no queda cap fixture
  i que la taula de còpies té les mateixes files. Necessita les taules en
  InnoDB (si no, no s'executa) i, mentre dura, bloqueja les files que escriu.
  El `rollback` no desfà dues coses: els IDs d'autoincrement que han fet servir
  els inserts i el buidatge dels grups de memòria cau del Builder (també
  `page`), que fa qualsevol escriptura de MirasAI.
  Fora de `npm test`, perquè necessita Joomla.
- `docker/test-mcp-schema.php`: esquema de les dues eines a Joomla; i el mateix
  contracte de resposta als dos hosts (les classes no han de ser idèntiques).
- Webs de proves, per a cada `kind` (plantilla i widget; entrada amb meta i amb
  comentari; article; mòdul amb JSON cru i amb comentari): una escriptura
  d'element, la restauració amb els camps bruts iguals als d'abans (byte a
  byte, excepte les plantilles, on es compara el valor descodificat), amb un
  layout que porti barres inverses, cometes escapades i `$10` dins d'un element
  HTML, la restauració de la restauració, una restauració amb un canvi
  posterior fet al Builder (`stale_etag` amb el `restore_etag` antic, i bé amb el
  nou), i que el visitant veu el layout restaurat (`site/public-fetch`). A més:
  `template/translate` (també amb l'origen acotat) i `widget-translate` amb
  `overwrite` i `partial_restore`, un widget sense `content` vàlid sobreescrit i
  restaurat (el camp absent torna a desaparèixer; el camp present amb `''` o
  JSON malmès torna amb aquell valor), una meta amb barres inverses escrita
  per una eina d'element (després de la correcció continua sent el suport
  actiu), una meta de més prioritat que apareix després de la còpia
  (`storage_changed`) i una de menys prioritat (es permet), una escriptura que
  `update_post_meta()` no desa (`write_not_persisted`), destí que ha perdut el layout, destí suprimit, `dry_run` sense còpia,
  escriptura sense canvis (`update_option()` torna `false`), actualització del
  paquet sobre una instal·lació sense la taula, i desinstal·lació.

## Limitacions conegudes

Totes dues depenen de referències de PHP dins d'un valor serialitzat de
WordPress, que ni YOOtheme ni WordPress no escriuen; només hi poden arribar per
una migració o un codi propi.

- Una meta serialitzada amb una referència circular pot esgotar la memòria de
  PHP quan se'n calcula el `restore_etag`.
- Si el `content` d'un widget i un altre camp del mateix registre comparteixen
  una referència, la còpia només veu `content` i la restauració pot canviar
  tots dos camps.

## v2: eines de contingut

Fora de la v1, amb disseny propi, perquè la segona revisió hi va trobar
problemes que no tenen les eines d'element:

- **`content/translate` i `content/translate-batch`:** a Joomla s'executen dins
  d'una transacció que llegeix el destí sota bloqueig; una còpia a la mateixa
  connexió es desfaria amb el `rollback`, i caldria una connexió a part. A
  WordPress, una traducció pot reescriure `post_content` i deixar activa una
  meta anterior (que té prioritat), i hi poden conviure diverses claus de
  layout. També cal decidir quan fer còpia (només si el destí tenia layout o la
  traducció n'hi posa).
- **`content/check-links` amb `fix`** (Joomla): valida l'informe, no l'estat
  del destí.
- **`theme/extract-to-modules` amb `take_over`** (Joomla): no rep `if_match`,
  posa `access=1` i pot assignar el mòdul a totes les pàgines. Restaurar-ne
  només el `content` podria fer públic un layout que era restringit. A més, un
  error en un mòdul posterior descarta els resultats dels que ja s'han escrit.

## Fora d'abast

- **Escriptures concurrents.** Avui, a tots dos hosts, la comprovació de
  l'ETag i l'escriptura no són atòmiques, i dues plantilles o dos widgets
  comparteixen la mateixa fila (una opció o `custom_data`). És un problema que
  ja existeix i que aquest canvi no fa més gran; les còpies, a més, permeten
  recuperar un canvi trepitjat. Queda com a tasca pendent.
- Desfer canvis de Style, de l'ordre o de l'estat de les plantilles, i desfer
  creacions.
- Purga programada, comparació línia per línia, `snapshot-read`.
- Detectar que un `widget_id` s'ha reutilitzat després d'esborrar un widget: la
  previsualització mostra el destí i demana el `restore_etag`.
