# TODOS — MirasAI

## Pendents

### ~~TODO-001: Investigar API interna YOOtheme Pro 5~~ ✅ DONE
- **Completat:** 2026-03-21. Resultats a `~/.gstack/projects/movamiraai/yootheme5-api-research.md`
- **Findings:** Articles: `#__content.fulltext` (`<!-- JSON -->`). Storage: `#__extensions.custom_data`. Template: `#__template_styles.params`. Builder: `YOOtheme\Builder::load()/render()`.

### ~~TODO-002: Definir MCP capabilities subset~~ ✅ DONE
- **Completat:** 2026-03-22. Documentat a `README.md`
- **Findings:** MirasAI implementa `initialize`, `tools/list`, `tools/call` i `ping`. No implementa resources, prompts, sampling ni roots.
- **Extra:** Documentat també el workflow de migració de menús YOOtheme a `mod_menu` multiidioma (`navbar` + `dialog-mobile`).

### ~~TODO-003: Configurar entorn Docker per tests d'integració~~ ✅ DONE
- **What:** Crear `docker-compose.yml` amb Joomla 5 + MySQL + YOOtheme Pro.
- **Why:** L'estratègia de test (PHPUnit unit + integració) requereix un Joomla real.
- **Pros:** Tests fiables, CI/CD possible, reproducció consistent entre màquines.
- **Cons:** Setup inicial (~1h amb CC). YOOtheme Pro necessita llicència.
- **Context:** Joomla té imatge Docker oficial (`joomla:5`). YOOtheme Pro es pot instal·lar via volume mount.
- **Completat:** 2026-03-22. Validat end-to-end en una VM Debian + Docker a Proxmox amb `./docker/bootstrap-lab.sh` i `./docker/smoke.sh`.
- **Findings:** El laboratori funciona amb `mysql:8.4`, `joomla:5-apache`, YOOtheme Pro i el runtime MCP de MirasAI. En entorns ISP espanyols afectats pel bloqueig de Cloudflare R2 pot caldre WARP o equivalent per permetre `docker pull`.
- **Extra:** `com_mirasai` queda com a instal·lació opcional/best effort al bootstrap; el runtime de proves depèn de `lib_mirasai` + plugins MCP.
- **Depends on:** Llicència YOOtheme Pro.
- **Added:** 2026-03-21 via /plan-eng-review

### ~~TODO-004: Suport multiidioma per templates YOOtheme~~ ✅ DONE
- **Completat:** 2026-03-22. Implementat als tools MCP i validat en un web de client.
- **Findings:** `template/list`, `template/read` i `template/translate` ja permeten auditar, llegir i duplicar/traduir templates per idioma.
- **Extra:** `content/audit-multilingual` detecta templates amb text fix compartit, variants per idioma faltants i casos dinàmics purs amb `lang=all`.
- **Context:** Els templates es llegeixen de `#__extensions.custom_data.templates`; el filtre d'idioma viu a `query.lang` i el layout a `layout`.

### ~~TODO-006: Phase 4 — Integration tests per theme/extract-to-modules~~ ✅ DONE
- **Completat:** 2026-03-23. Script a `docker/test-extract-to-modules.sh`.
- **Cobertura:** 6 escenaris del pla Codex:
  1. Single YOOtheme style — extracció normal amb traduccions
  2. Múltiples template_styles — resolució per id explícit i fallback a l'actiu
  3. Mòdul preexistent no-MirasAI — detecció de conflicte sense force
  4. Re-run idempotent — reusa mòduls existents (modules_reused >= 2)
  5. dry_run — cap mutació a DB
  6. replace_theme_area=false — crea mòduls però no modifica l'àrea del tema
- **Integració:** `smoke.sh` crida el test suite amb `RUN_INTEGRATION=1`.
- **Depends on:** Docker lab funcionant (bootstrap-lab.sh).
- **Added:** 2026-03-23

### TODO-007: Subprocess isolation per sandbox/execute-php (P2)
- **What:** Implementar execució de codi PHP en un subprocess dedicat (via `proc_open`) en lloc de `eval()` in-process.
- **Why:** L'execució in-process amb `eval()` pot corrompre l'estat de la request actual (sessions, output buffers, connexions DB) en cas de fatal error. A més, `set_time_limit` pot ser bypassat per codi avaluat.
- **Pros:** Aïllament real, timeouts fiables via `pcntl_alarm`, protecció contra OOM i stack overflow.
- **Cons:** Overhead de crear un subprocess per cada execució, requereix `pcntl` extension, complexitat addicional.
- **Context:** v1 utilitza `eval()` + `set_time_limit(30)` + `register_shutdown_function` com a mesura acceptable. Aquest TODO captura la millora per a v2.
- **Depends on:** Ús real que validi la necessitat vs el cost.
- **Added:** 2026-03-23 via /plan-eng-review

### ~~TODO-008: Extension adapter API (P2)~~ ✅ DONE (v0.4.0)
- **What:** Permetre que extensions de tercers registrin eines MCP pròpies a través d'una API d'adaptadors.
- **Implemented:** `ToolProviderInterface` + `MirasaiCollectToolsEvent` + `plg_mirasai_yootheme` com a primera implementació de referència.
- **Done:** 2026-03-25 via plugin architecture refactor

### TODO-009: MCP resources (P3)
- **What:** Exposar estat de Joomla com a recursos subscriptibles del protocol MCP (resources/list, resources/read).
- **Why:** Permet als agents subscriure's a canvis en lloc de fer polling.
- **Pros:** Eficiència, UX millor per a agents que monitoritzen estat.
- **Cons:** Complexitat de protocol, SSE/streaming requerit.
- **Context:** Decidit al CEO review com a DEFERRED — tools cobreixen el 80/20, resources és follow-up.
- **Depends on:** MCP v1 estable amb les 23 eines actuals.
- **Added:** 2026-03-23 via /plan-ceo-review

### TODO-010: Per-tool risk tiers per elevation (P3)
- **What:** Implementar nivells de risc diferenciats per a cada eina destructiva dins del sistema d'elevació.
- **Why:** `sandbox/execute-php` (eval()) pot corrompre estat del procés, connexions DB, i sessions — risc molt més alt que `file/write` que opera dins del sandbox. El gate uniforme actual tracta tots els tools destructius igual.
- **Pros:** Controls més granulars (e.g., eval podria requerir confirmació addicional o durada més curta), millor model de seguretat.
- **Cons:** Complexitat addicional al UX d'activació, més opcions per l'admin.
- **Context:** Identificat pel review independent de Codex durant l'eng review de Smart Sudo. v1 usa un gate uniforme — acceptable per single-admin. v2 podria afegir risk tiers amb controls específics per nivell.
- **Depends on:** Smart Sudo v1 implementat i ús real que validi la necessitat.
- **Added:** 2026-03-24 via /plan-eng-review (Codex finding)

### TODO-011: Crear DESIGN.md via /design-consultation (P3)
- **What:** Definir un design system compartit per tots els admin views de MirasAI (dashboard, elevation, futurs).
- **Why:** El dashboard i l'elevation view usen convencions implícites de Bootstrap 5. Un DESIGN.md formal unificaria tokens de color, tipografia, espaiat i vocabulari de components.
- **Pros:** Consistència visual entre views, referència per a implementadors, base per a /design-review.
- **Cons:** Esforç de creació (~30 min amb /design-consultation). Pot ser prematur amb només 2 views.
- **Context:** Detectat al design review de Smart Sudo. L'elevation view defineix tokens inline (`--mirasai-elevation-*`) que podrien promoure's a sistema compartit.
- **Depends on:** Smart Sudo v1 implementat (2 admin views existents com a base).
- **Added:** 2026-03-24 via /plan-design-review

### ~~TODO-012: Dashboard admin — redisseny complet amb decisions de design review (P1)~~ ✅ DONE
- **What:** Redissenyar el dashboard de `com_mirasai` per reflectir l'estat real del sistema amb jerarquia visual intencionada.
- **Why:** Ara mateix mostra v0.1.0 (hauria de ser v0.4.0), només 10 tools hardcodejades (hauria de ser 25), i les descripcions són en català i estàtiques. El layout és 5 cards apilades sense jerarquia — triga 3 hard rejections de disseny (card grid genèric, cards sense interacció, stacked cards).
- **Subtasques:**
  1. **Versió centralitzada:** Definir `MIRASAI_VERSION` com a constant PHP a `lib_mirasai`. Dashboard i `McpHandler::handleInitialize()` la llegeixen d'allà.
  2. **Tools dinàmiques:** El dashboard crida `ToolRegistry::buildDefault()` per llistar totes les tools amb les seves descripcions MCP reals (truncades a ~100 chars). Zero manteniment de descripcions duplicades.
  3. **Diferenciar core vs addon:** Columna/badge que indica l'origen de cada tool (requereix TODO-013).
  4. **Secció Addons:** Llista de plugins del grup `mirasai` amb toggle, tool count, i link a gestió de plugins Joomla (TODO-014).
  5. **Explicació `*` a traduccions:** Tooltip/nota per `language = '*'` (articles sense idioma assignat).
  6. **Status badge core-only:** El badge ACTIU/INACTIU comprova només core extensions (lib_mirasai, plg_system_mirasai, plg_webservices_mirasai). Addons es mostren a la seva secció.
  7. **i18n:** Totes les strings amb `Text::_('COM_MIRASAI_...')`. Dashboard ha de ser traduïble. Distribuir només `en-GB.com_mirasai.ini`. La comunitat pot traduir via Joomla language overrides.
  8. **Fix extensions query:** La query actual (`element = 'mirasai' OR element = 'com_mirasai'`) no troba les extensions correctes. Cal filtrar per `(type='library' AND element='mirasai') OR (type='plugin' AND folder='system' AND element='mirasai') OR (type='plugin' AND folder='webservices' AND element='mirasai') OR (type='component' AND element='com_mirasai')` per core. Addons: `type='plugin' AND folder='mirasai'`.
  9. **toToolSummaryList():** Usar el nou mètode de TODO-013 per obtenir la llista de tools sense instanciar-les.
- **Design Decisions (review 2026-03-27):**
  - **Layout:** Banner d'estat full-width a dalt (no card) → Sistema+Traduccions en 2 columnes → Tools agrupades per domini → Addons com a secció separada.
  - **Banner d'estat:** Full-width, prominent. Mostra: versió, badge ACTIU/INACTIU, endpoint amb copy, resum (N tools · N idiomes · Elevation: ON/OFF).
  - **Tools agrupades:** Per domini (`content/*`, `template/*`, `theme/*`, `menu/*`, `system/*`, `sandbox/*`, `file/*`, `db/*`, `elevation/*`). Cada grup mostra: nom tool en `<code>`, descripció MCP truncada, badge core/addon, indicador 🔴 si destructiu.
  - **Empty states:** Cada secció té un empty state amb missatge càlid i CTA (ex: "No articles yet. Create content →", "No addons installed. Browse addons →").
  - **Onboarding:** Bloc col·lapsable a la primera visita: 3 passos (habilitar plugins, copiar endpoint, crear API token). Es detecta amb `localStorage` o paràmetre de sessió.
  - **Curl example:** Dins `<details>` col·lapsable sota les tools. Visible per qui el necessiti, ocult per defecte.
  - **Anti-slop rules:** Màxim 3 colors de badge (success=actiu, secondary=inactiu, warning=alerta). Sense icones decoratives. Copy d'utilitat (no aspiracional). Cards només per addons (perquè són interactius). Estil nadiu Joomla Bootstrap 5.
  - **Responsive:** Bootstrap responsive per defecte. Mobile: banner compacte, columnes stacked, tools taula responsiva.
  - **A11y:** ARIA landmarks (banner=status, main=tools, complementary=addons). Copy button accessible. Addon toggles focusables.
  - **CSS tokens:** Reusar els tokens de l'Elevation view com a base compartida, promoure a namespace `--mirasai-*`.
  - **Mockup ASCII del layout objectiu:**
    ```
    ┌──────────────────────────────────────────────────────┐
    │  ⚡ MirasAI v0.4.0                      ACTIU  🟢   │
    │  Endpoint: https://...api/v1/mirasai/mcp    [Copy]  │
    │  25 tools · 3 idiomes · Elevation: OFF              │
    └──────────────────────────────────────────────────────┘
    ┌──────────────┐  ┌──────────────────────────────────┐
    │  SISTEMA     │  │  TRADUCCIONS                     │
    │  Joomla 6.0  │  │  ca-ES ████ 9 (8 YT)            │
    │  PHP 8.4     │  │  en-GB ████ 9 (8 YT)            │
    │  YOOtheme 5  │  │  es-ES ████ 9 (8 YT)            │
    └──────────────┘  └──────────────────────────────────┘
    ┌──────────────────────────────────────────────────────┐
    │  TOOLS (25)                   [Core ▾] [Addon ▾]    │
    │  CONTENT (6) ─────────────────────────────── Core   │
    │  ├ content/list     Lists articles with...          │
    │  ├ content/read     Reads a single article...       │
    │  ├ content/translate Creates or updates...    🔴    │
    │  └ ...                                              │
    │  YOOTHEME (5) ───────────── plg_mirasai_yootheme   │
    │  ├ theme/extract    Extracts a YOOtheme...   🔴    │
    │  └ ...                                              │
    └──────────────────────────────────────────────────────┘
    ┌──────────────────────────────────────────────────────┐
    │  ADDONS                    [Manage plugins →]       │
    │  ┌────────────┐  ┌────────────┐                     │
    │  │ YOOtheme 🟢│  │ Example 🟢 │                     │
    │  │ 5 tools    │  │ 1 tool     │                     │
    │  └────────────┘  └────────────┘                     │
    └──────────────────────────────────────────────────────┘
    ```
- **Context:** El dashboard és la "part humana" de MirasAI. Ara que les descripcions MCP estan polides per agents, el dashboard hauria de ser igual de clar per humans.
- **Depends on:** TODO-013 (per core vs addon). TODO-014 deferred — addons read-only + link a plugin manager.
- **Added:** 2026-03-25
- **Updated:** 2026-03-27 via /plan-design-review
- **Completat:** 2026-03-27. Implementat:
  - Versió centralitzada via `Mirasai::VERSION`, tots els XML manifests a 0.4.0.
  - Tools dinàmiques via `ToolRegistry::buildDefault()->toToolSummaryList()`.
  - Core vs addon badges a cada tool.
  - Fix extensions query: filtra per type+folder+element (core) i folder=mirasai (addons).
  - i18n complet: `en-GB.com_mirasai.ini` amb 40+ strings via `Text::_()`.
  - Status banner full-width amb badge, endpoint copy, resum.
  - Tools agrupades per domini amb indicador destructiu.
  - Addons read-only amb link a plugin manager.
  - Onboarding localStorage-driven.
  - Curl example col·lapsable.
  - Traduccions amb tooltip per `language = '*'`.
  - Empty states per traduccions, tools i addons.

### ~~TODO-013: ToolRegistry — exposar origen i resum de cada tool (P1)~~ ✅ DONE
- **Completat:** 2026-03-27.
- **Implementat:**
  - `registerLazy(name, class, provider='core')` — tercer paràmetre per origen.
  - Array paral·lel `private array $providers = []` amb `$providers[$name] = $provider`.
  - `collectProviders()` passa `$provider->getId()` explícitament a `register()`.
  - `getProvider(string $name): string` al registry.
  - `toToolSummaryList(): array` — retorna [{name, description, provider, destructive}].
  - `register(ToolInterface, provider='core')` — segon paràmetre per origen.
- **Extra:** Versió centralitzada a `Mirasai::VERSION` (0.4.0). `McpHandler`, `SystemInfoTool`, i XML manifests actualitzats.
- **Added:** 2026-03-25
- **Updated:** 2026-03-27 — implementat

### TODO-014: Gestió d'addons des del dashboard (P2)
- **What:** Permetre publicar/despublicar plugins del grup `mirasai` directament des del dashboard de MirasAI.
- **Why:** L'admin hauria de poder activar/desactivar addons (com plg_mirasai_yootheme) sense navegar a Extensions → Plugins i buscar manualment.
- **Implementació proposada:**
  - Secció "Addons" al dashboard amb llista de plugins del grup `mirasai`.
  - Toggle per habilitar/deshabilitar cada addon (crida a l'API de Joomla o update directe a `#__extensions`).
  - Mostrar les tools que cada addon aporta (usant TODO-013).
  - Estat: habilitat/deshabilitat/no instal·lat.
- **Pros:** UX integrada, l'admin no ha de conèixer la gestió de plugins de Joomla.
- **Cons:** Requereix permisos d'admin i validació de seguretat.
- **Depends on:** TODO-013.
- **Added:** 2026-03-25

### TODO-015: Dashboard onboarding wizard i remaquetació final (P1)
- **What:** Convertir el dashboard actual en un onboarding/client wizard real i, quan tinguem tota la informació funcional, remaquetar-lo perquè sigui més clar, escanejable i fàcil d'entendre.
- **Context:** El dashboard ja inclou una part important de l'onboarding: endpoint amb copy, getting started, exemple curl, snippets per clients AI, estat MirasAI, resum de tools/idiomes/elevation/registry i inventari de tools amb risc. No cal crear una vista nova des de zero; cal evolucionar el dashboard existent.
- **Subtasques funcionals:**
  1. Afegir validació temporal de token sense persistir-lo.
  2. Afegir smoke test des del dashboard: `initialize`, `tools/list surface=essential`, `tools/call system/diagnose`.
  3. Mostrar errors accionables: `401` token, `404` ruta/subdirectori, tools YOOtheme absents, elevation bloquejada.
  4. Millorar els snippets de clients: Codex, Claude, Cursor, Zed, mcp2cli, separant comanda de terminal i JSON config.
  5. Afegir presets d'ús: `essential`, `advanced` i, si s'implementa, `yootheme-only`.
- **Subtasques de remaquetació:**
  1. Reordenar la jerarquia visual perquè el primer viewport respongui: estat, endpoint, token/client, smoke result.
  2. Separar clarament "connectar client" de "diagnosi del sistema" i "inventari de tools".
  3. Reduir soroll visual del llistat de tools amb filtres o agrupació més clara.
  4. Fer que el dashboard sigui comprensible per algú que no coneix MCP: passos, estat i propera acció.
  5. Revisar microcopy i estats buits després de tenir tancats els fluxos reals de client.
- **No fer ara:**
  - Crear tokens automàticament via DB.
  - Escriure configuracions locals de clients des de Joomla.
  - Construir una vista separada si el dashboard pot absorbir el flux.
- **Depends on:** Validar formats actuals dels clients MCP abans de fixar snippets finals.
- **Added:** 2026-05-25
- **Started:** 2026-05-25. Primera entrega implementada al dashboard: validació temporal de token, smoke test `initialize` + `tools/list surface=essential` + `system/diagnose`, checks d'`annotations` i `structuredContent`, i errors accionables per `401`, `403`, `404` i JSON-RPC. Segona entrega: tabs de client per Codex i `mcp2cli`, i opció local per substituir `YOUR_TOKEN` en els snippets sense persistir-lo. Tercera entrega: checklist d'onboarding que reflecteix estat core, endpoint, token, tools, diagnosi i config copiada. Ajust posterior: eliminat el bloc antic "Getting started", estat general pujat al primer viewport, curl rebaixat a debug i core status amb detall de què falta. Quart ajust: checklist convertit en passos numerats amb accions directes, incloent enllaç a `Users > Manage` per crear el token. Cinquè ajust: ordre visual alineat amb el workflow, validació abans de configuració de client. Sisè ajust: separació en pestanyes Onboarding/Status amb landing persistent segons onboarding completat. Setè ajust: botó "More info" per step amb modal contextual.

### TODO-016: Layout buit, `content/update` i posició de menú al host (P1, decidit)
- **What:** Tres eines `guarded_write` al host: inicialitzar el layout d'una pàgina o article buit (F-025); `content/update` per a l'estat (`draft`/`publish`), el pare i el slug d'una pàgina existent (`post_type=page`) a WordPress i l'estat (`0`/`1`) d'un article a Joomla; i assignar un menú a una posició de YOOtheme (`navbar`, `dialog-mobile`).
- **Why:** En una feina real (2026-11-13, WordPress) això va haver d'anar per SSH i WP-CLI. F-028 ja documentava l'assignació de menú.
- **Cons:** `content/update` reobre el «CRUD d'articles» descartat el 2026-11-09. Límit decidit: no crea, no esborra, no envia a la paperera i no toca títol ni contingut; entrades i altres tipus es rebutgen; qualsevol ampliació demana una decisió nova. A Joomla, l'assignació de menú es nega si la posició ja la governa un `mod_menu`.
- **Context:** Decisió, evidència, revisió creuada i proves als webs de proves a `docs/todo-016-decision-note-2026-11-13.md`. `content/read` ha de tornar el pare. La previsualització de `content/update` diu el permalink d'abans i de després, sense auditoria d'enllaços.
- **Estat (2026-11-14):** fusionat a `main` (PR #20) i provat als dos webs de proves (55 i 28 comprovacions); surt a la 0.15.0. WordPress: `template/layout-init`, `content/update`, `menu/position-list` i `menu/position-assign`. Joomla: `template/layout-init` i `content/update` (només l'estat). Pendent: l'assignació de menú a Joomla, on abans cal definir l'estil, l'idioma i l'ETag.
- **Added:** 2026-11-13. **Decidit:** 2026-11-13.

### TODO-018: `mirasai/media-upload` al router (0.21.0)
- Provat amb les dues API natives. La detecció de duplicats cobreix fitxers amb els noms generats pel router.
- **What:** Pujar fitxers d'una carpeta local a la mediateca per l'API del nucli, amb títol i alt. Carpeta dedicada per web declarada per l'operador, tipus comprovat pels bytes (jpg, png, webp, gif, pdf; mai SVG) i confirmació lligada a un manifest amb mida i hash de cada fitxer. Les condicions de disseny són a la nota («Paquet B»).
- **Why:** El 2026-11-13 es van pujar 63 fitxers per SSH. L'agent no té la credencial del web: la té el router.
- **Cons:** Superfície nova: un agent enganyat podria publicar un fitxer del Mac; la carpeta permesa és el que ho limita. A WordPress cal contrasenya d'aplicació; a Joomla, el límit de `com_media` compta el base64. Títol i alt només a WordPress.
- **Context:** Mateixa nota. El WordPress de proves va acceptar per REST un SVG amb un `<script>`: la validació del nucli no basta.
- **Depends on:** TODO-016 publicat. Abans, aclarir als webs de proves qui habilita l'SVG, per què Joomla rebutja el PDF i per què els cossos JSON són lents.
- **Added:** 2026-11-13

### TODO-019: Editar elements de menú (implementat als dos CMS)
- Joomla permet crear enllaços URL despublicats, canviar títol o URL, ordenar germans i comprovar associacions. També permet crear enllaços a articles i canviar la publicació. WordPress cobreix menús clàssics, inclosa la conversió explícita de pàgina a enllaç propi.
- **What:** Crear, editar i reordenar elements de menú per MCP.
- **Why:** Un cas real (2026-11-13): dos elements convertits en enllaços propis amb àncora i un canvi d'ordre, fets per WP-CLI.
- **Cons:** Dos models diferents. A Joomla, l'API del nucli torna 500 i deixa l'element bloquejat si no s'envien tots els camps.
- **Depends on:** Un segon cas real.
- **Added:** 2026-11-13

### TODO-020: Token/perfil només-lectura per a monitors i panell d'Ardia (implementat als dos hosts)
- Disponibles els perfils opcionals `monitor` i `builder`. Queden pendents el desplegament i la integració del panell.
- **What:** Afegir als hosts de Joomla i WordPress un token acotat de només lectura (limitat a eines `read` de diagnosi com `system/info`, `system/diagnose`, `elevation/status`, `sandbox/status` i `template/audit`), sense atorgar privilegis d'escriptura (`core.admin` / `manage_options`).
- **Why:** Permetre un panell lateral d'Ardia (Proposta 4) o un monitor lleuger d'estat del CMS sense duplicar credencials d'administrador fora d'1Password. Els plugins v2 d'Ardia corren sota `sandbox-exec` sense lectura de `/Users` ni `localhost`, de manera que no poden reaprofitar `~/.config/mirasai-mcp/sites.json` ni 1Password via `sidecar`.
- **Pros:** Redueix el risc si el token es desa al Keychain de macOS (mateix perfil acotat que el token de Cloudflare a `cache-inspector`).
- **Cons:** Cal mantenir dos nivells d'autenticació als hosts i actualitzar els webs desplegats abans d'utilitzar-lo.
- **Context:** Decidit el 2026-11-24 durant la feina de plugins d'Ardia (`~/Documents/Projectes Feina/_Intern/Ardia/HANDOFF.md`). Aparcat el panell d'Ardia fins que existeixi aquest token acotat.
- **Added:** 2026-11-24

### ~~TODO-021: Alta de webs i onboarding del router (`add-site`, hash del worker i WP-CLI) (P2)~~ ✅ DONE
- **What:** Millorar el flux d'alta d'un web nou al router `@miras/mirasai-mcp`: (1) completar `add-site` amb còpia prèvia del registre, validació de permisos (`600`) i comprovació de connexió (`test-site`); (2) permetre calcular `style_worker_sha256` des del host o per versió de YOOtheme amb confirmació humana explícita abans de fixar-lo; (3) valorar una comanda WP-CLI (`wp mirasai onboard`) que prepari la contrasenya d'aplicació i l'entrada del registre, verificant accés a 1Password abans de crear credencials perquè no quedin orfes si falla l'autorització.
- **Why:** En una migració real de WordPress (2026-11-27), donar d'alta el web va exigir editar `sites.json` a mà, calcular el SHA-256 de `worker.js` per SSH i recrear una contrasenya d'aplicació òrfena quan va caducar Touch ID. A més, el wrapper local `mirasai-router` força `serve` i oculta les subcomandes ja existents a `commands.mjs` (`list-sites`, `add-site`, `set-default`, `test-site`).
- **Pros:** Redueix passos manuals propensos a error en cada web nou.
- **Cons:** Llegir el hash des del propi host sense confirmació humana anul·laria la garantia del pin de `worker.js`; cal mantenir el consentiment explícit com a regla estricta.
- **Context:** Detectat a l'alta d'un web WordPress amb MirasAI 0.16.0. La correcció del wrapper local (`~/.local/bin/mirasai-router`) i dels missatges/ordre de flags de `mcp2cli-mirasai` pertanyen a la capa local de wrappers, fora del repo.
- **Added:** 2026-11-27
- **Completat:** 2026-11-28. Escriptura atòmica amb `0600` a `config.mjs`; `add-site` ara admet `--dry-run`, `--verify` i preserva `style_worker_sha256` en actualitzar; nova subcomanda `pin-worker [site_id] [--confirm-sha256 HASH]` (previsualitza el hash, la versió de YOOtheme i altres webs amb el mateix pin, i només escriu amb confirmació explícita coincident); noves comandes WP-CLI `wp mirasai worker-hash` i `wp mirasai onboard` (`--dry-run` previ i `revoke_command` amb UUID). Cobert per `packages/mirasai-mcp/test/commands.test.mjs` i `docker/test-wp-cli-onboard.php`. Pendent de release per a la part WP-CLI.

### ~~TODO-022: Diagnosi d'entorn i introspecció del model de contingut a WordPress (P2)~~ ✅ DONE
- **What:** Tres millores petites de lectura a `mirasai-wp`:
  1. `system/diagnose`: avisar quan `environment_type` és `production` però el web té `blog_public=0` (o equivalent `noindex`), habitual en stagings sense `WP_ENVIRONMENT_TYPE`.
  2. Eina nova de lectura (`site/post-types` o similar): llistar tots els post types i taxonomies registrats al WordPress (inclosos els registrats en codi / mu-plugins, no només els creats a la UI d'ACF), amb `rewrite` i si tenen arxiu.
  3. `acf/field-groups/list`: afegir camp `source` (`local` | `db` | `json`) per distingir grups definits amb `acf_add_local_field_group` (que surten amb `id: 0` i no són editables al tauler).
- **Why:** En una migració real (2026-11-27), `acf/cpt/list` retornava `count: 0` amb tres CPT registrats en mu-plugin i va caldre baixar a WP-CLI per inspeccionar tipus, taxonomies i slugs; `acf/field-groups/list` no indicava que els grups eren locals.
- **Pros:** Canvis quirúrgics, només lectura, útils en qualsevol auditoria o migració WordPress.
- **Cons:** Cap risc d'escriptura; només cal mantenir coherent el contracte d'esquemes.
- **Added:** 2026-11-27
- **Completat:** 2026-11-28. Implementat a `SystemDiagnoseTool`, `SitePostTypesTool`, `AcfHelper`/`AcfFieldGroupsListTool`, registrat a `mirasai-wp.php` i `ToolRegistry`, i cobert per `docker/test-wp-site-post-types-and-diagnose.php` dins `npm test`. Pendent d'incloure en la propera release de `mirasai-wp`.

### TODO-023: Exposar skills via MCP (`SEP-2640` / `io.modelcontextprotocol/skills`) al router (P3, ajornat)
- **What:** Exposar les guies operatives de MirasAI com a skills MCP (`skills/list`, `skills/get`, `resources/read` sota `skill://`, amb mida i SHA-256) al router `@miras/mirasai-mcp`, generades des de la mateixa font que `docs/agent-routes.md` / `playbook`.
- **Why:** Permetria que clients nets o tercers sense skills locals carreguin progressivament les receptes versionades al ritme real del servidor, sense inflar `initialize.instructions` ni deixar instruccions desfasades respecte a la versió instal·lada.
- **Pros:** Font única alineada amb la versió del router; útil si MirasAI es distribueix a tercers.
- **Cons:** Suport de clients encara desigual (novembre 2026: Claude Code en beta pública i VS Code sí; Codex centrat en disc local, Cursor no, `mcp2cli` 3.9.0 sense `skills/*`). Obligaria a mantenir una tercera superfície al costat de `system/diagnose.playbook` i les skills locals, i a implementar `resources` (`TODO-009`) + validació de digests. Les actualitzacions freqüents poden generar prompts extra d'aprovació de hash als clients.
- **Context:** Avaluat el 2026-11-27. Mantenir `system/diagnose.playbook` com a canal universal als hosts PHP i prioritzar primer els entrebancs operatius (`TODO-021`, `TODO-022`).
- **Depends on:** Adopció de SEP-2640 a `mcp2cli` / Codex (o distribució pública a tercers) i suport base de `resources` (`TODO-009`).
- **Added:** 2026-11-27

### TODO-024: Missatges d'error que diuen què cal fer (P3)
- **What:** Revisar els errors de les eines del Builder perquè cada un digui l'acció que el resol, no només què ha fallat. Referència: el MCP de YOOtheme 5.1 respon «not reachable from root… add its key to a parent's children».
- **Why:** L'agent es corregeix sol si l'error li dona el pas següent; si no, torna a provar a cegues o pregunta.
- **Context:** Quart punt de la comparació amb el MCP de YOOtheme 5.1 (desembre 2026). Ja anem en aquesta línia amb `did_you_mean` i `allowed_parents` (`invalid_placement`, 0.19.0). No és una feina d'un cop: aplicar-ho quan es toquin aquells errors.
- **Added:** 2026-12-10

### TODO-017: Mesurar on se'n va el temps d'una crida per `mcp2cli` (P2)
- **What:** Cronometrar per separat l'arrencada de `mcp2cli`, la del router, la lectura del secret i cada petició HTTP al host, en un web real.
- **Why:** F-046: llegir set layouts va passar de dos minuts, sense que se sàpiga per què. La 0.14.0 redueix el nombre de crides (`template/element-batch`, `element-replace-children`, `mirasai/batch`), però no se sap quina part del temps de cada una és local i quina del host.
- **Context:** `mcp2cli` té sessions persistents (`--session-start`); cal veure si el wrapper local les pot deixar passar sota una concessió de secrets. Si el temps és del host, mirar què carrega WordPress en una petició REST de MirasAI.
- **Added:** 2026-11-13

### TODO-005: Explorar overrides de llengua per microcopies compartides de templates
- **What:** Avaluar una estratègia alternativa per substituir text fix de templates per claus de llengua Joomla.
- **Why:** Pot reduir manteniment quan una mateixa microcopy es repeteix a múltiples templates.
- **Pros:** Un únic punt de canvi per textos molt repetits.
- **Cons:** Més intrusiu sobre el layout i més acoblament a Joomla language overrides.
- **Context:** Fora de la primera implementació; només com a optimització futura després del flux per duplicació per idioma.
- **Depends on:** TODO-004 resolt i ús real que justifiqui l'optimització.
- **Added:** 2026-03-22
