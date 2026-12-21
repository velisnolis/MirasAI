import { mediaTool, uploadMedia } from './media-upload.mjs';
import { readFileSync } from 'node:fs';
import { findSite, validateRegistry } from './config.mjs';
import { MirasaiHostClient, setUpstreamClient, unexpectedPreflightResult } from './site-client.mjs';
import { previewStyle, updateStyle, verifyCompiledStyle } from './style-preview.mjs';

const ROUTER_VERSION = JSON.parse(readFileSync(new URL('../package.json', import.meta.url), 'utf8')).version;

export function createRouterHandler(registry, options = {}) {
  if (registry.client_only === true && validateRegistry(registry).length) {
    throw new Error('Invalid client_only registry.');
  }
  // A short-lived CLI must scope discovery before tools/list, not only the
  // subsequent tools/call. Otherwise discovery resolves every site's secrets.
  if (options.siteId !== undefined) {
    if (typeof options.siteId !== 'string' || options.siteId.trim() === '') {
      throw new Error('A nonempty site_id is required for a scoped router.');
    }
    const site = findSite(registry, options.siteId);
    registry = {
      ...registry,
      default_site_id: site.site_id,
      sites: [{ ...site, default: true }],
    };
  }
  const clientFactory = options.clientFactory ?? ((site) => new MirasaiHostClient(site, { clientOnly: registry.client_only }));
  const clientCache = new Map();
  const cachingFactory = (site) => {
    const cached = clientCache.get(site.site_id);
    if (cached !== undefined) {
      return cached;
    }

    const client = clientFactory(site);
    clientCache.set(site.site_id, client);
    return client;
  };
  cachingFactory.evict = (site) => {
    clientCache.delete(site.site_id);
  };
  cachingFactory.fresh = (site) => clientFactory(site);

  return async function handleJsonRpc(request) {
    const id = request?.id ?? null;
    const method = request?.method ?? '';
    const params = request?.params ?? {};

    try {
      if (method === 'initialize') {
        setUpstreamClient(params?.clientInfo);

        return response(id, {
          protocolVersion: '2024-11-05',
          capabilities: {
            tools: {
              listChanged: false,
            },
          },
          serverInfo: {
            name: '@miras/mirasai-mcp',
            version: ROUTER_VERSION,
          },
          instructions: registry.client_only ? 'Use tools/list for your account. Preview changes and confirm with the returned token.' :
            'MirasAI MCP router. This process compiles YOOtheme LESS (mirasai/style-preview, mirasai/style-update, mirasai/style-verify) using each site\'s pinned worker.js. Host HTTP endpoints and mcp2cli pointed at a CMS URL do not compile.\n'
            + 'Call mirasai/host-diagnose (or system/diagnose) and follow playbook before Style work. Builder layouts stay on template/element-*. Style CSS writes use mirasai/style-update here — never Customizer save() and never WP-CLI/SQL config edits.\n'
            + 'Use mirasai/sites-list, mirasai/sites-test, and pin style_worker_sha256 before compiling. default_site_id is often another site: pass site_id on every call.\n'
            + 'Never infer a write result from a preview. style-preview returns the compiler output, with a raw Google Fonts @import and no @font-face; the save localizes it, exactly like a Customizer save. Verify by counting @font-face and fonts.googleapis in the SERVED css.',
        });
      }

      if (method === 'notifications/initialized') {
        return null;
      }

      if (method === 'ping') {
        return response(id, { status: 'ok' });
      }

      if (method === 'tools/list') {
        return response(id, await listAllTools(registry, cachingFactory, params));
      }

      if (method === 'tools/call') {
        return response(id, await callRouterTool(registry, cachingFactory, params));
      }

      return error(id, -32601, `Method not found: ${method}`);
    } catch (caught) {
      return error(id, -32603, caught instanceof Error ? caught.message : String(caught));
    }
  };
}

export function routerTools() {
  return [
    { ...mediaTool, annotations: guardedWriteAnnotations() },
    {
      name: 'mirasai/sites-list',
      description: 'List sites configured in the local MirasAI MCP router registry.',
      inputSchema: {
        type: 'object',
        properties: {},
      },
      annotations: readOnlyAnnotations(),
      metadata: {
        risk_level: 'read',
        workflow_hint: 'direct',
        surface: 'essential',
        platforms: ['joomla', 'wordpress'],
      },
    },
    {
      name: 'mirasai/sites-test',
      description: 'Run a read-only staged connection preflight for one configured host: DNS/TLS, HTTP, auth, initialize, tools/list, and system/diagnose when supported. Failures return structured classifications and next actions.',
      inputSchema: {
        type: 'object',
        properties: {
          site_id: {
            type: 'string',
            description: 'Configured site id. Reads default to the router default site; writes require site_id when several sites are configured.',
          },
        },
      },
      annotations: readOnlyAnnotations(),
      metadata: {
        risk_level: 'read',
        workflow_hint: 'direct',
        surface: 'essential',
        platforms: ['joomla', 'wordpress'],
      },
    },
    {
      name: 'mirasai/style-preview',
      description:
        'Compiles a YOOtheme Pro style with a candidate variable patch and reports what would change, without writing anything. This is the compiler. The CMS host cannot do this. mcp2cli must be pointed at this router (stdio), not at the host HTTP URL.',
      inputSchema: {
        type: 'object',
        properties: {
          site_id: { type: 'string', description: 'Configured site id. Reads default to the router default site; writes require site_id when several sites are configured.' },
          style_id: { type: 'string', description: 'Style to compile. Defaults to the active style.' },
          variation: { type: 'string', description: 'Style variation, applied as @internal-style. Defaults to the active one.' },
          vars: {
            type: 'object',
            description: 'Less variable overrides to preview, for example {"@global-primary-background": "#e85039"}.',
          },
          unset_vars: {
            type: 'array',
            items: { type: 'string' },
            description: 'Stored variable overrides to remove in the candidate.',
          },
          custom_less: { type: 'string', description: 'Replaces the stored custom Less for this preview.' },
          include_css: { type: 'boolean', description: 'Return the compiled CSS. Defaults to false; only sizes and hashes are reported.' },
        },
      },
      annotations: readOnlyAnnotations(),
      metadata: {
        risk_level: 'read',
        workflow_hint: 'direct',
        surface: 'essential',
        platforms: ['joomla', 'wordpress'],
      },
    },
    {
      name: 'mirasai/style-update',
      description:
        'Compiles and applies a guarded patch to the active YOOtheme Style. Do not call host template/style-update yourself and do not use the Customizer. Empty vars recompiles the current config. Run dry_run=true first.',
      inputSchema: {
        type: 'object',
        properties: {
          site_id: { type: 'string', description: 'Configured site id. Reads default to the router default site; writes require site_id when several sites are configured.' },
          style_id: { type: 'string', description: 'Active style id. Switching families is not supported; a site with no active style and no stored variables or custom Less may be given its first family.' },
          variation: { type: 'string', description: 'Style variation, applied as @internal-style. Defaults to the active one.' },
          vars: {
            type: 'object',
            description: 'Less variable overrides to set. Unmentioned stored overrides are preserved.',
          },
          unset_vars: {
            type: 'array',
            items: { type: 'string' },
            description: 'Stored variable overrides to remove.',
          },
          custom_less: { type: 'string', description: 'Replaces the stored custom Less. Omit to preserve it.' },
          if_match: { type: 'string', description: 'Fresh Style etag from style-read or style-preview.' },
          dry_run: { type: 'boolean', description: 'Defaults to true. Compiles and validates without writing.' },
          confirm_guarded_write: { type: 'boolean', description: 'Required with dry_run=false after reviewing the preview.' },
        },
        required: ['if_match'],
      },
      annotations: guardedWriteAnnotations(),
      metadata: {
        risk_level: 'guarded_write',
        workflow_hint: 'dry_run_confirm_if_match',
        surface: 'essential',
        platforms: ['joomla', 'wordpress'],
      },
    },
    {
      name: 'mirasai/style-verify',
      description:
        'Recompiles the active YOOtheme style exactly as configured and reports host freshness signals. Writes nothing. stale_sources can be a false negative after config-only edits; confirm with the CSS compiled-on header. Not a byte-for-byte comparison.',
      inputSchema: {
        type: 'object',
        properties: {
          site_id: { type: 'string', description: 'Configured site id. Reads default to the router default site; writes require site_id when several sites are configured.' },
          include_css: { type: 'boolean', description: 'Return the freshly compiled CSS. Defaults to false.' },
        },
      },
      annotations: readOnlyAnnotations(),
      metadata: {
        risk_level: 'read',
        workflow_hint: 'direct',
        surface: 'essential',
        platforms: ['joomla', 'wordpress'],
      },
    },
    {
      name: 'mirasai/batch',
      description:
        'Runs several tool calls against one site in this one router process and returns each result in order. Use it for independent calls, such as reading several layouts or auditing several pages: N calls cost one process start instead of N, which is what makes a CLI that starts the router per call slow. Calls run in order and the batch stops at the first failed one unless stop_on_error is false. The host checks each call exactly as if it were sent alone: a guarded write still needs its own if_match and dry_run or confirm_guarded_write. For several changes to one layout use template/element-batch, which applies them under one etag.',
      inputSchema: {
        type: 'object',
        properties: {
          site_id: { type: 'string', description: 'Configured site id for every call. Reads default to the router default site; writes require site_id when several sites are configured.' },
          calls: {
            type: 'array',
            description: `Tool calls to run in order, at most ${MAX_BATCH_CALLS}: [{"name": "template/read", "arguments": {"post_id": 12, "mode": "outline"}}]. Do not repeat site_id inside arguments.`,
            items: {
              type: 'object',
              properties: {
                name: { type: 'string' },
                arguments: { type: 'object' },
              },
              required: ['name'],
            },
          },
          stop_on_error: { type: 'boolean', description: 'Defaults to true. false runs every call and reports each failure.' },
        },
        required: ['calls'],
      },
      annotations: guardedWriteAnnotations(),
      metadata: {
        risk_level: 'guarded_write',
        workflow_hint: 'direct',
        surface: 'essential',
        platforms: ['joomla', 'wordpress'],
      },
    },
    {
      name: 'mirasai/host-diagnose',
      description: 'Run system/diagnose on one configured MirasAI host, including the agent playbook for Builder vs Style vs SSH routing.',
      inputSchema: {
        type: 'object',
        properties: {
          site_id: {
            type: 'string',
            description: 'Configured site id. Reads default to the router default site; writes require site_id when several sites are configured.',
          },
        },
      },
      annotations: readOnlyAnnotations(),
      metadata: {
        risk_level: 'read',
        workflow_hint: 'direct',
        surface: 'essential',
        platforms: ['joomla', 'wordpress'],
      },
    },
  ];
}

async function callRouterTool(registry, clientFactory, params) {
  const name = params?.name ?? '';
  const args = params?.arguments ?? {};

  if (args === null || typeof args !== 'object' || Array.isArray(args)) {
    return callToolResult({ error: 'Tool arguments must be an object.', code: 'invalid_arguments' }, true);
  }

  // Router-owned tools validate here; remote tools are checked by the host,
  // which sees the authoritative schema. Either way an argument a tool does
  // not declare stops the call instead of being quietly dropped.
  const rejection = rejectUndeclaredArguments(name, args);

  if (rejection !== null) {
    return callToolResult(rejection, true);
  }

  if (registry.client_only && isRouterToolName(name)) {
    return callToolResult({ error: 'Router tools are unavailable to clients.', code: 'tool_unavailable' }, true);
  }
  const destinationError = await requireWriteDestination(registry, clientFactory, name, args);
  if (destinationError) return callToolResult(destinationError, true);

  if (name === 'mirasai/media-upload') {
    const site = findSite(registry, args.site_id);
    const result = await uploadMedia(site, clientFactory(site), args);
    return callToolResult(result, !!result.error);
  }

  if (name === 'mirasai/sites-list') {
    return callToolResult({
      default_site_id: registry.default_site_id,
      warnings: registryWarnings(registry),
      sites: registry.sites.map((site) => ({
        site_id: site.site_id,
        label: site.label,
        platform: site.platform,
        url: site.url,
        default: site.default === true,
        token_source: tokenSourceForSite(site),
        style_worker_pinned: typeof site.style_worker_sha256 === 'string',
      })),
    });
  }

  if (name === 'mirasai/sites-test') {
    const site = findSite(registry, args.site_id);
    try {
      const client = typeof clientFactory.fresh === 'function'
        ? clientFactory.fresh(site)
        : clientFactory(site);
      const result = await client.test();
      return callToolResult(result, result.ok !== true);
    } catch {
      return callToolResult(unexpectedPreflightResult(site), true);
    }
  }

  if (
    name === 'mirasai/style-preview'
    || name === 'mirasai/style-verify'
    || name === 'mirasai/style-update'
  ) {
    const site = findSite(registry, args.site_id);

    const siteUrl = new URL(site.url).origin;
    const client = clientFactory(site);

    try {
      let result;

      if (name === 'mirasai/style-preview') {
        result = await previewStyle({
            client,
            siteUrl,
            styleId: typeof args.style_id === 'string' ? args.style_id : null,
            variation: typeof args.variation === 'string' ? args.variation : undefined,
            vars: args.vars && typeof args.vars === 'object' && !Array.isArray(args.vars) ? args.vars : {},
            unsetVars: Array.isArray(args.unset_vars) ? args.unset_vars : [],
            customLess: typeof args.custom_less === 'string' ? args.custom_less : undefined,
            includeCss: args.include_css === true,
            expectedWorkerSha256: site.style_worker_sha256,
          });
      } else if (name === 'mirasai/style-update') {
        result = await updateStyle({
          client,
          siteUrl,
          styleId: typeof args.style_id === 'string' ? args.style_id : null,
          variation: typeof args.variation === 'string' ? args.variation : undefined,
          vars: args.vars && typeof args.vars === 'object' && !Array.isArray(args.vars) ? args.vars : {},
          unsetVars: Array.isArray(args.unset_vars) ? args.unset_vars : [],
          customLess: typeof args.custom_less === 'string' ? args.custom_less : undefined,
          ifMatch: args.if_match,
          dryRun: args.dry_run !== false,
          confirmGuardedWrite: args.confirm_guarded_write === true,
          expectedWorkerSha256: site.style_worker_sha256,
        });
      } else {
        result = await verifyCompiledStyle({
            client,
            siteUrl,
            includeCss: args.include_css === true,
            expectedWorkerSha256: site.style_worker_sha256,
          });
      }

      return callToolResult(result, result.ok === false);
    } catch (caught) {
      return callToolResult({
        error: caught instanceof Error ? caught.message : String(caught),
        code: caught?.code ?? 'style_tool_failed',
        site_id: site.site_id,
        ...(caught?.code === 'no_style' ? {
          available_styles: caught.host_result?.available_styles ?? [],
          theme_version: caught.host_result?.theme_version ?? null,
        } : {}),
        ...(typeof caught?.expected_sha256 === 'string' ? { expected_sha256: caught.expected_sha256 } : {}),
        ...(typeof caught?.observed_sha256 === 'string' ? { observed_sha256: caught.observed_sha256 } : {}),
      }, true);
    }
  }

  if (name === 'mirasai/batch') {
    return callBatch(registry, clientFactory, args);
  }

  if (name === 'mirasai/host-diagnose') {
    const site = findSite(registry, args.site_id);

    if ((site.protocol ?? 'mirasai') === 'mcp') {
      return callToolResult({
        error: `Site ${site.site_id} is a standard MCP host and does not expose system/diagnose. Use mirasai/sites-test instead.`,
        code: 'tool_not_supported_on_protocol',
        site_id: site.site_id,
        protocol: 'mcp',
      }, true);
    }

    const result = await clientFactory(site).diagnose();
    return result;
  }

  return callRemoteTool(registry, clientFactory, name, args);
}

// Unknown tools are not assumed read-only. Consult the selected host's own
// metadata, never a merged catalogue whose first entry may be from another host.
function isReadTool(tool) {
  const risk = tool?.metadata?.risk_level;
  return risk === 'read' || (risk === undefined && tool?.annotations?.readOnlyHint === true);
}

async function requireWriteDestination(registry, factory, name, args) {
  if (Object.hasOwn(args, 'site_id') && (typeof args.site_id !== 'string' || !args.site_id.trim())) {
    return { code: 'invalid_arguments', error: 'site_id must be a nonempty string.' };
  }
  if (registry.sites.length <= 1 || args.site_id) return null;
  const own = routerTools().find((tool) => tool.name === name);
  if (own && isReadTool(own)) return null;
  async function readOnly(toolName) {
    const local = routerTools().find((tool) => tool.name === toolName);
    if (local) return isReadTool(local);
    const client = factory(findSite(registry));
    await hostExposesTool(client, toolName);
    return isReadTool(listedToolNames.get(client)?.get(toolName));
  }
  let safe = false;
  try {
    if (name === 'mirasai/batch' && Array.isArray(args.calls) && args.calls.length > 0) {
      safe = true;
      for (const call of args.calls) {
        if (!await readOnly(call?.name)) { safe = false; break; }
      }
    } else if (!own) safe = await readOnly(name);
  } catch { /* Without authoritative metadata, require an explicit destination. */ }
  return safe ? null : {
    code: 'site_id_required',
    error: 'With several configured sites, writes and tools not proven read-only require an explicit site_id, including previews of write tools.',
    site_ids: registry.sites.map((entry) => entry.site_id),
    write_state: 'not_sent',
    action_required: 'Select the intended site and repeat the call with site_id. Nothing was sent for execution.',
  };
}

async function listAllTools(registry, clientFactory, params = {}) {
  const surface = typeof params?.surface === 'string' ? params.surface : undefined;
  const remote = await discoverRemoteTools(registry, clientFactory, surface);
  const warnings = registryWarnings(registry);
  const metadata = {
    ...(remote.warnings.length > 0 ? { discovery_warnings: remote.warnings } : {}),
    ...(warnings.length > 0 ? { registry_warnings: warnings } : {}),
  };

  return {
    tools: [
      ...(registry.client_only ? [] : routerTools()),
      ...remote.tools,
    ],
    ...(Object.keys(metadata).length > 0 ? { metadata } : {}),
  };
}

function registryWarnings(registry) {
  return Array.isArray(registry.warnings) ? registry.warnings : [];
}

async function discoverRemoteTools(registry, clientFactory, surface = undefined) {
  const toolsByName = new Map();
  const warnings = [];

  await Promise.all(registry.sites.map(async (site) => {
    try {
      const client = clientFactory(site);
      const contractWarning = await checkHostContractVersion(client, site);
      if (contractWarning !== null) {
        warnings.push(contractWarning);
      }

      const result = await client.toolsList(surface === undefined ? {} : { surface });
      const tools = Array.isArray(result?.tools) ? result.tools : [];

      for (const tool of tools) {
        if (!isRemoteToolCandidate(tool) || isRouterToolName(tool.name)) {
          continue;
        }

        const merged = toolsByName.get(tool.name);
        if (merged === undefined) {
          toolsByName.set(tool.name, addSiteIdToTool(tool, site));
          continue;
        }

        toolsByName.set(tool.name, mergeRemoteTool(merged, tool, site));
      }
    } catch (caught) {
      clientFactory.evict?.(site);
      warnings.push({
        site_id: site.site_id,
        platform: site.platform,
        message: caught instanceof Error ? caught.message : String(caught),
      });
    }
  }));

  return {
    tools: [...toolsByName.values()].sort((left, right) => left.name.localeCompare(right.name)),
    warnings,
  };
}

async function checkHostContractVersion(client, site) {
  if (typeof client?.initialize !== 'function') {
    return null;
  }

  if ((site.protocol ?? 'mirasai') === 'mcp') {
    return null;
  }

  let result;
  try {
    result = await client.initialize();
  } catch (caught) {
    return {
      site_id: site.site_id,
      platform: site.platform,
      code: 'host_contract_version_check_failed',
      expected: '1',
      actual: null,
      message: `Could not check host_contract_version for ${site.site_id}: ${caught instanceof Error ? caught.message : String(caught)}`,
    };
  }

  const actual = result?.serverInfo?.host_contract_version;

  if (actual === '1') {
    return null;
  }

  return {
    site_id: site.site_id,
    platform: site.platform,
    code: 'host_contract_version_mismatch',
    expected: '1',
    actual: actual ?? null,
    message: `Host ${site.site_id} reports host_contract_version ${actual ?? 'missing'}, expected 1.`,
  };
}

async function callRemoteTool(registry, clientFactory, name, args) {
  if (typeof name !== 'string' || name.trim() === '') {
    return callToolResult({ error: 'Tool name is required.', code: 'invalid_arguments' }, true);
  }

  const site = findSite(registry, args.site_id);
  const remoteArgs = { ...args };
  delete remoteArgs.site_id;

  const client = clientFactory(site);

  let dispatched = false;
  let readOnly = false;
  try {
    if (!(await hostExposesTool(client, name))) {
      return callToolResult({
        error: `Tool ${name} is not exposed by site ${site.site_id}.`,
        code: 'tool_not_supported_on_platform',
        tool: name,
        site_id: site.site_id,
        platform: site.platform,
      }, true);
    }

    readOnly = isReadTool(listedToolNames.get(client)?.get(name));
    dispatched = true;
    return await client.callTool(name, remoteArgs);
  } catch (caught) {
    clientFactory.evict?.(site);
    return callToolResult({
      error: caught instanceof Error ? caught.message : String(caught),
      code: 'remote_tool_call_failed',
      ...(!readOnly ? { write_state: dispatched ? 'unknown' : 'not_sent', verification_state: 'not_verified', action_required: dispatched ? 'Read the target and reconcile its state before retrying. The request may have been saved; do not replay it blindly.' : 'No execution request was sent.' } : {}),
      tool: name,
      site_id: site.site_id,
      platform: site.platform,
    }, true);
  }
}

function isRemoteToolCandidate(tool) {
  return tool !== null
    && typeof tool === 'object'
    && !Array.isArray(tool)
    && typeof tool.name === 'string'
    && tool.name.trim() !== ''
    && tool.inputSchema !== null
    && typeof tool.inputSchema === 'object'
    && !Array.isArray(tool.inputSchema);
}

function addSiteIdToTool(tool, site) {
  const inputSchema = clonePlainObject(tool.inputSchema);
  const properties = clonePlainObject(inputSchema.properties ?? {});
  const required = Array.isArray(inputSchema.required) ? [...inputSchema.required] : [];

  properties.site_id = {
    type: 'string',
    description: 'Configured MirasAI site id. Reads default to the router default site; writes require site_id when several sites are configured.',
    enum: [site.site_id],
  };

  inputSchema.type = 'object';
  inputSchema.properties = properties;
  inputSchema.required = required.filter((field) => field !== 'site_id');

  return {
    ...tool,
    description: `[${site.platform}] ${tool.description ?? tool.name}`,
    inputSchema,
    metadata: mergeMetadata(tool.metadata, site),
  };
}

function mergeRemoteTool(existing, tool, site) {
  const existingSiteIds = existing.metadata?.site_ids ?? [];
  const siteIds = uniqueStrings([...existingSiteIds, site.site_id]);
  const platforms = uniqueStrings([...(existing.metadata?.platforms ?? []), site.platform]);
  const siteEnum = uniqueStrings([
    ...(existing.inputSchema?.properties?.site_id?.enum ?? []),
    site.site_id,
  ]);

  return {
    ...existing,
    description: stripPlatformPrefix(existing.description),
    inputSchema: {
      ...existing.inputSchema,
      properties: {
        ...existing.inputSchema.properties,
        site_id: {
          ...existing.inputSchema.properties.site_id,
          enum: siteEnum,
        },
      },
    },
    metadata: {
      ...existing.metadata,
      platforms,
      site_ids: siteIds,
      source_count: siteIds.length,
      risk_level: highestRisk(existing.metadata?.risk_level, tool.metadata?.risk_level),
    },
  };
}

function mergeMetadata(metadata, site) {
  const base = metadata !== null && typeof metadata === 'object' && !Array.isArray(metadata)
    ? clonePlainObject(metadata)
    : {};

  return {
    ...base,
    risk_level: base.risk_level ?? 'read',
    workflow_hint: base.workflow_hint ?? 'direct',
    surface: base.surface ?? 'advanced',
    platforms: uniqueStrings([...(Array.isArray(base.platforms) ? base.platforms : []), site.platform]),
    site_ids: [site.site_id],
    source_count: 1,
  };
}

function clonePlainObject(value) {
  if (value === null || typeof value !== 'object' || Array.isArray(value)) {
    return {};
  }

  return { ...value };
}

function uniqueStrings(values) {
  return [...new Set(values.filter((value) => typeof value === 'string' && value !== ''))];
}

function highestRisk(left = 'read', right = 'read') {
  const order = ['read', 'safe_write', 'guarded_write', 'dangerous_exec'];
  return order[Math.max(order.indexOf(left), order.indexOf(right), 0)];
}

function stripPlatformPrefix(description) {
  return typeof description === 'string' ? description.replace(/^\[[^\]]+\]\s+/, '') : description;
}

function isRouterToolName(name) {
  return typeof name === 'string' && name.startsWith('mirasai/');
}

function tokenSourceForSite(site) {
  if (site.token_ref !== undefined) {
    return '1password';
  }
  if (site.token_env !== undefined) {
    return 'env';
  }
  if (site.token_plain_dev !== undefined) {
    return 'plain-dev';
  }
  if (site.basic_ref !== undefined) {
    return 'basic-1password';
  }
  if (site.basic_env !== undefined) {
    return 'basic-env';
  }
  if (site.basic_plain_dev !== undefined) {
    return 'basic-plain-dev';
  }
  return 'none';
}

/**
 * Reject arguments a router tool does not declare.
 *
 * Returns null when the tool is not router-owned, or when the arguments are
 * acceptable. Only the top level is checked: the router's own schemas declare
 * free-form objects (`vars`) whose keys are Less variable names.
 */
function rejectUndeclaredArguments(name, args) {
  const tool = routerTools().find((entry) => entry.name === name);
  const properties = tool?.inputSchema?.properties;

  if (!properties || typeof properties !== 'object') return null;

  const accepted = Object.keys(properties);
  const issues = [];

  for (const key of Object.keys(args)) {
    if (!Object.hasOwn(properties, key)) {
      const suggestion = closestName(key, accepted);
      issues.push({
        code: 'unknown_argument',
        argument: key,
        message: suggestion
          ? `${key} is not an argument of this tool. Did you mean ${suggestion}?`
          : `${key} is not an argument of this tool.`,
        ...(suggestion ? { did_you_mean: suggestion } : {}),
      });
      continue;
    }

    const enumValues = properties[key]?.enum;

    if (Array.isArray(enumValues) && !enumValues.includes(args[key])) {
      issues.push({
        code: 'invalid_argument_value',
        argument: key,
        message: `${key} must be one of: ${enumValues.join(', ')}.`,
        accepted_values: enumValues,
      });
    }
  }

  if (issues.length === 0) return null;

  return {
    error: `${name} rejected the call: ${issues.map((issue) => issue.message).join(' ')}`,
    code: issues.some((issue) => issue.code === 'unknown_argument')
      ? 'unknown_argument'
      : 'invalid_argument_value',
    tool: name,
    issues,
    accepted_arguments: accepted,
    action_required: 'Nothing was applied. Fix the arguments and call the tool again.',
  };
}

function closestName(name, candidates) {
  let best = null;
  let bestDistance = Infinity;
  const budget = Math.max(2, Math.floor(name.length / 3));

  for (const candidate of candidates) {
    let distance = editDistance(name, candidate);

    // A shared prefix is a strong signal even when the tails diverge.
    if (sharedPrefixLength(name, candidate) >= 4) distance = Math.min(distance, budget);

    if (distance < bestDistance) {
      bestDistance = distance;
      best = candidate;
    }
  }

  return bestDistance <= budget ? best : null;
}

function editDistance(left, right) {
  let previous = Array.from({ length: right.length + 1 }, (_, index) => index);

  for (let i = 1; i <= left.length; i += 1) {
    const current = [i];

    for (let j = 1; j <= right.length; j += 1) {
      current[j] = Math.min(
        previous[j] + 1,
        current[j - 1] + 1,
        previous[j - 1] + (left[i - 1] === right[j - 1] ? 0 : 1),
      );
    }

    previous = current;
  }

  return previous[right.length];
}

function sharedPrefixLength(left, right) {
  const limit = Math.min(left.length, right.length);

  for (let index = 0; index < limit; index += 1) {
    if (left[index] !== right[index]) return index;
  }

  return limit;
}

// Names of the tools each host client has listed. A process that makes many
// calls asks the host for its list once, and again only for a name it has not
// seen yet, so a tool installed while the session is open is still found.
const listedToolNames = new WeakMap();

async function hostExposesTool(client, name) {
  let names = listedToolNames.get(client);

  if (names === undefined || !names.has(name)) {
    const available = await client.toolsList();
    names = new Map((Array.isArray(available?.tools) ? available.tools : []).map((tool) => [tool?.name, tool]));
    listedToolNames.set(client, names);
  }

  return names.has(name);
}

const MAX_BATCH_CALLS = 50;

async function callBatch(registry, clientFactory, args) {
  const calls = args.calls;

  if (!Array.isArray(calls) || calls.length === 0) {
    return callToolResult({ error: 'calls must be a non-empty list of {name, arguments}.', code: 'invalid_arguments' }, true);
  }

  if (calls.length > MAX_BATCH_CALLS) {
    return callToolResult({
      error: `A batch takes at most ${MAX_BATCH_CALLS} calls; got ${calls.length}.`,
      code: 'too_many_calls',
    }, true);
  }

  const site = findSite(registry, args.site_id);
  const stopOnError = args.stop_on_error !== false;
  const results = [];
  let failed = 0;

  for (const [index, call] of calls.entries()) {
    const problem = batchCallProblem(call, site);
    let outcome;

    if (problem !== null) {
      outcome = callToolResult({ error: problem, code: 'invalid_batch_call' }, true);
    } else {
      try {
        outcome = await callRouterTool(registry, clientFactory, {
          name: call.name,
          arguments: { ...(call.arguments ?? {}), site_id: site.site_id },
        });
      } catch (caught) {
        outcome = callToolResult({
          error: caught instanceof Error ? caught.message : String(caught),
          code: 'batch_call_failed',
        }, true);
      }
    }

    const ok = outcome?.isError !== true;
    // result is the payload a caller reads. A host that answers with more than one
    // text part, or with images or resources, keeps them all under content.
    const parts = Array.isArray(outcome?.content) ? outcome.content : [];
    const carriesMore = parts.length > 1 || parts.some((part) => part?.type !== 'text');
    results.push({
      index,
      name: typeof call?.name === 'string' ? call.name : null,
      ok,
      result: batchResultPayload(outcome),
      ...(carriesMore ? { content: parts } : {}),
    });

    if (!ok) {
      failed += 1;

      if (stopOnError) {
        break;
      }
    }
  }

  return callToolResult({
    site_id: site.site_id,
    transactional: false,
    action_required: 'Earlier successful writes remain saved. Reconcile failed or unknown outcomes before retrying; do not replay the whole batch.',
    call_count: calls.length,
    completed: results.length,
    failed,
    ...(results.length < calls.length
      ? { not_run: calls.length - results.length, note: 'Stopped at the first failed call. Calls after it were not sent.' }
      : {}),
    results,
  }, failed > 0);
}

function batchCallProblem(call, site) {
  if (call === null || typeof call !== 'object' || Array.isArray(call)) {
    return 'Each call must be an object with name and arguments.';
  }

  if (typeof call.name !== 'string' || call.name.trim() === '') {
    return 'Each call needs the name of a tool.';
  }

  if (call.name === 'mirasai/batch') {
    return 'A batch cannot contain another batch.';
  }

  const callArguments = call.arguments;

  if (callArguments !== undefined && (callArguments === null || typeof callArguments !== 'object' || Array.isArray(callArguments))) {
    return 'arguments must be an object.';
  }

  if (callArguments?.site_id !== undefined && callArguments.site_id !== site.site_id) {
    return `A batch runs against one site (${site.site_id}); this call names ${callArguments.site_id}.`;
  }

  return null;
}

function batchResultPayload(outcome) {
  if (outcome?.structuredContent !== undefined) {
    return outcome.structuredContent;
  }

  const text = Array.isArray(outcome?.content)
    ? outcome.content.find((part) => part?.type === 'text')?.text
    : undefined;

  if (typeof text !== 'string') {
    return outcome ?? null;
  }

  try {
    return JSON.parse(text);
  } catch {
    return text;
  }
}

function callToolResult(payload, isError = false) {
  return {
    content: [
      {
        type: 'text',
        text: JSON.stringify(payload, null, 2),
      },
    ],
    structuredContent: payload,
    ...(isError ? { isError: true } : {}),
  };
}

function readOnlyAnnotations() {
  return {
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
    openWorldHint: true,
  };
}

function guardedWriteAnnotations() {
  return {
    readOnlyHint: false,
    destructiveHint: true,
    idempotentHint: false,
    openWorldHint: true,
  };
}

function response(id, result) {
  return {
    jsonrpc: '2.0',
    result,
    id,
  };
}

function error(id, code, message) {
  return {
    jsonrpc: '2.0',
    error: {
      code,
      message,
    },
    id,
  };
}

export function writeMcpMessage(stream, payload, framing = 'headers') {
  const body = JSON.stringify(payload);

  if (framing === 'newline') {
    stream.write(`${body}\n`);
    return;
  }

  stream.write(`Content-Length: ${Buffer.byteLength(body, 'utf8')}\r\n\r\n${body}`);
}

export async function serveStdio(handler, input = process.stdin, output = process.stdout) {
  let buffer = Buffer.alloc(0);
  let framing = null;

  for await (const chunk of input) {
    buffer = Buffer.concat([buffer, chunk]);

    while (true) {
      if (framing === null) {
        const preview = buffer.toString('utf8');
        if (preview.trimStart() === '') {
          break;
        }
        framing = /^\s*Content-Length:/i.test(preview) ? 'headers' : 'newline';
      }

      let body = null;

      if (framing === 'headers') {
        const headerEnd = buffer.indexOf('\r\n\r\n');
        if (headerEnd === -1) {
          break;
        }

        const header = buffer.subarray(0, headerEnd).toString('utf8');
        const match = /^Content-Length:\s*(\d+)$/im.exec(header);
        if (match === null) {
          throw new Error('Missing Content-Length header.');
        }

        const length = Number.parseInt(match[1], 10);
        const messageStart = headerEnd + 4;
        const messageEnd = messageStart + length;

        if (buffer.length < messageEnd) {
          break;
        }

        body = buffer.subarray(messageStart, messageEnd).toString('utf8');
        buffer = buffer.subarray(messageEnd);
      } else {
        const lineEnd = buffer.indexOf('\n');
        if (lineEnd === -1) {
          break;
        }

        body = buffer.subarray(0, lineEnd).toString('utf8').trim();
        buffer = buffer.subarray(lineEnd + 1);

        if (body === '') {
          continue;
        }
      }

      const request = JSON.parse(body);
      const result = await handler(request);

      if (result !== null) {
        writeMcpMessage(output, result, framing);
      }
    }
  }
}
