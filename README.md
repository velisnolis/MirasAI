# MirasAI

MirasAI is a multi-platform MCP toolkit for controlled AI access to CMS sites.

The latest release is [`0.29.0`](https://github.com/velisnolis/MirasAI/releases/tag/v0.29.0), for Joomla. See the [0.29.0 MAx Cache purge after each write](docs/releases/0.29.0.md), the [0.28.0 YOOtheme Builder and Style changes](docs/releases/0.28.0.md), the [0.27.0 delegated access and editorial changes](docs/releases/0.27.0.md), the [0.26.0 client access panel](docs/releases/0.26.0.md), the [0.25.0 browser review for YOOtheme colors](docs/releases/0.25.0.md), the [0.24.0 SEO audits and Search Console reports](docs/releases/0.24.0.md), the [0.23.0 direct OAuth access for Claude and ChatGPT](docs/releases/0.23.0.md), the [0.22.0 client permissions and editorial workflow](docs/releases/0.22.0.md), the [0.21.0 media uploads, menus and custom fields](docs/releases/0.21.0.md), the [0.20.0 Builder transfers, scoped tokens and Joomla menus](docs/releases/0.20.0.md), the [0.19.0 YOOtheme 5.1 element placement, open Builder guidance and `template/read` since](docs/releases/0.19.0.md), the [0.18.3 Joomla source-language fix](docs/releases/0.18.3.md), the [0.18.2 template translation overwrite fix](docs/releases/0.18.2.md), the [0.18.1 ReReplacer tools under elevation](docs/releases/0.18.1.md), the [0.18.0 layout snapshots and restore](docs/releases/0.18.0.md), the [0.17.0 router onboarding, worker pinning and WordPress model introspection](docs/releases/0.17.0.md), the [0.16.0 explicit write destinations, bounded reads and binding diagnostics](docs/releases/0.16.0.md), the [0.15.0 first layout, page status and menu position](docs/releases/0.15.0.md), the [0.14.0 batched Builder writes, path diagnosis and fallback text](docs/releases/0.14.0.md), the [0.13.0 warnings from real sites and row layouts](docs/releases/0.13.0.md), the [0.12.0 site audit, template switching and validation](docs/releases/0.12.0.md), the [0.11.0 verification, template and activity log tools](docs/releases/0.11.0.md), the [0.10.4 post-update checks](docs/releases/0.10.4.md), the [0.10.2 WordPress updater fixes](docs/releases/0.10.2.md) and the [0.10.1 Style fixes](docs/releases/0.10.1.md). See the [0.10.0 migration notes](docs/releases/0.10.0.md) before updating translation callers. MirasAI includes:

- a production Joomla host package;
- a WordPress host plugin;
- a shared host contract;
- a local multi-site MCP router that can expose many Joomla and WordPress installations through one client-facing MCP server.

Use it on staging first. Use backups. Treat production as a gated environment.

## Install And Update URLs

Public release assets live on GitHub Releases:

```text
https://github.com/velisnolis/MirasAI/releases
```

Latest install/update endpoints:

| Target | Install asset | Automatic update feed |
| --- | --- | --- |
| Joomla host package | `pkg_mirasai-<version>.zip` from the matching GitHub release | `https://raw.githubusercontent.com/velisnolis/MirasAI/main/updates/pkg_mirasai.xml` |
| WordPress host plugin | `mirasai-wp-<version>.zip` from the matching GitHub release | `https://raw.githubusercontent.com/velisnolis/MirasAI/main/updates/mirasai-wp.json` |
| Local MCP router | `miras-mirasai-mcp-<version>.tgz` from the matching GitHub release | No feed; install the release tarball or use the repo checkout. |

Joomla reads its XML feed through the package update server. WordPress reads its JSON feed through the bundled MirasAI updater.

## Requirements

- Joomla host: Joomla 5 or 6 and a PHP version supported by that Joomla release.
- WordPress host: WordPress 6.0 or newer and PHP 8.0 or newer.
- Local MCP router and repository tooling: Node.js 20 or newer.
- YOOtheme Pro, multilingual extensions, ReReplacer, ACF, and the WordPress
  Abilities API are optional; their tools appear only when the matching runtime
  or extension is available.
- 1Password CLI is optional and required only when the router registry uses
  `op://` secret references.

## Architecture

MirasAI is built around a small host contract. Each CMS exposes a local HTTP MCP endpoint, and the optional router gives AI clients one stable MCP server that routes calls by `site_id`.

```text
AI client
  -> @miras/mirasai-mcp
    -> Joomla MirasAI host
    -> WordPress MirasAI host
```

Hosts can still be used directly over HTTP MCP. The router is the preferred operator experience when you manage more than one site or mix Joomla and WordPress.

## Repository Layout

- `packages/mirasai-joomla/`: Joomla installable package.
- `package.json`: npm workspace entrypoint for shared package checks.
- `packages/mirasai-wp/`: WordPress host plugin.
- `packages/mirasai-mcp/`: local multi-site MCP router.
- `packages/mirasai-contract/`: shared host MCP contract, schemas, and fixtures.
- `packages/README.md`: package map and workspace commands.
- `docker/`: Joomla integration lab and packaging scripts.
- `docs/`: addon and operational notes.

## Current Status

| Area | Joomla host | WordPress host | Router |
| --- | --- | --- | --- |
| Version | `0.10.0` | `0.10.0` | `0.10.0` |
| Endpoint | `/api/v1/mirasai/mcp` | `/wp-json/mirasai/v1/mcp` | stdio MCP |
| Auth | Joomla API token with `core.admin` or scoped token | Application Password with `manage_options` or a MirasAI token (full or scoped) | 1Password/env/dev secret refs |
| Dashboard | Full admin dashboard, onboarding, status, elevation | Compact onboarding/status dashboard | CLI registry |
| Automatic updates | XML feed serves published `0.9.0` until this tag exists | JSON feed serves published `0.9.0` until this tag exists | No feed; install the release tarball |
| Last live canary | Joomla 5 + YOOtheme Pro 5.0.40 lab (`0.9.0`) | WordPress 7.0.4 + PHP 8.4 + YOOtheme Pro 5.0.40 (`0.9.0`) | Guarded Style compile/write and provenance readback exercised against a client WordPress site on 2026-08-17 |
| CMS content | Articles, categories, multilingual workflows | Posts/pages, terms, WPML/Polylang workflows | Routes host tools |
| YOOtheme | Templates, articles, Builder modules | Templates, pages/posts, Builder widgets | Routes host tools |
| YOOtheme Styles | Read, sources, guarded update | Read, sources, guarded create/update | Pinned-worker preview, update, and verification |
| Dynamic Sources | Read, preview, set, delete bindings | Read, preview, set, delete bindings | Routes host tools |
| Runtime schema | YOOtheme element schema | YOOtheme element schema | Host discovery |
| ReReplacer | Supported via addon | Not applicable | Routes host tools |
| ACF / WP abilities | Not applicable | ACF discovery, guarded field values and WP abilities bridge | Routes host tools |
| Dangerous execution | Joomla sandbox/elevation tools | Domain-locked `sandbox/execute-php` behind dangerous-exec toggle | Does not add dangerous tools |

## MCP Surface

MirasAI hosts implement the practical subset of MCP used by agents:

- `initialize`
- `tools/list`
- `tools/call`
- `ping`

Not implemented by the hosts:

- resources
- prompts
- sampling
- roots

Tool metadata follows the shared risk model:

- `read`: inspection only.
- `safe_write`: constrained CMS write through a domain-specific tool.
- `guarded_write`: persistent write requiring preview, ETag, or explicit confirmation.
- `dangerous_exec`: file mutation, deletion, PHP execution, or runtime/code persistence.

Every tool also exposes:

- `metadata.workflow_hint`
- `metadata.surface`
- MCP `annotations` for read/destructive/idempotent hints where possible.

Clients can request a smaller discovery set with:

```json
{"surface":"essential"}
```

## Local Router

The router is the single-client MCP for multi-site work.

Default registry:

```text
~/.config/mirasai-mcp/sites.json
```

Example:

```json
{
  "schema_version": 1,
  "default_site_id": "wp-example",
  "sites": [
    {
      "site_id": "wp-example",
      "label": "Example WordPress",
      "platform": "wordpress",
      "url": "https://wp.example.com/wp-json/mirasai/v1/mcp",
      "basic_ref": "op://YOUR_VAULT/Example WordPress/application_password",
      "secret_ttl_seconds": 3600
    },
    {
      "site_id": "joomla-example",
      "label": "Example Joomla",
      "platform": "joomla",
      "url": "https://joomla.example.com/api/v1/mirasai/mcp",
      "token_ref": "op://YOUR_VAULT/Example Joomla/api_token",
      "secret_ttl_seconds": 3600
    }
  ]
}
```

Supported secret sources:

- `token_ref`: 1Password reference for header-token auth.
- `token_env`: environment variable for header-token auth.
- `token_plain_dev`: development-only clear token.
- `basic_ref`: 1Password reference containing `username:application-password`.
- `basic_env`: environment variable containing `username:application-password`.
- `basic_plain_dev`: development-only clear Basic credentials.

1Password references are cached in memory by the running router process. The default TTL is `3600` seconds. Set `secret_ttl_seconds: 0` per site, or `MIRASAI_MCP_SECRET_TTL_SECONDS=0` globally, to disable the cache. Secrets are never written to disk by the router.

Common commands:

```bash
npm run test:mcp

node packages/mirasai-mcp/bin/mirasai-mcp.mjs list-sites
node packages/mirasai-mcp/bin/mirasai-mcp.mjs test-site wp-example
node packages/mirasai-mcp/bin/mirasai-mcp.mjs serve
```

## Joomla Host

The Joomla package installs:

- `lib_mirasai`
- `plg_system_mirasai`
- `plg_webservices_mirasai`
- `com_mirasai`
- `plg_mirasai_yootheme`
- `plg_mirasai_rereplacer`

Joomla endpoint:

```text
/api/v1/mirasai/mcp
```

Full access uses a Joomla API token. The authenticated user must be authorized for `core.admin`; in practice, use a `Super User` token.

Build:

```bash
npm run build:joomla
```

Build output:

- `.docker-build/pkg_mirasai-<version>.zip`
- `.docker-build/pkg_mirasai-lab.zip`

`npm run release:prepare` updates `updates/pkg_mirasai.xml`; the package build
alone does not alter the feed.

Install in Joomla:

1. Go to `System > Install > Extensions`.
2. Install `pkg_mirasai-<version>.zip`.
3. Confirm `plg_system_mirasai` and `plg_webservices_mirasai` are enabled.
4. Enable optional addons if needed:
   - `plg_mirasai_yootheme`
   - `plg_mirasai_rereplacer`
5. Open `Components > MirasAI`.
6. Create a Super User API token for full access or configure a [restricted profile](docs/agent-routes.md#restricted-profiles).
7. Run `tools/list` or `system/diagnose`.

Minimal direct call:

```bash
curl -X POST https://your-site.example/api/v1/mirasai/mcp \
  -H "Content-Type: application/json" \
  -H "X-Joomla-Token: YOUR_TOKEN" \
  -d '{"jsonrpc":"2.0","method":"tools/list","params":{"surface":"essential"},"id":1}'
```

## WordPress Host

The WordPress host is in `packages/mirasai-wp/`.

WordPress endpoint:

```text
/wp-json/mirasai/v1/mcp
```

Preferred authentication is a WordPress Application Password:

```text
Authorization: Basic base64(username:application-password)
```

The authenticated WordPress user must have `manage_options` for full access. [Restricted profiles](docs/agent-routes.md#restricted-profiles) use a separate token.

Build and package:

```bash
npm run lint:wp
npm run build:wp
```

ZIP output:

```text
packages/mirasai-wp/dist/mirasai-wp-0.10.0.zip
```

The WordPress admin dashboard includes:

- endpoint/status overview;
- Application Password creation and revocation;
- direct MCP client snippets;
- YOOtheme layout counts for templates, pages/posts, and Builder widgets;
- multilingual, ACF, sandbox, and elevation status;
- a dangerous-execution control-plane toggle that exposes `sandbox/execute-php` only for the locked current domain.

## Tool Highlights

### Content and Multilingual

Joomla:

- list/read articles;
- translate articles and categories;
- batch translation workflows;
- multilingual audit;
- internal link checks;
- publish or unpublish an existing article (`content/update`).

WordPress:

- list/read posts and pages;
- translate posts/pages with WPML or Polylang;
- translate terms;
- multilingual audit;
- internal link checks;
- publish, unpublish, move or rename an existing page (`content/update`).

MirasAI does not auto-translate content. Tools expect translated text from the agent or caller.

`content/update` is narrow on purpose. On WordPress it changes the status
(`draft` or `publish`), the parent or the slug of an existing page; on Joomla,
the state (`0` or `1`) of an existing article. It does not create, delete,
trash or archive, and it never writes a title or content; posts and other post
types are refused. The preview gives the permalink before and after, for the
page and the pages under it (WordPress), or the menu items that point to the
article (Joomla). It does not look for links to the old URL. See [guarded operations](docs/agent-routes.md#guarded-operations) for
Builder transfers, menus, custom field values and router media uploads.
Check `tools/list` on each site. WordPress menu items, field editing,
Joomla article links and router media uploads require 0.21.0 or later.

### YOOtheme

Both hosts expose YOOtheme Builder tooling with ETag-protected writes.

Joomla targets:

- templates by `key`;
- article layouts by `article_id`;
- Builder modules by `module_id`.

WordPress targets:

- templates by `key`;
- page/post layouts by `post_id`;
- Builder widgets by `widget_id`.

Common workflow:

1. `template/list`
2. `template/summary` or `template/element-list`
3. `template/element-read`
4. `template/element-schema` if a write needs runtime prop schema
5. write with `if_match` and either `dry_run:true` or `confirm_guarded_write:true`;
   send the dry run's `preview_token` back with the confirm, so a confirm with
   other arguments is refused (`preview_mismatch`)
6. check it: `template/render-check` (renders the stored layout as a guest, per
   element path) and `site/public-fetch` (what a visitor gets at the URL);
   `site/cache-purge` when a page cache still serves an old copy
7. `template/audit` lists missing image files, empty list elements, heading
   outline problems and images without alternative text

`template/create` adds a new template switched off; fill it with
`template/element-add`. `template/set-status` switches it on or off and
`template/move` changes the order YOOtheme checks templates in (and
`template/duplicate` copies one, switched off); both preview
which template wins for that type (`shadowed_by`, `takes_over_from`).
`template/audit` with `scope: "site"` audits every layout at once.

A page or article created outside the Builder has no layout, and the element
tools answer `post_layout_missing` or `article_layout_missing`.
`template/layout-init` writes the empty layout, only when the page or article
has no text and no layout, with the etag of `content/read` as `if_match`; then
`template/element-add` builds on it from `parent_path: "root"`.

Every element write, and `template/translate` (and `template/widget-translate`
on WordPress) with `overwrite`, first saves the raw fields it is about to
overwrite and answers `snapshot_id`; with no snapshot there is no write
(`snapshot_failed`). `template/snapshot-list` lists the snapshots of a target
with a `restore_etag`, and `template/snapshot-restore` puts one back as it was,
dry run first. A restore leaves its own snapshot. Snapshots last 30 days, 20 per
target. See `docs/layout-snapshots.md`.

On WordPress, `menu/position-list` shows which menu sits in each YOOtheme
position and `menu/position-assign` puts an existing menu in one (`navbar`,
`dialog-mobile`…). A site with no menu in any position can show no header at
all. Neither tool creates menus or edits their items. Joomla has no equivalent
yet.

`template/read` and `template/element-list` accept `mode`. `full` (default) is
the current payload. `outline` returns a nested tree of `type`, `path`,
`name`/`title`, and `children` with no props. `bindings_only` returns only
nodes with a Dynamic Source binding, using the same summary as
`template/element-source-read`. The etag is always the full layout.

Both modes carry `status` on an element the Builder keeps but does not output,
and `outline` adds `has_source_binding`; each is omitted when the element
renders and carries no binding. Because `bindings_only` is flat, it also
reports `disabled_by`: the nearest self-or-ancestor that is disabled, so a
placeholder binding left inside a disabled row is not mistaken for a live one.

`template/element-source-set` also takes a batch form: `leaves` instead of
`path`, several bindings under one `if_match`. Each entry is
`{match: {path|query_path}, set: {keep|source_name|query_arguments|field_mappings|source}}`.
It is fail-closed on the whole set — an entry that does not resolve to exactly
one bound node refuses the call without writing — and `set` values are deltas,
so moving a query argument leaves the field mappings beside it alone. The
preview reports every bound node in the layout with a `state` of `rebound`,
`kept`, `untouched`, or `skipped_disabled`, which is how a leaf nobody
remembered to name becomes visible before the write. A binding under a disabled
ancestor is refused with `rebind_disabled_blocked` unless `rebind_disabled` is
set, because a source left on a disabled row is usually a placeholder.

Element tools include add, update props, move, clone, delete, Dynamic Source preview/set/delete, and translation-oriented reads.

### YOOtheme Styles

Delegated editors and advanced users can [propose selected global colors](docs/browser-style.md)
with `style/read` and `style/propose`. The client previews and submits the draft
in a browser. A separate administrator recompiles it and approves publication.
`style/history` and `style/revert` provide history and reviewed inverse drafts.
The CMS needs an explicitly saved active style and a working YOOtheme worker.

Both hosts expose:

- `template/style-read`
- `template/style-sources`
- `template/style-update`

WordPress also exposes guarded `template/style-create`; Joomla deliberately
does not, because creating and registering a Joomla template needs a different
installation workflow.

The router adds `mirasai/style-preview`, `mirasai/style-update`, and
`mirasai/style-verify`. Before executing a site's YOOtheme compiler worker, the
router requires its reviewed SHA-256 in `style_worker_sha256`. The worker runs
in a separate, timeout-bounded, permission-restricted process. The pin,
subprocess, and Node Permission Model are defense in depth, not a security
boundary for arbitrary untrusted JavaScript.

Host HTTP endpoints and `mcp2cli` pointed at a CMS URL do **not** compile LESS.
After install, agents should call `system/diagnose` and follow `playbook`
(see `docs/agent-routes.md` for what each environment can and cannot do).
Builder layouts stay on `template/element-*`. Direct agent Style CSS writes go through
`mirasai/style-update` on the local router, with `site_id` and a pinned
`style_worker_sha256`. WordPress writes `theme_mods_{stylesheet}.config`
(a child theme is not the parent `theme_mods_yootheme` row). A guarded router
write stores only hashes of the normalized config, resolved source bundle,
pinned worker, and final CSS files. `template/style-read` then reports
`compiled.config_freshness.state` as `fresh`, `stale`, or conservatively
`unknown` when CSS changed outside that route. Proof of a write combines that
state with the CSS `compiled on` header, not a visible colour change.
The router sends this metadata only when the host advertises
`compile_contract.provenance=router_provenance_v1`, preserving compatibility
with Joomla and older WordPress hosts.

A real Style update follows:

1. read sources and the current Style ETag;
2. preview and compile LTR/RTL;
3. review the variable and component diff;
4. run the host dry-run bound to the compiled CSS hashes;
5. confirm with a fresh ETag;
6. snapshot, write, record compile provenance, clear caches, read back, and verify the served result.

Related operational references:

- [Agent routes after installing MirasAI](docs/agent-routes.md)
- [Verified YOOtheme Builder findings](docs/yootheme-builder-findings.md)

### ReReplacer

Joomla can expose ReReplacer and Regular Labs Conditions through `plg_mirasai_rereplacer`.

The addon focuses on:

- inspecting existing items;
- creating simple replacements;
- updating simple replacements;
- publishing/unpublishing;
- reusing existing Conditions sets.

Related docs:

- [docs/rereplacer-agent-guide.md](docs/rereplacer-agent-guide.md)
- [docs/rereplacer-phase1-spec.md](docs/rereplacer-phase1-spec.md)

### WordPress ACF and Abilities

The WordPress host exposes read-only `acf/*` tools when ACF/ACF PRO is installed. `fields/list` discovers assigned fields and `fields/update` changes one supported value.

It also discovers WordPress Abilities API abilities and applies a MirasAI policy before allowing `wp/ability-call`. Read-only abilities are allowed; non-destructive `ai/*` generation abilities can be allowed as `safe_write`; destructive or unknown non-read-only abilities are blocked.

## Safety Model

Production is the default.

Joomla staging can be configured explicitly through one of:

- MirasAI component config: `environment_override = staging`
- Joomla config: `mirasai_environment_override = staging`
- environment variable: `MIRASAI_ENV=staging`

Important safeguards:

- write tools are classified by risk level;
- guarded writes require preview/confirmation and ETags where applicable;
- `file/read` blocks common secret-bearing paths such as CMS config variants, `.env`, private keys, certificates, and SQL dumps;
- Joomla `dangerous_exec` tools require elevation in production;
- WordPress `sandbox/execute-php` is hidden unless dangerous execution is enabled for the current domain.
- YOOtheme worker execution requires an explicit SHA-256 pin and remains
  isolated in a killable subprocess.

`sandbox/execute-php` on Joomla and WordPress is transaction-wrapped PHP execution, not an isolated security sandbox. It runs in the CMS PHP worker process and must pass `confirm_execute_php=true`.

## Elevation

Elevation is the production approval layer for `dangerous_exec` operations.

It is not a generic admin mode. It exists for operations that can persist code, delete files, execute PHP, or change runtime behavior in ways that are hard to roll back.

Good reasons to use elevation:

- inspect or patch a sandboxed file as part of a controlled fix;
- run a temporary migration helper;
- test a custom integration against a live Joomla runtime after review.

Bad reasons:

- to skip staging;
- to run arbitrary PHP because it is convenient;
- to treat production as the development environment.

## Update Feeds

The Joomla package includes an update server:

```text
https://raw.githubusercontent.com/velisnolis/MirasAI/main/updates/pkg_mirasai.xml
```

The WordPress plugin includes an updater that reads:

```text
https://raw.githubusercontent.com/velisnolis/MirasAI/main/updates/mirasai-wp.json
```

The package files, update feeds, GitHub release, and release assets should stay aligned. Use:

```bash
npm run release:prepare
```

The script builds the Joomla ZIP, WordPress ZIP, local MCP router tarball, updates both feeds, and writes release helper notes under `.release/v<version>/`.

The ZIP files are not currently byte-for-byte reproducible because archive
timestamps vary between builds. Treat each feed's SHA-256 as the identity of
the concrete GitHub release asset, not as a source-tree fingerprint.

## Docker Integration Lab

The repo includes a Docker-based Joomla integration lab for reproducible bring-up and smoke testing.

Main files:

- `docker-compose.yml`
- `.env.example`
- `docker/build-package.sh`
- `docker/bootstrap-lab.sh`
- `docker/smoke.sh`
- `docker/test-extract-to-modules.sh`
- `docker/test-template-etag.sh`

Initial setup:

1. Copy `.env.example` to `.env`.
2. Set secure MySQL and Joomla admin passwords.
3. Set `YOOTHEME_PACKAGE_PATH`.
4. Run `docker compose up -d`.
5. Run `./docker/bootstrap-lab.sh`.
6. Run `./docker/smoke.sh`.

## Development

Useful checks:

```bash
./docker/test-local-contracts.sh

npm test
npm run build:joomla
npm run build:wp
npm run check:packages
npm run release:prepare
```

If you are extending MirasAI with a Joomla addon, start with:

- [docs/plugin-developer-guide.md](docs/plugin-developer-guide.md)

Canonical Joomla addon structure:

- `mirasai_*.xml`
- `provider.php`
- `services/provider.php`
- `src/`

Providers register tools through `ToolProviderInterface`.

## Positioning

MirasAI is not “AI inside Joomla” or “AI inside WordPress”.

It is a controlled MCP runtime for CMS operations:

- hosts expose a narrow, explicit tool surface;
- addons expand that surface only when the matching CMS extension exists;
- the local router gives operators a single MCP entrypoint for multiple installations;
- high-risk operations stay gated instead of becoming ambient agent permissions.
