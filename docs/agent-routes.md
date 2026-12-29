# Agent routes after installing MirasAI

Call `system/diagnose` and read `playbook`. Do not invent a Customizer, WP-CLI, or SQL path when a listed tool already covers the job.

This document matches the MCP playbook on both hosts (`playbook.version` 3). Production agents never see the git repo; the live source of truth is `system/diagnose.playbook`.

## Joomla article translation from 0.10.0

Use `content/read`, prepare the translated text, then call `content/translate`
with `dry_run=true`. Apply the identical request with `dry_run=false`, the
translation preview's `etag` as `if_match`, and `confirm_guarded_write=true`.
New articles default to unpublished; updates preserve alias and state. Menus
require `create_menu` or `menu_id`. Reconcile returned IDs after a partial result
before retrying. Batches need one token per article and no longer accept
`fix_links=true`. See the [migration notes](releases/0.10.0.md) for the full
contract and the limits of dynamic fallback. WordPress keeps its own schema.

## Detect the channel from tools you can see

| You have | How you know | Style compiler? |
| --- | --- | --- |
| MirasAI host only | `initialize.serverInfo.name` is `MirasAI`. `tools/list` has `template/style-update` and **no** `mirasai/style-preview`. | No |
| Host + mcp2cli against the CMS URL | `mcp2cli --transport streamable --mcp https://SITE/.../mcp --list` looks like the host. | No |
| Host + local router | `initialize.serverInfo.name` is `@miras/mirasai-mcp`, or `tools/list` includes `mirasai/style-preview`. mcp2cli pointed at `mirasai-mcp serve` (stdio) is this channel. | Yes |
| SSH | Shell on the CMS server. | No |

Having mcp2cli does not mean you have the compiler. It means you can call whichever MCP you pointed it at.

## What each environment can actually do

Delegated users with `style/read` and `style/propose` may [draft global colors](browser-style.md). Give the author the returned review URL. Only a separate administrator can publish from a CMS browser session. The table below describes direct agent operations.

Capabilities are not “MirasAI is installed ⇒ everything works”. They depend on the channel, auth, and (for Style) a pinned local worker.

| Job | Host HTTP only | mcp2cli → host URL | Router / mcp2cli → `mirasai-mcp serve` | SSH | Cloud agent with no 1Password/SSH |
| --- | --- | --- | --- | --- | --- |
| Inspect site | `system/diagnose` if authenticated | same | `mirasai/host-diagnose` | unnecessary | Host URL only, if you have a token in that environment |
| Content / translation | `content/*` | same | same, proxied | unnecessary | same as host, if authenticated |
| YOOtheme **Builder** | `template/element-*` with `if_match` + dry-run + confirm | same | same | do not edit JSON/SQL | same as host |
| YOOtheme **Style** read | `template/style-read` | same | same | optional: first line of `theme.<id>.css` | same as host |
| YOOtheme **Style** write / recompile | **STOP** | **STOP** | `mirasai/style-update` | do not write config | **Cannot compile.** Stop. |
| Prove CSS changed | CSS `compiled on` header via `file/read` | same | `mirasai/style-verify` then the header | `head -n1` of the CSS file | same as host |
| Purge HTML cache after a write | `site/cache-purge` (WP Rocket, IONOS, object cache; every Joomla cache group and MAx Cache). Other page caches come back as `unsupported`. On Joomla, every write already purges [MAx Cache](maxcache.md): check `maxcache.state` in its reply | same | same, proxied | WP Rocket: `rocket_clean_domain()` via `wp eval` | same as host, if authenticated |
| [SEO and Google Search Console](seo.md) | `seo/audit` by ID, `seo/performance`, `seo/queries`, `seo/compare`, `seo/opportunities`, `seo/inspect` | same | same, via `site_id` | configure the Google grant per host | same as host, when granted |
| See what a visitor gets after a write | `site/public-fetch` with `expect` | same | same, proxied | `curl` from the server | same as host, if authenticated |
| Several Builder changes at once (from 0.14.0) | `template/element-batch`, or `template/element-replace-children` to rebuild a page: one `if_match`, one write | same | same, proxied | do not edit JSON/SQL | same as host |
| First layout of a new, empty page or article (from 0.15.0) | `template/layout-init` with the etag of `content/read`, then `template/element-add` from `parent_path: "root"` | same | same, proxied | no longer needed | same as host |
| Publish, unpublish, move or rename a page (WordPress); publish or unpublish an article (Joomla) (from 0.15.0) | `content/update` with the etag of `content/read`, dry run first | same | same, proxied | no longer needed | same as host |
| Put a menu in a YOOtheme position (WordPress, from 0.15.0) | `menu/position-list`, then `menu/position-assign` | same | same, proxied | no longer needed | same as host |
| Undo a Builder write (from 0.18.0) | `template/snapshot-list` for the target, then `template/snapshot-restore` with its `restore_etag`, dry run first. Every element write, and `template/translate` (and `template/widget-translate` on WordPress) with `overwrite`, saves the layout it replaces and answers `snapshot_id`. 30 days, 20 per target | same | same, proxied | do not edit JSON/SQL | same as host |
| Several independent calls, e.g. reading many layouts (from 0.14.0) | one request each | one process per call | `mirasai/batch`: one process for all of them | unnecessary | same as host |

`site/public-fetch` only fetches URLs on the site's own host. A text missing with `cache_bust=false` but present with `cache_bust=true` means a page cache is serving an old copy. Missing both ways means the write did not reach that URL or the page is not public.

Each changed Builder layout returns `new_etag`, which is the `if_match` of the next write to that layout: there is no need to read the layout again in between. A path counts the position among all the children of the parent, not among those of the same type (`text[2]` is the third child); from 0.14.0 a path that does not resolve comes back with `available_children` and, when it can be told, `did_you_mean`. A write to a page or article reports `fallback_content`: `stale` means the plain HTML that search reads still holds the old text.

`content/update` changes nothing but the status, parent and slug of a page, or the state of an article: no title, no content, no trash, no new pages. Its preview gives the permalink before and after; it does not look for links to the old URL. For media, custom fields and menus see [guarded operations](#guarded-operations). On Joomla, assigning a menu to a YOOtheme position has no tool yet.

Builder JSON and Style `theme.css` are different systems. Changing an element does not compile LESS. Changing `@less` / `custom_less` does not update the Builder.

## Guarded operations

Builder transfers and basic Joomla menus shipped in 0.20.0. WordPress menus, Joomla article links and publication, fields and media below are available from 0.21.0. Check `tools/list` with the intended credential and use `--refresh` with mcp2cli after updating the host. For host writes described below, send `dry_run=true`, review the result and send the same arguments with `dry_run=false`, `confirm_guarded_write=true` and the returned `preview_token`.

### Builder transfers

Use `template/element-transfer` between different layouts on the same site. Get both ETags from `template/read`. Each layout takes one selector, either `key`, Joomla's `article_id` or `module_id`, or WordPress's `post_id` or `widget_id`. Example preview arguments follow.

```json
{
  "article_id": 19, "path": "root>section[0]", "if_match": "<article etag>",
  "destination": {"module_id": 110}, "destination_if_match": "<module etag>",
  "operation": "copy", "parent_path": "root", "position": "append", "dry_run": true
}
```

Use `prepend` to insert first. Check IDs and dynamic sources in the new context. A `move` verifies the destination before removing the source. Read the resulting ETags and snapshot IDs under `destination` and `removal`. The two writes are separate. On `partial_move` or `copy_verification_failed`, inspect both layouts and snapshots before deciding how to recover.

If a confirmed Builder element write loses its reply, resend the identical confirmation. `already_applied` means the saved request fingerprint and the previous and current ETags match. A completed move requires proof on both sides. On `stale_etag`, read again and preview the revised change.

### Media upload on the local router

The operator sets `media_root` in the site entry in the local registry. Use a dedicated, absolute, canonical directory for each site. `add-site` preserves this setting on label and credential updates. Remove `media_root` before changing the site URL or platform, then review the directory before enabling uploads again. Put only files intended for publication there. The router refuses symlinks, hard links and paths outside this directory. Use simple ASCII filenames and relative subdirectories. Keep the directory private and still during each batch.

Use HTTPS with the WordPress Application Password or a Joomla Web Services token authorized for media. A MirasAI-only token cannot upload. The router derives the native endpoint from the configured `/wp-json/`, `/api/` or `/api/index.php/` site URL. Redirects are refused.

Preview `mirasai/media-upload` with these arguments on WordPress.

```json
{"site_id":"demo","files":[{"path":"team/photo.jpg","title":"Team","alt":"Team in the studio"}],"optimize":true,"dry_run":true}
```

Omit title and alt for Joomla. Check the returned destination, file hashes, sizes and duplicates. Repeat with the same files, site and settings, `dry_run=false`, `confirm_guarded_write=true` and the complete returned `manifest`. A changed file requires a new preview.

- Up to 50 JPEG, PNG, GIF, WebP or PDF files. No SVG. The router checks signatures and extensions. Treat files as trusted input. Each file and request body must fit 10,000,000 bytes. Input and request totals must each fit 50,000,000 bytes. Joomla includes JSON and base64 in this budget. Hosts may impose smaller limits.
- Optional optimization requires ImageMagick 7 (`magick`) on the router. It re-encodes JPEG, PNG and WebP, applies orientation, strips metadata and fits within 1920 × 1920. Use the default `false` for animated images or to preserve metadata. Review the output size. GIF and PDF pass through unchanged.
- Names use the uploaded SHA-256. A repeated hash reuses the first receipt and metadata. Lookups use the WordPress slug or Joomla local-images path. This covers previous uploads through this workflow with unchanged names. It does not scan arbitrary existing files. Avoid concurrent uploads of the same content.
- Inspect `uploaded`, `duplicate`, `failed`, `unknown` and `pending` results. A failed or uncertain write stops the batch. Check the library and preview again before retrying. Successful uploads remain. Joomla paths assume the standard local-images adapter.

### Custom field values

Use `fields/list` with a Joomla `article_id` or WordPress `post_id` (ACF required). Pass a returned string `field`, the target, a string `value` and the list ETag as `if_match` to `fields/update`. Only entries with `writable=true` can change. One field per call. Check the refreshed value and ETag. Field definitions and nested data are outside this operation.

Supported types include plain text, textarea, HTTP(S) URL, radio and single select. Joomla also handles integer fields and requires nonempty values. ACF supports email and numbers. Use the returned choice keys. ACF conditional, repeated and protected fields are read-only.

### WordPress classic menus

Call `menu/item-list` without arguments to discover menus and with `menu_id` to read items including drafts. Send the menu ID and ETag as `if_match` to `menu/item-save`. Use `create` with title, link and optional parent_id for a draft custom link. Use `update` with id and title, link (custom only) or status (draft or publish). Explicit `convert` with id, title and link detaches a page reference. Use `order` with id and after_id for siblings. Review any affected children. Multiple writes may be needed. On failure, reread before retrying. Block navigation is outside this tool.

### Joomla menus

Use an administrator credential. `menu/item-list` accepts optional `id` or `menutype` filters. Pass its site menu tree ETag as `if_match` to `menu/item-save`. Choose one operation.

- `create` adds an unpublished URL item. Supply `menutype`, `title`, `alias` (lowercase ASCII letters, digits and hyphens) and `link` (HTTP(S), root-relative path or fragment). For an article link, replace `link` with `article_id`. Optional fields are `language` and `parent_id`.
- `update` takes `id` and a title, link or `published` (0 or 1). Home publication and hiding a parent with published children are refused. Only URL items accept link changes.
- `order` places `id` after its sibling `after_id`.
- `associate` takes `id` and the complete list of peer IDs in `associations`, one item per language. Enable Language Filter and item associations first. An empty array detaches this item and preserves the remaining group.

Read back the item and affected peers. Joomla handles tree creation and ordering with its own locks. If a structural change fails, inspect the tree before retrying.

### Style backups

Check `system/diagnose` under `yootheme.style_snapshot` on Joomla or `services.yootheme.style_snapshot` on WordPress or `snapshot_readiness` in Style reads, sources and router previews. When `ready=false`, resolve the reported filesystem issue before applying a style. The write still checks the backup at execution time.

## Restricted profiles

Both hosts accept optional per-site tokens. Use a distinct random token per site and profile (32 random bytes encoded as hex) and store it in 1Password. Configure only its lowercase SHA-256 hex digest on the host as a PHP constant or environment variable. Hash the exact token without a trailing newline. Leave both settings absent to disable these profiles.

- `MIRASAI_MONITOR_TOKEN_SHA256` allows system info and diagnosis, sandbox and elevation status, and template audit.
- `MIRASAI_BUILDER_TOKEN_SHA256` adds layout and element reads, schema inspection, property updates, add, move, clone, transfer and delete. Use it only with trusted editors. It can change live markup across the site. Database queries, sandbox execution, menu changes, Style writes and snapshot restores require other credentials.

Send the original token over HTTPS in `X-Joomla-Token` on Joomla's MirasAI plugin or standalone endpoint, or `X-MirasAI-Token` on WordPress. These profiles apply to MirasAI tools independently of CMS user roles. Check the filtered `tools/list` for actual access. Remove the corresponding digest to revoke the token and reload the PHP environment if needed.

## Delegated client accounts

For the direct OAuth access, see [OAuth setup and compatibility limits](oauth.md). The following instructions cover manual credentials.

An administrator opens **Accessos i permisos de clients** in MirasAI on the target site. Choose an active CMS user, a role and the individual tools. Give the client only the credential displayed on creation or rotation. The CMS stores a digest. Editing rights keeps the credential and invalidates pending previews. Rotation replaces the credential and revocation removes the grant. Disable or revoke access when a user leaves.

| Role ceiling | Additional tools available for selection |
| --- | --- |
| Consulta | Scoped content, fields, SEO, Builder and selected colors. Each global read requires an explicit grant. |
| Editor | Color proposals, history and reversal, `fields/update`, `template/element-update-props` for plain text in text and headline nodes |
| Avançat | `template/element-move` within the same layout, `content/update` for publication status on WordPress pages or Joomla articles |

Existing grants keep their saved tool selections. The editorial, SEO, designer and maintenance presets select Consulta and replace the checked tools only when applied. The maintenance preset selects only system information and diagnosis. Review the selection and scope before saving. Changing roles clears incompatible selections.

Choose explicit content IDs or direct categories for scoped tools. Either match qualifies, exclusions always win and native permissions still apply. Category grants include future content in the category. Select the corresponding read tool for each write.

- `content/list` accepts a limit from 1 to 100 (default 20). WordPress lists published pages by default or published posts with `post_type=post`. Joomla lists authorized articles. Only the returned rows count. The list excludes translation associations and private metadata.
- `content/read` accepts an authorized ID. Builder content is omitted unless the grant also includes `template/read`. For fields, select `fields/list` and explicit ACF keys or Joomla field IDs.
- `template/element-list` and `template/element-read` inspect an authorized `article_id` or `post_id`. Global keys, modules and widgets are unavailable through these scoped tools.
- `style/read` exposes only the selected global color overrides. Specify 1 to 20 permitted variables. It does not expose the stylesheet.
- SEO tools remain scoped to authorized content IDs.

**Site-wide grants** can disclose information outside the selected content. Grant each separately. Use `menu/item-list` for navigation, `template/list` for global templates and `template/read` for a template key. WordPress can also list post layouts when explicitly requested with `storages` and read a layout by `post_id`. Post access checks still apply. `system/info` and `system/diagnose` return a restricted version and theme summary.

`template/style-read` grants site-wide style access. With `include_custom_less=true`, it returns custom Less and attempts to read compiled CSS (up to 2 MiB of UTF-8 from the active theme). Inspect `compiled_css_status` before using the value. Inactive YOOtheme returns `yootheme_inactive`. Reading the stylesheet does not compile it.

Check `access/me` and `tools/list` on each host. Successful delegated calls and discovery return the assigned role in `result.profile` (`viewer` for Consulta). Callers must still check errors and the actual tool selection. The manual credential uses the existing `mcl1.` format. No additional site token is needed.

Use the same HTTPS token headers as the restricted profiles above. Give a client a dedicated router registry, one site and a separate credential source. Keep the technical registry and its secrets outside the client's environment.

```json
{
  "schema_version": 1,
  "client_only": true,
  "sites": [{
    "site_id": "client",
    "label": "Client",
    "platform": "wordpress",
    "url": "https://example.org/wp-json/mirasai/v1/mcp",
    "token_env": "MIRASAI_CLIENT_TOKEN"
  }]
}
```

For Joomla use platform `joomla` and the site's MirasAI endpoint. The router accepts `token_env` or `token_ref` in this mode and omits its own tools. The host checks access on every call, including calls made directly over HTTP.

### Editorial workflow for delegated users

Start with `access/me` and `tools/list`. The client can call an underlying write tool with `dry_run=true` to validate input. Direct confirmation is blocked. Use one proposal per operation. Content stays on the host. A draft stores the intended operation, original ETag, comparison and inverse in the current site's database. It creates no CMS post or article.

1. Read the assigned target and pass its ETag as `if_match` inside `changes/create`. For example, a WordPress field change takes the following arguments.

   ```json
   {"tool":"fields/update","arguments":{"post_id":12,"field":"field_hours","value":"Monday","if_match":"<etag>"}}
   ```

2. Call `changes/preview` with the returned `change_id`. Show the user the target and the before/after values. Builder moves compare paths. Draft-only users stop here.
3. In supervised mode (editor default), the author calls `changes/submit`. A different administrator with an individual CMS identity finds the proposal in `changes/history`, previews it and explicitly confirms `changes/approve` with `change_id`, `preview_token` and `confirm_guarded_write=true`. Shared technical profiles cannot approve.
4. The author previews the approved proposal again. Autonomous users (advanced default) can proceed from the initial preview. After explicit client confirmation call `changes/apply` with the ID, that author's preview token and `confirm_guarded_write=true`. A token is specific to the identity, operation and proposal state. The server rechecks the grant, CMS permissions and ETag. Applied edits to published content can immediately reach visitors.
5. Reread the target. For a conflict create a fresh proposal. If the state is `applying` or `needs_review`, inspect the target before taking any further action. A lost response may follow a successful write.
6. `changes/history` considers the latest 100 records for that identity (site-wide for administrators) and filters by current scope. Use `changes/preview` for the comparison and `changes/revert` on an applied ID to prepare a new inverse draft with the post-write ETag. It follows the same approval path. A later modification can prevent reversal.

The supported operations are scalar fields with a restorable value, existing plain text in text/headline nodes, moves within one parent and supported page/article publication states. The server refuses proposals it cannot safely reverse. The comparison is a data diff, not a rendered copy. The workflow records delegated operations only. Technical writes and native CMS changes retain their own audit mechanisms. An already-open Builder can still save an older layout over an applied edit (see [F-050](yootheme-builder-findings.md#f-050--un-builder-obert-pot-desfer-una-escriptura-de-mirasai-en-desar)).

Grant changes invalidate pending confirmations. Revocation does not erase the audit history. WordPress stores changes as non-autoloaded site options and Joomla uses user profile rows. These records contain content, including earlier values. Access to database exports must be restricted. There is no automatic expiry.

## Depends on

**Host HTTP**

- Full MCP access uses a WordPress Application Password with `manage_options` or a Joomla Super User API token. Restricted profiles use separate credentials.
- Anonymous `401`/`503` is a lock or missing auth, not “plugin missing”. Locked staging sites often 503 the frontend and unauthenticated REST while authenticated MCP still works.
- The files on disk. A GitHub Release ZIP older than this playbook will not mention it.

**Router (the only Style compiler)**

- A **local** Node.js 20+ process running `@miras/mirasai-mcp`.
- `sites.json` entry for **this** `site_id`. `default_site_id` may be a different site — pass `site_id` on every call.
- `style_worker_sha256` pinned to **that** site’s `assets/admin/js/worker.js`. Re-pin after a YOOtheme upgrade (`style_worker_hash_mismatch` is a stop, not a prompt to skip the pin).
- Host credentials (`op://` or env). A pin without credentials still cannot call the host.

**mcp2cli**

- Same as whichever URL or stdio target you passed.
- `--dry-run` is `store_true`. Omitting it still sends `dry_run=true` to the tool. A real write needs JSON with `dry_run=false` and `confirm_guarded_write=true` (typically `--stdin`).
- With `--stdin`, put `site_id` inside the JSON body. Upstream mcp2cli (up to 3.7.0) drops every flag, `--site-id` included, when `--stdin` is given, and the router falls back to `default_site_id` without an error.

**SSH**

- A working **user** key, not a `Host` alias that forces root.
- CageFS WP-CLI when the account is jailed.
- Can backup, read the CSS header, purge page cache. Cannot regenerate YOOtheme CSS.

**WordPress Style storage**

- Live Style JSON is `theme_mods_{get_stylesheet()}.config` once that stylesheet has initialized its own config.
- A child theme is **not** `theme_mods_yootheme`. Writing the parent row while `get_theme_mod('config')` reads the child aborts with `stale_etag` / “Style config changed at the write gate”.
- A freshly activated child can have no config yet and read the parent as a fallback. In that state `style-read.storage` reports `inherited_from_parent=true` and `write_safe=false`; stop rather than mutating the parent implicitly.
- The `yootheme` option holds Builder templates, not Style.

**Proof of a Style write**

- `style-read` shows the new var and `storage.option`.
- `style-read.compiled.config_freshness.state` is `fresh` after a router-controlled write. `stale` proves later config drift; `unknown` means no usable provenance or CSS changed outside the router.
- CSS first line: `/* YOOtheme Pro v… compiled on <ISO8601> */` moved.
- `#fff` vs `#FFFFFF` (and similar hex minify) may leave CSS bytes unchanged. That is not a failed write. Do not use a screenshot as the test.

## Do not enter these loops

1. **Customizer `save()` with `dirty=false`** — returns success and writes nothing. `change()` only marks dirty; it does not start less.js. Touch a real control and undo only as a last-resort browser path when the router is unavailable.
2. **WP-CLI / SQL Style config** — updates the DB; the site keeps serving stale `theme.<id>.css` forever. `style-read.stale_sources` stays `false`, but router provenance now makes `compiled.config_freshness.state=stale` when the CSS artefacts still match the last controlled compile.
3. **Host `template/style-update` without compiled CSS** — that tool stores CSS the router already compiled. It is not a compiler.
4. **Treating mcp2cli → host as the router** — you will see `template/style-*` and miss `mirasai/style-*`.
5. **Writing `theme_mods_yootheme` on a child theme** — CAS compares the wrong option. Use `storage.option` from `style-read`.
6. **Omitting `site_id` or skipping a worker re-pin** — compile/write hits the default site, or refuses the worker.
7. **Omitting `dry_run=false` in JSON** — the call succeeds as a dry-run; disk unchanged.
8. **Writing while `storage.write_safe=false`** — the child has no initialized config and reads the parent fallback. Stop and initialize the child through a separate guarded workflow.

## Last-resort browser recipe

Only when `mirasai/style-preview` is not in `tools/list`:

1. Do not write Style config first and hope.
2. Open the Customizer (`&site=<url>`), wait for the iframe.
3. Change a real control and undo it.
4. `await window.yootheme.store.useConfigStore().save()`.
5. Check `/* YOOtheme Pro v… compiled on … */` on the CSS file.
6. Purge page cache: `site/cache-purge`, or WP Rocket's `rocket_clean_domain()` over SSH.

Prefer installing `@miras/mirasai-mcp` with a pinned `style_worker_sha256` over this recipe.

## Router destination and write outcomes

With several configured sites, pass `site_id` for every write tool, including
its dry run. An unknown tool or one without reliable read-only metadata also
requires it. Reads may use the default. A router scoped with `--site-id` or a
registry with one site keeps its existing implicit destination.

A batch containing any write requires its top-level `site_id` before any call
runs. A read-only batch may use the default. Router batches are sequential,
not transactional: earlier successful writes remain saved after a later error.
Never replay a whole batch to recover from a partial failure.

An MCP error does not prove that nothing was saved. The router preserves host
results, including partial-write evidence. If transport fails after dispatch,
`write_state: unknown` means read the target and reconcile before retrying;
`not_sent` means no execution request was sent. Style separates `write_state`
from `verification_state`: a confirmed save followed by failed readback reports
`saved` and `failed`, with the host result and ETag retained. A verified Style
update reports `saved` and `verified`. This verification checks the existing
readback contract; it does not replace public-page or visual verification.

## Bounded layout reads and binding diagnosis

On both hosts, `template/element-list` in `mode=full` accepts `subtree`
(an absolute path, default `root`), `max_depth` relative to that node (0 includes
only the selected node), and `limit` (default 500, maximum 2000). The response
contains `total` matching elements, `count`, `truncated` and `next_cursor`.
Repeat the same selector and filters with `cursor: next_cursor` to continue.
The cursor is tied to the complete layout ETag, target and filters; on
`stale_cursor`, restart the read. Paths are never rebased. Joomla keeps its
`max_results` alias and `fields` projection. Outline and bindings-only retain
their existing shape; paging arguments on those modes are rejected explicitly.
This bounds response size, not the cost of loading the CMS layout.

`template/render-check` adds `binding_diagnostics` per stored binding:

- `disabled`: names the disabled node or ancestor in `disabled_by`.
- `context_required`: use a concrete post/article, or a real listing URL.
- `rendered_with_empty_fields`: rendered instances exist, but the named bound
  properties are empty in every instance.
- `rendered`: instances survived and no mapped property is empty in all of them.
- `not_rendered_unknown_cause`: no instance survived; inspect source arguments
  and display conditions before changing anything.

`rendered_instances` counts transformed nodes with the same stored path. It is
not a database row count, especially under nested repetitions.
`source_item_count` remains null: the transformed tree cannot distinguish a
zero-row query from records removed by display conditions. The diagnostics do
not run a second source query or infer visitor visibility from draft rendering.
