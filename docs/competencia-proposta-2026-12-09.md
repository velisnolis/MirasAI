# Proposta: què incorporem de la competència (desembre del 2026)

2026-12-09. Continua la comparació del 09/11
(`docs/wootsup-comparison-proposal-2026-11-09.md`, que cobria WootsUp 3.2).
Contrastada amb `main` a `ab25b74` (MirasAI 0.17.0) i amb la documentació
pública dels productes. No he provat cap d'aquests productes: el que se'n diu
surt de la documentació, els changelogs i els blogs.

## Límits que no canvien

- La competència és referència, no font de codi. No se'n porta res
  (NovaMira és AGPL-3.0; GMC és tancat).
- Segueixen descartats el dynamize, AnySource, la Layout Library, les imatges
  d'Unsplash i Pexels, el bastiment de pàgines i competir en «la IA et fa la
  pàgina».
- Cap eina nova se salta el model de quatre nivells: lectura, `safe_write`,
  `guarded_write` (dry-run, `if_match`, confirmació) i destructiva amb elevació.

## Què ha canviat des del 09/11

### WootsUp, MCP for YOOtheme Pro 3.3 i 3.4

- **3.3.0 (14/11):** clients MCP en línia (Mistral Le Chat i similars) es
  connecten directament al web amb una clau pròpia com a Bearer. Sis eines del
  paquet npm local (guia, llista i canvi de web, lectura d'una pàgina pública)
  no hi són disponibles. Cap eina nova.
- **3.4.0 (23-24/11), seguretat:**
  - escriure layouts demana el mateix permís que obrir el Builder
    (`core.edit` a `com_templates` amb YOOtheme 5); a Joomla, els permisos de
    mòduls, menús, categories i paperera es comproven com a l'administració;
  - les claus es desen amb hash i el fitxer de claus passa a una carpeta
    protegida;
  - la importació d'imatges només accepta els hosts que té a la llista i neteja
    els SVG;
  - les claus antigues sense propietari poden llegir però no escriure.
- Continuen amb 69 eines. La pàgina d'eines no marca cap canvi des de la 3.2.

### NovaMira 2.0.0–2.0.2 (25/11–07/12)

- **Aprovacions:** la IA puntua el risc de cada acció i, per sobre del nivell
  triat, l'acció espera fins a 24 h que una persona l'aprovi.
- **Historial de canvis de la IA:** guarda 30 dies els canvis a la base de
  dades amb el valor anterior, perquè la IA els pugui desfer. Ells mateixos diuen
  que no és una restauració exacta: no cobreix fitxers ni correus enviats.
- **Ocultació de secrets** a la sortida que veu l'agent (2.0.1), activada per
  defecte i presentada com a ajuda, no com a barrera.
- **Mode de només lectura** (1.12.9), també presentat com a «not a security
  feature».
- Atura l'escriptura si una pàgina s'ha editat a mà després que l'agent la
  llegís, o si el canvi fa desaparèixer gran part del text (1.12.7, 1.12.10).
- Continua sent només per a WordPress, sense YOOtheme.

### GMC YOOtheme MCP 0.11.x (de pagament, 35–99 €/any)

- Abans de cada escriptura desa a disc el layout que substitueix
  (`backup_file`); si la còpia falla, no escriu.
- Cerca i substitució per lots, amb dry-run per defecte.
- `yootheme_patch_menu_item`, que conserva les associacions d'idioma de Joomla
  (la 0.11.3 va corregir un error que les perdia).

### Altres

- **YOOtheme coworker:** encara no ha sortit i no té data. YOOtheme repeteix la
  xerrada al grup d'usuaris de Joomla el 10/12/2026.
- **MCP del nucli de Joomla:** «In Progress», sense versió assignada. El full
  de ruta diu que no ha de ser «super admin only».
- **WP Forged (Forged AI):** genera JSON per importar i no toca el web.

## Pla

### 1. Còpia del layout abans d'escriure i eina per restaurar-lo (prioritat)

Inspirat en l'historial de NovaMira i el `backup_file` de GMC. És el buit més
clar:

- les plantilles (opció `yootheme` a WordPress, `custom_data` a Joomla) i els
  widgets de WordPress no tenen cap historial;
- a WordPress, les pàgines tenen les revisions del CMS només si estan
  activades;
- a Joomla, els articles i els mòduls s'escriuen amb un `UPDATE` directe, que
  no passa per les versions del CMS.

El registre d'accions ja desa l'ETag d'abans i el de després, i a tots dos
hosts les eines d'element escriuen des d'un sol lloc
(`AbstractTemplateElementWriteTool`). El disseny és a
`docs/layout-snapshots.md`.

### 2. `template/audit`: fonts dinàmiques trencades

WootsUp té `repair_source_references`. Era a la fase 3 del pla del 09/11
(«bindings a fonts o camps que ja no existeixen») i no es va fer:
`YoothemeLayoutAuditor` no té cap codi per a aquest cas. Proposta: només
detectar-les; la reparació ja es pot fer amb `template/element-source-set`.

### 3. Avís de pèrdua de contingut al dry-run

Inspirat en NovaMira 1.12.7. Un avís a la previsualització quan una escriptura
fa desaparèixer gran part del text o dels elements, sobretot a
`element-replace-children` i `element-batch`. Avís, no rebuig. No he comprovat
què ensenya ara la previsualització d'aquestes eines.

### 4. Ocultar secrets a la sortida de `sandbox/execute-php`

Avui no s'oculta res: un `var_dump` de la configuració pot posar la contrasenya
de la base de dades o les claus de `wp-config.php` dins del xat. És poca feina.
Cal presentar-ho com a ajuda, no com a barrera.

### Nota per a TODO-018

WootsUp 3.4 neteja els SVG en importar imatges, i això confirma la decisió de
`mirasai/media-upload`. Cal deixar escrit que l'SVG queda fora de la llista de
tipus per defecte.

## Per vigilar

- **Permisos per eina** en lloc de `core.admin` i `manage_options`. Avui som
  més estrictes que WootsUp. Si el MCP de Joomla s'obre a usuaris que no són
  Super User, ens hi haurem d'adaptar; el primer pas és TODO-020.
- **Clients en línia connectats directament al host.** L'endpoint HTTP ja
  existeix, però aquesta via es perd el router (compilació de Style i acotament
  de secrets). Com a molt, documentar-ho.
- **Elements de menú de Joomla** (TODO-019) i **cerca i substitució per lots**:
  només amb un cas real. Les associacions d'idioma són la trampa coneguda.

## Descartat

- La cua d'aprovacions amb risc puntuat per la IA (NovaMira): contradiu el
  model de nivells, que és determinista, i la persona ja és dins del xat.
- Claus amb hash pròpies (WootsUp): fem servir els tokens de Joomla i les
  contrasenyes d'aplicació de WordPress, que gestiona el CMS.
- Bloqueig per domini (NovaMira): l'entorn es dedueix de
  `wp_get_environment_type()` i del nom del host (`RuntimeSettings`), no es desa
  a la base de dades, i un web clonat no s'emporta la marca d'staging.
- Generar layouts (Forged AI), la Layout Library, `scaffold_section`: ja estaven
  descartats.

## Fonts

- WootsUp: <https://wootsup.com/products/mcp-for-yootheme-pro/>,
  <https://wootsup.com/blog/mcp-for-yootheme-pro-3-3-online-mcp-clients/>,
  <https://wootsup.com/blog/mcp-for-yootheme-pro-3-4-security-update/>,
  <https://wootsup.com/docs/mcp/yootheme-joomla/tools/>,
  <https://wootsup.com/docs/mcp/yootheme-joomla/permissions/>,
  <https://wootsup.com/changelog?product=yt-builder-mcp>,
  <https://releases.mysites.guru/vendor/WootsUp>
- NovaMira: <https://github.com/use-novamira/novamira/releases>,
  <https://raw.githubusercontent.com/use-novamira/novamira/main/CHANGELOG.txt>,
  <https://instawp.com/novamira-review/> (InstaWP ven un producte competidor)
- GMC: <https://glama.ai/mcp/servers/cbenmrrfki>,
  <https://fuerteventuratv.net/en/cms/yootheme-mcp>
- WP Forged (ven Forged AI): <https://wpforged.com/research/the-complete-guide-to-ai-in-yootheme-pro-2026/>,
  <https://wpforged.com/research/joomla-mcp-2026/>
- El web de NovaMira (novamira.ai) va tornar 403 i no s'ha pogut llegir.
