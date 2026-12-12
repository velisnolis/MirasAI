# MirasAI MCP Router

`@miras/mirasai-mcp` is the local MCP router for MirasAI hosts.

It keeps the client-facing MCP surface in one place and routes calls to Joomla or WordPress host endpoints by `site_id`.

Current internal version: `0.21.0`.

This release implements the registry, secret resolution with in-memory TTL,
host probing, remote tool discovery, and a stdio MCP server that can expose
tools from multiple Joomla and WordPress hosts through one local MCP. Hosts
can speak either the MirasAI contract or the standard MCP Streamable HTTP
protocol (for example the WordPress MCP Adapter used by WP Rocket 3.23+,
Rank Math, and the WordPress AI plugin).

## Registry

Default path:

```text
~/.config/mirasai-mcp/sites.json
```

Example:

```json
{
  "schema_version": 1,
  "default_site_id": "joomla-example",
  "sites": [
    {
      "site_id": "joomla-example",
      "label": "Example Joomla",
      "platform": "joomla",
      "url": "https://joomla.example.com/api/v1/mirasai/mcp",
      "token_ref": "op://YOUR_VAULT/Example Joomla/api_token",
      "secret_ttl_seconds": 3600
    },
    {
      "site_id": "demo-wp",
      "label": "Demo WordPress",
      "platform": "wordpress",
      "url": "https://demo.test/wp-json/mirasai/v1/mcp",
      "token_env": "DEMO_WP_MIRASAI_TOKEN",
      "style_worker_sha256": "0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef"
    },
    {
      "site_id": "demo-wp-adapter",
      "label": "Demo WordPress (MCP Adapter)",
      "platform": "wordpress",
      "protocol": "mcp",
      "url": "https://demo.test/wp-json/mcp/mcp-adapter-default-server",
      "basic_ref": "op://vault/item/field"
    }
  ]
}
```

## Host protocols

Each site has an optional `protocol` field:

- `mirasai` (default): MirasAI host contract. `mirasai/sites-test` also runs
  `system/diagnose`, and discovery checks `host_contract_version`.
- `mcp`: standard MCP Streamable HTTP endpoint, such as the WordPress MCP
  Adapter (`/wp-json/mcp/mcp-adapter-default-server`). The router performs the
  spec `initialize` handshake lazily, captures the `Mcp-Session-Id` response
  header, and replays it on every later call from the same client. SSE
  (`text/event-stream`) responses are parsed. `system/diagnose` and
  `host_contract_version` checks are skipped. WordPress Application Passwords
  work as-is through `basic_ref`/`basic_env` (spaces in the password are
  accepted by WordPress).

Supported token sources:

- `token_ref`: 1Password reference resolved with `op read`
- `token_env`: environment variable name
- `token_plain_dev`: development-only clear token
- `basic_ref`: 1Password reference containing `username:application-password`
- `basic_env`: environment variable containing `username:application-password`
- `basic_plain_dev`: development-only clear Basic credentials

YOOtheme Style preview/verification additionally requires
`style_worker_sha256`: the SHA-256 of that site's
`assets/admin/js/worker.js`. The router reads the remote file first and returns
`style_worker_hash_required` with the observed hash when no pin exists. Review
that hash against a trusted installation or vendor package before storing it.
If the remote hash later changes, the router returns
`style_worker_hash_mismatch` and refuses to execute the bundle. This is
deliberate: the bundle runs in a separate permission-restricted process, but
Node's Permission Model is defense in depth rather than a complete sandbox.

1Password references are cached in memory by the running router process for
`secret_ttl_seconds`. The default is 3600 seconds. Set `secret_ttl_seconds: 0`
on a site, or `MIRASAI_MCP_SECRET_TTL_SECONDS=0` globally, to disable this cache.
The cache is never written to disk and is cleared when the router process exits.

## Commands

```bash
mirasai-mcp list-sites
mirasai-mcp add-site --site-id wp-example --label "Example WordPress" --platform wordpress --url https://wp.example.com/wp-json/mirasai/v1/mcp --basic-ref "op://YOUR_VAULT/Example WordPress/application_password" --secret-ttl-seconds 3600 --style-worker-sha256 HASH --default --verify
mirasai-mcp add-site --site-id demo-wp-adapter --label "Demo WP (MCP Adapter)" --platform wordpress --protocol mcp --url https://demo.test/wp-json/mcp/mcp-adapter-default-server --basic-ref op://vault/item/field --dry-run
mirasai-mcp pin-worker wp-example
mirasai-mcp pin-worker wp-example --confirm-sha256 HASH
mirasai-mcp set-default wp-example
mirasai-mcp test-site joomla-example
mirasai-mcp serve
```

For a task on one site, start `mirasai-mcp serve --site-id SITE_ID`. This
filters the process registry before discovery, so `tools/list`, local router
tools and remote calls cannot authenticate unrelated sites. An unknown or
empty scope fails; the registry on disk and other router processes stay intact.
An unscoped server retains the multi-site contract.

On this Mac, `mcp2cli-mirasai` / `api2cli mirasai` require an explicitly
approved `secret-task` lease and a `site_id` in the stdin JSON or `--site-id`.
The wrapper supplies the router scope before mcp2cli discovers tools. Use
`mirasai-mcp list-sites` for a local inventory without credentials.
These requirements apply to authenticated schema discovery as well as calls.
The wrapper never starts or renews a lease on its own.

Within `AI_SECRET_TASK_SOCKET`, credential resolution always goes through the
task reader. The router's own secret cache cannot outlive or bypass a stopped,
expired or denied grant. A missing compatible reader fails instead of falling
back to raw `op`. Local CLI task mode also rejects environment/plain credential
sources that cannot be checked against the task's exact-reference allowlist.

Use `--config /path/to/sites.json` to override the registry path.

`serve` speaks both MCP stdio framings and answers in whichever the client
uses: newline-delimited JSON (the MCP specification, used by Claude Desktop,
Cursor, and mcp2cli) and LSP-style `Content-Length` headers.

## Connection preflight

`mirasai-mcp test-site <site_id>` and the router tool `mirasai/sites-test` run
the same read-only preflight: `dns_tls`, `http`, `auth`, `initialize`,
`tools/list`, and `diagnose`. Every stage reports `status`, `http_status`,
`content_type`, `final_url`, `classification`, and `next_action`.

Failures return structured `ok: false` results instead of a generic JSON-RPC
exception. Any response body excerpt is capped at 300 characters;
`Authorization` and `Set-Cookie` are never serialized. Standard `mcp` hosts skip
`diagnose` because `system/diagnose` is MirasAI-specific. Use
`mirasai/host-diagnose` for the MirasAI runtime playbook after connectivity is
known to work.

## Current Scope

Implemented now:

- local site registry parsing
- secret resolution with process-local TTL for 1Password references
- authenticated host JSON-RPC calls
- `initialize`, `tools/list`, and `system/diagnose` host checks
- remote host tool discovery
- first-class remote tools with router-owned `site_id` argument injection
- remote `tools/call` proxying after host capability checks
- stdio MCP router with:
  - `mirasai/sites-list`
  - `mirasai/sites-test`
  - `mirasai/host-diagnose`
  - `mirasai/batch`
  - `mirasai/style-preview`
  - `mirasai/style-update`
  - `mirasai/style-verify`
- isolated, timeout-bounded YOOtheme worker execution with a per-site SHA-256 pin
- guarded Style writes with explicit `if_match`, dry-run by default, compiled
  CSS hash binding, private host snapshots, rollback, and post-write verification
- CLI commands for `list-sites`, `add-site`, `set-default`, `test-site`, and `serve`

`mirasai/batch` runs several tool calls against one site in one router process
and returns each result in order. It exists for clients that start the router
per call, such as a CLI: reading seven layouts costs one start instead of seven.
The calls are independent and the host checks each one as if it were sent
alone, so a guarded write inside a batch still needs its own `if_match` and
`dry_run` or `confirm_guarded_write`. It stops at the first failed call unless
`stop_on_error` is `false`. Several changes to one layout belong in the host's
`template/element-batch`, which applies them under one etag. Within a process
the router asks each host for its tool list once, and again only for a tool
name it has not seen.

The Style tools consume a platform-neutral host contract (`worker`, `base_url`,
imports, and overrides). Both the WordPress and Joomla hosts expose the same
read and guarded-write contract while keeping CMS-specific storage, snapshots,
compiled CSS targets, and worker paths inside the host adapter. A real update
requires `dry_run: false`, `confirm_guarded_write: true`, and the fresh Style ETag returned by
`template/style-read` or `mirasai/style-preview`.

`mcp2cli --transport streamable` against a host URL is the host, not this
compiler. Point mcp2cli at `mirasai-mcp serve` (stdio) for Style compile/write.
Always pass `site_id`; `default_site_id` may be a different site. mcp2cli
`--dry-run` is `store_true` — omitting it still sends `dry_run=true`. A real
write needs JSON with `dry_run: false` and `confirm_guarded_write: true`.
Put `site_id` inside that JSON too: upstream mcp2cli (up to 3.7.0) drops
every flag, `--site-id` included, when `--stdin` is given.
See [agent routes after installing MirasAI](../../docs/agent-routes.md).

The WordPress host additionally exposes guarded `template/style-create`. It
scaffolds a YOOtheme child theme when needed and writes a versionable
`less/theme.<id>.less` source after `dry_run` + `if_match` + confirmation. It
does not activate the child theme, select the new Style, or compile live CSS;
those remain explicit follow-up operations. Joomla supports the shared
read/sources/update contract, but not child-template creation.

Next steps:

- add live contract fixtures from Joomla and WordPress hosts
- add installer/onboarding helpers for common MCP clients
- add a one-command installer for the GitHub release tarball
