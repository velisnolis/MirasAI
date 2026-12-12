# MirasAI WordPress Host

This package is the WordPress host plugin for the MirasAI multi-platform architecture.

Current internal version: `0.21.0`.

It is not a wrapper around Novamira or the WordPress MCP Adapter. It implements the MirasAI Host MCP Contract directly so the local `@miras/mirasai-mcp` router can treat WordPress and Joomla hosts consistently.

## Endpoint

```text
/wp-json/mirasai/v1/mcp
```

## Build

```bash
npm run lint:php
npm run build:zip
```

The ZIP is written to:

```text
dist/mirasai-wp-0.21.0.zip
```

Authenticate with:

```text
Authorization: Basic base64(username:application-password)
```

The authenticated WordPress user must have `manage_options`.

This mirrors the Joomla host model: the secret belongs to a CMS user, is revocable/rotatable in the CMS, and access is gated by CMS permissions.

Fallback development auth is still supported:

```text
X-MirasAI-Token: <token>
```

Fallback token sources:

- `MIRASAI_WP_TOKEN` PHP constant
- `MIRASAI_WP_TOKEN` environment variable
- `mirasai_wp_token_hash` WordPress option, checked with `wp_check_password()`

The WordPress admin dashboard includes a compact onboarding surface for:

- generating and revoking MirasAI WordPress Application Passwords;
- copying direct HTTP MCP config snippets for Codex/Claude-style clients and JSON clients;
- checking endpoint, tool, YOOtheme, multilingual, sandbox, and elevation status;
- toggling the dangerous-execution control plane. This toggle records the
  current domain and exposes `sandbox/execute-php` only while the domain lock
  matches.

## WP-CLI onboarding helpers

- `wp mirasai worker-hash [--format=json|text]`: reports the installed YOOtheme Pro version and `worker.js` SHA-256.
- `wp mirasai onboard --user=<id|login|email> [--site-id=SLUG] [--label=LABEL] [--basic-ref=op://...] [--dry-run]` (or `--account=<id|login|email>`): checks `manage_options`, Application Passwords availability, endpoint URL, and `worker.js` hash. Reads WP-CLI's global `--user` (or `--account`). Run with `--dry-run` first and confirm 1Password is unlocked before creating the password; live mode outputs `basic_value`, a ready `mirasai-router add-site ... --verify` command (without embedding the secret), and a `revoke_command` with the UUID in case saving fails.

## Post-update checks

Panopticon calls these routes around a manual update. They are plain REST routes, not MCP tools.

```text
POST /wp-json/mirasai/v1/checks/logs
POST /wp-json/mirasai/v1/checks/logs/compare   {"cursor": "..."}
POST /wp-json/mirasai/v1/checks/cache/purge
```

- **Auth:** any user with `manage_options`. The Panopticon connector's token logs in an administrator on every REST request, so the panel needs no second secret.
- **Logs:** new entries since a signed cursor in `error_log`, `wp-admin/error_log`, `wp-content/debug.log` and the file `error_log` in php.ini points to, wherever it is. Counts only: never a message or a path. A new fatal is an `issue`; other levels are only counted, because busy sites log them on ordinary requests. `covered: false` means PHP does not write to any of them.
- **Cache:** empties WP Rocket, IONOS Performance and the object cache. A non-empty `advanced-cache.php` that nothing here can empty is reported as `unsupported`, so the check says its pages may be stale.

## Current Tools

- `system/info`
- `system/diagnose`
- `content/list`
- `content/read`
- `content/translate`
- `content/translate-batch`
- `content/update`
- `content/check-links`
- `content/audit-multilingual`
- `taxonomy/term-list`
- `taxonomy/term-translate`
- `wp/abilities/list`
- `wp/ability-call`
- `site/public-fetch`
- `site/cache-purge`
- `site/post-types`
- `template/list`
- `template/read`
- `template/summary`
- `template/render-check`
- `template/audit`
- `template/create`
- `template/layout-init`
- `template/set-status`
- `template/move`
- `template/duplicate`
- `template/element-list`
- `template/element-read`
- `template/element-types`
- `template/element-schema`
- `template/source-types`
- `template/element-source-read`
- `template/element-source-preview`
- `template/element-source-set`
- `template/element-source-delete`
- `template/element-add`
- `template/element-update-props`
- `template/element-move`
- `template/element-clone`
- `template/element-delete`
- `template/element-replace-children`
- `template/element-batch`
- `template/style-read`
- `template/style-sources`
- `template/style-create`
- `template/style-update`
- `template/translate`
- `template/widget-translate`
- `template/snapshot-list`
- `template/snapshot-restore`
- `menu/item-list` and `menu/item-save` for classic menus
- `fields/list` and `fields/update` for ACF post values
- `menu/position-list`
- `menu/position-assign`
- `acf/status`
- `acf/field-groups/list`
- `acf/field-group/read`
- `acf/post-fields/read`
- `acf/cpt/list`
- `acf/taxonomy/list`
- `db/schema`
- `db/query`
- `file/list`
- `file/read`
- `sandbox/status`
- `elevation/status`
- `sandbox/execute-php` (only listed when dangerous execution is enabled for the current domain)

Most tools are read-only. `wp/ability-call` is `safe_write` for explicit
allowlisted abilities, and YOOtheme write tools are `guarded_write`: they require
`if_match` plus `dry_run` or `confirm_guarded_write`.

`sandbox/status` and `elevation/status` report the sandbox directory, safe-mode
marker, PHP lint availability, and domain-locked dangerous-execution control
state.

`sandbox/execute-php` is hidden unless dangerous execution is enabled for the
current domain. It executes PHP in-process through `eval()` with WordPress
runtime access and DB transaction wrapping. This is not an isolated security
sandbox. Each call must pass `confirm_execute_php=true`.

`content/translate` is a `safe_write` tool for WPML/Polylang sites. It creates
or updates a target-language post/page from a source post, requires the source
`if_match` etag from `content/read` or `content/list`, supports `dry_run:true`,
and does not auto-translate. For YOOtheme Builder posts, call `content/read`
first and pass `yootheme_text_replacements` keyed by
`yootheme_translatable_nodes[].replacement_key`.

`content/translate-batch` runs multiple `content/translate` work items in one
call. It defaults to `dry_run:true`; batch writes require `dry_run:false` plus
`confirm_safe_write:true`.

`content/audit-multilingual` is read-only. It detects Polylang or WPML, reports
languages and missing post translations, and returns an explicit warning when no
supported multilingual provider is active.

`taxonomy/term-list` and `taxonomy/term-translate` provide the WordPress-side
equivalent of Joomla category translation for categories, tags, and custom
taxonomies. `taxonomy/term-translate` requires the source `if_match` etag from
`taxonomy/term-list` and supports `dry_run:true`.

`content/check-links` is read-only in the WordPress host. It reports internal
links that resolve to missing/unpublished content, unresolved internal URLs, or
wrong-language targets when Polylang/WPML is active.

`wp/abilities/list` is the first native-capabilities bridge. It discovers
WordPress Abilities API abilities registered by core, plugins, or themes. It
also reports `mirasai_policy` for each ability so agents can see whether
`wp/ability-call` will allow it before attempting execution.

`wp/ability-call` is classified as `safe_write`. It executes abilities that
declare `meta.annotations.readonly=true`, plus a narrow MirasAI allowlist of
non-destructive `ai/*` generation abilities. Destructive abilities and unknown
non-readonly abilities are blocked even if WordPress itself knows how to execute
them. Pass `dry_run:true` to validate the policy and inspect schemas without
executing the ability.

The `template/*` tools cover YOOtheme Builder discovery plus guarded writes.
Unlike `yt-builder-mcp`'s template-first surface, MirasAI models a layout target
as one of `key`, `post_id`, or `widget_id` from the start:

- `key`: a YOOtheme template in `wp_option('yootheme').templates`
- `post_id`: a WordPress post/page layout when YOOtheme stores one in known post
  meta or an embedded JSON comment
- `widget_id`: a YOOtheme Builder widget instance from `widget_builderwidget`

This keeps the WordPress host aligned with the Joomla host, where the same
element tools can operate on templates, articles, and Builder modules.

`template/source-types` introspects the installed YOOtheme Dynamic Source
GraphQL runtime when available, including WordPress, ACF, filesystem and other
source packages registered by the active theme/plugins. `template/element-source-read`
summarizes existing element bindings from `source`, `props.source`, or
`source_extended` without exposing the raw payload unless `include_raw:true` is
passed.

`template/read` and `template/element-list` accept `mode`. `full` (default) is
unchanged. `outline` returns a nested tree of `type`, `path`, `name`/`title`,
and `children` with no props. `bindings_only` returns only nodes with a
Dynamic Source binding, using the same summary as `template/element-source-read`.
The etag is always the full layout.

Both modes carry `status` on an element the Builder keeps but does not output,
and `outline` adds `has_source_binding`; each is omitted when the element
renders and carries no binding. `bindings_only` is flat, so it also reports
`disabled_by`, the nearest self-or-ancestor that is disabled.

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

`template/element-source-preview`, `template/element-source-set`, and
`template/element-source-delete` are guarded Dynamic Source write tools.
Real writes require `if_match` plus `confirm_guarded_write:true`; `dry_run:true`
returns the same before/after shape without changing the YOOtheme layout.

`template/element-add`, `template/element-update-props`,
`template/element-move`, `template/element-clone`, and
`template/element-delete` are the general guarded element write tools. They use
the same target model (`key`, `post_id`, or `widget_id`) and the same
`if_match` + `dry_run` + `confirm_guarded_write` workflow as the Dynamic Source
tools, so they can operate on templates, page/post Builder layouts, and
YOOtheme Builder widgets without changing unrelated layout storage.

`template/element-replace-children` swaps every child of one element in a
single write (`path` defaults to `root`, which rebuilds the page), and
`template/element-batch` applies several of these operations in order under one
`if_match`, all or nothing. Every write returns `new_etag`, the `if_match` of
the next one. A write to a page or post also regenerates the plain HTML YOOtheme
keeps in `post_content` in front of the layout and reports it as
`fallback_content` (`regenerated` or `stale`).

A path counts the position among all the children of the parent, not among
those of the same type. A path that does not resolve comes back with
`resolved_path`, `available_children` and, when it can be told, `did_you_mean`.

`template/element-move` takes exactly one placement. `target_parent_path`
appends or prepends under a parent; `before_path` and `after_path` place the
element next to a reference sibling and derive the parent from it. Composing a
page needs the second form, because inserting between two existing elements
cannot be expressed with append and prepend alone. A sibling path was chosen
over a numeric index because it survives structural change and reads
unambiguously in a log.

Every tool rejects arguments it does not declare, with a `unknown_argument`
code and a suggestion when the name is close to a real one. Silently dropping
an unknown argument and still answering `action: updated` is the worst failure
mode this surface has: the response says the write happened, so debugging
starts everywhere except the argument list.

`template/style-read` and `template/style-sources` inspect the active Style,
available styles, Less inputs, overrides, compiled CSS freshness, and relative
assets without exposing the YOOtheme API key. `stale_sources` is a Less-file
mtime heuristic; config-only edits do not flip it. `template/style-update` does
not compile LESS: the local router compiles LTR/RTL first, binds the dry-run to
those CSS hashes, and the host snapshots state, validates relative assets,
writes through compare-and-swap, clears caches, and verifies readback.

After install, call `system/diagnose` and follow `playbook` in
[agent routes after installing MirasAI](../../docs/agent-routes.md) instead of
Customizer or WP-CLI Style writes. Style config is
`theme_mods_{stylesheet}.config`; a child theme is not `theme_mods_yootheme`.

`template/style-create` is WordPress-only. It can scaffold a YOOtheme child
theme and create a versionable `less/theme.<id>.less` source after dry-run,
fresh `if_match`, and confirmation. It does not activate the child theme,
select the new Style, or compile live CSS.

`template/translate` creates or updates a target-language copy of a YOOtheme
template (`key` storage only). It does not auto-translate: call `template/read`
first, use its `translatable_nodes[].replacement_key` values to provide
`yootheme_text_replacements`, and then apply with the guarded write workflow.
It requires WPML or Polylang language metadata so the target language can be
validated.

`template/widget-translate` does the same for YOOtheme Builder widgets stored in
`widget_builderwidget`. It creates or updates a translated widget instance,
marks it with the target language, and can place a new widget after the source
widget in the same sidebar. It uses the guarded write workflow and supports
`dry_run:true`.

The `acf/*` tools are read-only and optional. On sites without ACF they return
`available:false`; on sites with ACF/ACF PRO they expose field group schemas,
post field values, ACF-managed CPTs/taxonomies, and any ACF abilities registered
in the WordPress Abilities API.

## Next Steps

- Extend YOOtheme parity with save transforms and stronger cache invalidation.
- Extend the abilities policy only after mapping broader WordPress ability
  permissions into the MirasAI risk model.
- Add higher-level onboarding around router registration and worker-hash pinning.
