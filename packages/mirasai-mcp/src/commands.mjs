import { loadRegistry, loadRegistryOrEmpty, saveRegistry, findSite, upsertSite, setDefaultSite } from './config.mjs';
import { MirasaiHostClient } from './site-client.mjs';
import { createRouterHandler, serveStdio } from './mcp-stdio.mjs';
import { inspectStyleWorker } from './style-preview.mjs';

const SHA256_RE = /^[a-f0-9]{64}$/i;

export async function runCli(argv = process.argv.slice(2), io = defaultIo(), options = {}) {
  const clientFactory = options.clientFactory ?? ((site) => new MirasaiHostClient(site));
  const { command, args, configPath } = parseArgs(argv);

  if (command === 'help' || command === undefined) {
    io.stdout.write(helpText());
    return 0;
  }

  if (command === 'list-sites') {
    const registry = loadRegistry(configPath);
    io.stdout.write(`${JSON.stringify({
      default_site_id: registry.default_site_id,
      sites: registry.sites.map((site) => ({
        site_id: site.site_id,
        label: site.label,
        platform: site.platform,
        url: site.url,
        default: site.default,
        token_source: tokenSourceForSite(site),
        style_worker_pinned: typeof site.style_worker_sha256 === 'string',
      })),
    }, null, 2)}\n`);
    return 0;
  }

  if (command === 'add-site') {
    const registry = loadRegistryOrEmpty(configPath);
    const { flags } = parseFlags(args);
    const existing = registry.sites.find((candidate) => candidate.site_id === flags.siteId) ?? null;
    const site = siteFromFlags(flags, existing);
    const action = existing ? 'updated' : 'created';
    const next = upsertSite(registry, site, { makeDefault: flags.default === true || registry.sites.length === 0 });
    const normalizedSite = findSite(next, site.site_id);
    const targetPath = configPath ?? registry.config_path;

    let verify = undefined;
    if (flags.verify === true) {
      verify = await clientFactory(normalizedSite).test();
      if (verify.ok !== true) {
        io.stdout.write(`${JSON.stringify({
          saved: false,
          dry_run: flags.dryRun === true,
          action,
          config_path: targetPath,
          site_id: site.site_id,
          token_source: tokenSourceForSite(site),
          verify,
        }, null, 2)}\n`);
        return 1;
      }
    }

    if (flags.dryRun === true) {
      io.stdout.write(`${JSON.stringify({
        saved: false,
        dry_run: true,
        action,
        config_path: targetPath,
        site_id: site.site_id,
        default_site_id: next.default_site_id,
        token_source: tokenSourceForSite(site),
        style_worker_pinned: typeof normalizedSite.style_worker_sha256 === 'string',
        ...(verify !== undefined ? { verify } : {}),
      }, null, 2)}\n`);
      return 0;
    }

    const saved = saveRegistry(next, targetPath);

    io.stdout.write(`${JSON.stringify({
      saved: true,
      action,
      config_path: saved.config_path,
      site_id: site.site_id,
      default_site_id: saved.default_site_id,
      token_source: tokenSourceForSite(site),
      style_worker_pinned: typeof normalizedSite.style_worker_sha256 === 'string',
      ...(verify !== undefined ? { verify } : {}),
    }, null, 2)}\n`);
    return 0;
  }

  if (command === 'pin-worker') {
    const registry = loadRegistry(configPath);
    const { flags, positional } = parseFlags(args);
    const site = findSite(registry, flags.siteId ?? positional[0] ?? null);
    const inspection = await inspectStyleWorker({ client: clientFactory(site) });
    const previousSha = site.style_worker_sha256 ?? null;
    const matchingPinnedSites = registry.sites
      .filter((candidate) => candidate.site_id !== site.site_id && candidate.style_worker_sha256 === inspection.observed_sha256)
      .map((candidate) => candidate.site_id);

    if (flags.confirmSha256 === undefined) {
      const confirmParts = [
        'mirasai-router pin-worker',
        shellQuote(site.site_id),
        '--confirm-sha256',
        inspection.observed_sha256,
      ];
      if (configPath !== undefined) {
        confirmParts.push('--config', shellQuote(registry.config_path ?? configPath));
      }
      io.stdout.write(`${JSON.stringify({
        pinned: false,
        requires_confirmation: true,
        site_id: site.site_id,
        worker_path: inspection.worker_path,
        observed_sha256: inspection.observed_sha256,
        previous_sha256: previousSha,
        unchanged: previousSha === inspection.observed_sha256,
        bytes: inspection.bytes,
        platform: inspection.platform,
        yootheme_version: inspection.yootheme_version,
        matching_pinned_sites: matchingPinnedSites,
        confirm_command: confirmParts.join(' '),
      }, null, 2)}\n`);
      return 0;
    }

    if (typeof flags.confirmSha256 !== 'string' || !SHA256_RE.test(flags.confirmSha256)) {
      io.stderr.write('--confirm-sha256 must be a 64-character hexadecimal SHA-256.\n');
      return 2;
    }

    const confirmedSha = flags.confirmSha256.toLowerCase();
    if (confirmedSha !== inspection.observed_sha256) {
      io.stdout.write(`${JSON.stringify({
        pinned: false,
        error: 'worker_sha256_mismatch',
        site_id: site.site_id,
        expected_sha256: confirmedSha,
        observed_sha256: inspection.observed_sha256,
        worker_path: inspection.worker_path,
        yootheme_version: inspection.yootheme_version,
      }, null, 2)}\n`);
      return 1;
    }

    const updated = upsertSite(registry, {
      ...site,
      style_worker_sha256: inspection.observed_sha256,
    });
    const saved = saveRegistry(updated, configPath ?? registry.config_path);

    io.stdout.write(`${JSON.stringify({
      pinned: true,
      site_id: site.site_id,
      config_path: saved.config_path,
      worker_path: inspection.worker_path,
      style_worker_sha256: inspection.observed_sha256,
      previous_sha256: previousSha,
      yootheme_version: inspection.yootheme_version,
      matching_pinned_sites: matchingPinnedSites,
    }, null, 2)}\n`);
    return 0;
  }

  if (command === 'set-default') {
    const registry = loadRegistry(configPath);
    const siteId = args[0];

    if (typeof siteId !== 'string' || siteId === '') {
      io.stderr.write('set-default requires a site_id.\n');
      return 2;
    }

    const next = setDefaultSite(registry, siteId);
    const saved = saveRegistry(next, configPath ?? registry.config_path);
    io.stdout.write(`${JSON.stringify({
      saved: true,
      config_path: saved.config_path,
      default_site_id: saved.default_site_id,
    }, null, 2)}\n`);
    return 0;
  }

  if (command === 'test-site') {
    const registry = loadRegistry(configPath);
    const site = findSite(registry, args[0] ?? null);
    const result = await clientFactory(site).test();
    io.stdout.write(`${JSON.stringify(result, null, 2)}\n`);
    return result.ok === true ? 0 : 1;
  }

  if (command === 'serve') {
    const registry = loadRegistry(configPath);
    const { flags, positional } = parseFlags(args);
    if (positional.length > 0 || Object.keys(flags).some((key) => key !== 'siteId')
        || (args.includes('--site-id') && typeof flags.siteId !== 'string')) {
      io.stderr.write('serve accepts only --site-id ID and --config PATH.\n');
      return 2;
    }
    await serveStdio(createRouterHandler(registry, { siteId: flags.siteId }), io.stdin, io.stdout);
    return 0;
  }

  io.stderr.write(`Unknown command: ${command}\n\n${helpText()}`);
  return 2;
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

export function parseArgs(argv) {
  const args = [];
  let configPath = undefined;

  for (let index = 0; index < argv.length; index += 1) {
    const arg = argv[index];

    if (arg === '--config') {
      configPath = argv[index + 1];
      index += 1;
      continue;
    }

    args.push(arg);
  }

  return {
    command: args.shift(),
    args,
    configPath,
  };
}

function parseFlags(argv) {
  const flags = {};
  const positional = [];

  for (let index = 0; index < argv.length; index += 1) {
    const arg = argv[index];

    if (!arg.startsWith('--')) {
      positional.push(arg);
      continue;
    }

    const name = arg.slice(2).replace(/-([a-z])/g, (_, char) => char.toUpperCase());

    if (name === 'default' || name === 'dryRun' || name === 'verify') {
      flags[name] = true;
      continue;
    }

    flags[name] = argv[index + 1];
    index += 1;
  }

  return { flags, positional };
}

function siteFromFlags(flags, existing = null) {
  const site = {
    site_id: requiredFlag(flags, 'siteId'),
    label: requiredFlag(flags, 'label'),
    platform: requiredFlag(flags, 'platform'),
    url: requiredFlag(flags, 'url'),
  };

  if (typeof flags.protocol === 'string' && flags.protocol !== '') {
    site.protocol = flags.protocol;
  }

  if (existing?.media_root !== undefined) {
    if (existing.platform !== site.platform || existing.url !== site.url) {
      throw new Error('Remove media_root from the registry before changing the site URL or platform. Review the upload directory for the new destination.');
    }
    site.media_root = existing.media_root;
  }

  const secretFlags = {
    tokenRef: 'token_ref',
    tokenEnv: 'token_env',
    tokenPlainDev: 'token_plain_dev',
    basicRef: 'basic_ref',
    basicEnv: 'basic_env',
    basicPlainDev: 'basic_plain_dev',
  };

  for (const [flagName, siteKey] of Object.entries(secretFlags)) {
    if (typeof flags[flagName] === 'string' && flags[flagName] !== '') {
      site[siteKey] = flags[flagName];
    }
  }

  if (typeof flags.secretTtlSeconds === 'string' && flags.secretTtlSeconds !== '') {
    site.secret_ttl_seconds = Number(flags.secretTtlSeconds);
  }

  if (typeof flags.styleWorkerSha256 === 'string' && flags.styleWorkerSha256 !== '') {
    site.style_worker_sha256 = flags.styleWorkerSha256.toLowerCase();
  } else if (existing && typeof existing.style_worker_sha256 === 'string') {
    site.style_worker_sha256 = existing.style_worker_sha256;
  }

  return site;
}

function requiredFlag(flags, name) {
  if (typeof flags[name] !== 'string' || flags[name] === '') {
    throw new Error(`Missing required --${name.replace(/[A-Z]/g, (char) => `-${char.toLowerCase()}`)} flag.`);
  }

  return flags[name];
}

function shellQuote(value) {
  const text = String(value);
  return /^[a-zA-Z0-9_./:@-]+$/.test(text) ? text : `'${text.replace(/'/g, `'\\''`)}'`;
}

function defaultIo() {
  return {
    stdin: process.stdin,
    stdout: process.stdout,
    stderr: process.stderr,
  };
}

function helpText() {
  return `MirasAI MCP router

Usage:
  mirasai-mcp list-sites [--config sites.json]
  mirasai-mcp add-site --site-id ID --label LABEL --platform joomla|wordpress --url URL (--token-ref REF|--token-env ENV|--token-plain-dev TOKEN|--basic-ref REF|--basic-env ENV|--basic-plain-dev USER:PASS) [--protocol mirasai|mcp] [--secret-ttl-seconds 3600] [--style-worker-sha256 HASH] [--default] [--verify] [--dry-run] [--config sites.json]
  mirasai-mcp pin-worker [site_id] [--confirm-sha256 HASH] [--config sites.json]
  mirasai-mcp set-default site_id [--config sites.json]
  mirasai-mcp test-site [site_id] [--config sites.json]
  mirasai-mcp serve [--site-id ID] [--config sites.json]

`;
}
