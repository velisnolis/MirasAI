import assert from 'node:assert/strict';
import crypto from 'node:crypto';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';
import { runCli } from '../src/commands.mjs';
import { loadRegistry } from '../src/config.mjs';

function makeIo() {
  let out = '';
  let err = '';
  return {
    io: {
      stdin: process.stdin,
      stdout: { write(chunk) { out += String(chunk); } },
      stderr: { write(chunk) { err += String(chunk); } },
    },
    stdout: () => out,
    stderr: () => err,
  };
}

function withTempConfig(fn) {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'mirasai-cmd-'));
  const configPath = path.join(dir, 'sites.json');
  return Promise.resolve()
    .then(() => fn(configPath, dir))
    .finally(() => fs.rmSync(dir, { recursive: true, force: true }));
}

test('add-site supports --dry-run, atomic 0600 save, --verify, and preserves style_worker_sha256 on update', async () => {
  await withTempConfig(async (configPath) => {
    const dryIo = makeIo();
    const dryCode = await runCli([
      'add-site',
      '--config', configPath,
      '--site-id', 'demo-wp',
      '--label', 'Demo WP',
      '--platform', 'wordpress',
      '--url', 'https://demo.test/wp-json/mirasai/v1/mcp',
      '--basic-ref', 'op://Clients/Demo/mirasai_basic',
      '--dry-run',
    ], dryIo.io);

    assert.equal(dryCode, 0, dryIo.stderr());
    assert.equal(fs.existsSync(configPath), false);
    const dryPayload = JSON.parse(dryIo.stdout());
    assert.equal(dryPayload.saved, false);
    assert.equal(dryPayload.dry_run, true);
    assert.equal(dryPayload.action, 'created');

    // Failed --verify does not write sites.json
    const failIo = makeIo();
    const failCode = await runCli([
      'add-site',
      '--config', configPath,
      '--site-id', 'demo-wp',
      '--label', 'Demo WP',
      '--platform', 'wordpress',
      '--url', 'https://demo.test/wp-json/mirasai/v1/mcp',
      '--basic-ref', 'op://Clients/Demo/mirasai_basic',
      '--verify',
    ], failIo.io, {
      clientFactory: () => ({ test: async () => ({ ok: false, stage: 'auth', error: '401' }) }),
    });
    assert.equal(failCode, 1);
    assert.equal(fs.existsSync(configPath), false);
    assert.equal(JSON.parse(failIo.stdout()).saved, false);

    // Passing --verify writes sites.json with 0600 and hash
    const hash = 'a'.repeat(64);
    const okIo = makeIo();
    const okCode = await runCli([
      'add-site',
      '--config', configPath,
      '--site-id', 'demo-wp',
      '--label', 'Demo WP',
      '--platform', 'wordpress',
      '--url', 'https://demo.test/wp-json/mirasai/v1/mcp',
      '--basic-ref', 'op://Clients/Demo/mirasai_basic',
      '--style-worker-sha256', hash,
      '--verify',
    ], okIo.io, {
      clientFactory: () => ({ test: async () => ({ ok: true, stage: 'diagnose' }) }),
    });
    assert.equal(okCode, 0, okIo.stderr());
    assert.equal(fs.statSync(configPath).mode & 0o777, 0o600);
    const okPayload = JSON.parse(okIo.stdout());
    assert.equal(okPayload.saved, true);
    assert.equal(okPayload.action, 'created');
    assert.equal(okPayload.style_worker_pinned, true);

    // Loosen permissions artificially, then update label without --style-worker-sha256:
    // permissions must be restored to 0600 and existing hash preserved.
    fs.chmodSync(configPath, 0o644);
    const updIo = makeIo();
    const updCode = await runCli([
      'add-site',
      '--config', configPath,
      '--site-id', 'demo-wp',
      '--label', 'Demo WP Renamed',
      '--platform', 'wordpress',
      '--url', 'https://demo.test/wp-json/mirasai/v1/mcp',
      '--basic-ref', 'op://Clients/Demo/mirasai_basic',
    ], updIo.io);
    assert.equal(updCode, 0, updIo.stderr());
    assert.equal(fs.statSync(configPath).mode & 0o777, 0o600);
    assert.equal(JSON.parse(updIo.stdout()).action, 'updated');
    const saved = loadRegistry(configPath);
    assert.equal(saved.sites[0].label, 'Demo WP Renamed');
    assert.equal(saved.sites[0].style_worker_sha256, hash);
  });
});

test('pin-worker previews without writing, detects matching pinned sites, refuses mismatch, and pins on confirmation', async () => {
  await withTempConfig(async (configPath) => {
    const workerSource = '/* YOOtheme worker stub v5.0.56 */';
    const expectedHash = crypto.createHash('sha256').update(workerSource, 'utf8').digest('hex');

    fs.writeFileSync(configPath, JSON.stringify({
      schema_version: 1,
      default_site_id: 'peer-wp',
      sites: [
        {
          site_id: 'peer-wp',
          label: 'Peer WP',
          platform: 'wordpress',
          url: 'https://peer.test/wp-json/mirasai/v1/mcp',
          basic_env: 'PEER_BASIC',
          style_worker_sha256: expectedHash,
        },
        {
          site_id: 'new-wp',
          label: 'New WP',
          platform: 'wordpress',
          url: 'https://new.test/wp-json/mirasai/v1/mcp',
          basic_env: 'NEW_BASIC',
        },
      ],
    }, null, 2), { mode: 0o600 });

    const clientFactory = () => ({
      callTool: async (name) => {
        if (name === 'template/style-sources') {
          return {
            structuredContent: {
              compile_contract: {
                platform: 'wordpress',
                worker: 'wp-content/themes/yootheme/assets/admin/js/worker.js',
              },
            },
          };
        }
        if (name === 'file/read') {
          return { structuredContent: { content: workerSource } };
        }
        if (name === 'system/diagnose') {
          return { structuredContent: { services: { yootheme: { version: '5.0.56' } } } };
        }
        throw new Error(`Unexpected tool ${name}`);
      },
    });

    // 1. Preview without --confirm-sha256 does not write sites.json
    const previewIo = makeIo();
    const previewCode = await runCli(['pin-worker', 'new-wp', '--config', configPath], previewIo.io, { clientFactory });
    assert.equal(previewCode, 0, previewIo.stderr());
    const preview = JSON.parse(previewIo.stdout());
    assert.equal(preview.pinned, false);
    assert.equal(preview.requires_confirmation, true);
    assert.equal(preview.observed_sha256, expectedHash);
    assert.equal(preview.yootheme_version, '5.0.56');
    assert.deepEqual(preview.matching_pinned_sites, ['peer-wp']);
    assert.match(preview.confirm_command, new RegExp(`--confirm-sha256 ${expectedHash} --config `));
    assert.ok(preview.confirm_command.includes(configPath));
    assert.equal(loadRegistry(configPath).sites[1].style_worker_sha256, undefined);

    // 2. Mismatched --confirm-sha256 fails closed without writing
    const badIo = makeIo();
    const badCode = await runCli([
      'pin-worker', 'new-wp',
      '--confirm-sha256', '0'.repeat(64),
      '--config', configPath,
    ], badIo.io, { clientFactory });
    assert.equal(badCode, 1);
    assert.equal(JSON.parse(badIo.stdout()).error, 'worker_sha256_mismatch');
    assert.equal(loadRegistry(configPath).sites[1].style_worker_sha256, undefined);

    // 3. Matching --confirm-sha256 writes style_worker_sha256 atomically with 0600
    const confirmIo = makeIo();
    const confirmCode = await runCli([
      'pin-worker', 'new-wp',
      '--confirm-sha256', expectedHash.toUpperCase(),
      '--config', configPath,
    ], confirmIo.io, { clientFactory });
    assert.equal(confirmCode, 0, confirmIo.stderr());
    const confirmed = JSON.parse(confirmIo.stdout());
    assert.equal(confirmed.pinned, true);
    assert.equal(confirmed.style_worker_sha256, expectedHash);
    assert.equal(loadRegistry(configPath).sites[1].style_worker_sha256, expectedHash);
    assert.equal(fs.statSync(configPath).mode & 0o777, 0o600);
  });
});

test('add-site preserves the upload directory and cannot reassign it to a different destination', async () => {
  await withTempConfig(async (configPath, dir) => {
    const url = 'https://demo.test/wp-json/mirasai/v1/mcp';
    const site = { site_id: 'demo', label: 'Demo', platform: 'wordpress', url, basic_env: 'OLD', media_root: dir };
    fs.writeFileSync(configPath, JSON.stringify({ schema_version: 1, sites: [site] }), { mode: 0o600 });
    const update = (target) => runCli([
      'add-site', '--config', configPath, '--site-id', 'demo', '--label', 'Renamed',
      '--platform', 'wordpress', '--url', target, '--basic-env', 'NEW',
    ], makeIo().io);
    assert.equal(await update(url), 0);
    const saved = loadRegistry(configPath).sites[0];
    assert.equal(saved.basic_env, 'NEW');
    assert.equal(saved.media_root, dir);
    await assert.rejects(update('https://other.test/wp-json/mirasai/v1/mcp'), /media_root/);
    assert.deepEqual(loadRegistry(configPath).sites[0], saved);
  });
});
