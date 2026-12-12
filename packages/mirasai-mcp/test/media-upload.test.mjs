import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import os from 'node:os';
import { createRouterHandler } from '../src/mcp-stdio.mjs';
import { MirasaiHostClient } from '../src/site-client.mjs';

const png = Buffer.from(
  'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
  'base64',
);
for (const platform of ['wordpress', 'joomla'])
  test(platform + ' media manifest, duplicate, containment, change and retry', async (t) => {
    const dir = fs.realpathSync(fs.mkdtempSync(path.join(os.tmpdir(), 'ma-')));
    t.after(() => fs.rmSync(dir, { recursive: true }));
    const site = {
      site_id: 'a',
      platform,
      url: 'https://demo.test/' + (platform === 'wordpress' ? 'wp-json/mirasai/v1/mcp' : 'api/v1/mirasai/mcp'),
      media_root: dir,
    };
    let saved = false,
      writes = 0;
    const fetchImpl = async (url, opts) => {
      assert.equal(opts.redirect, 'error');
      if (opts.method === 'POST') {
        writes++;
        saved = true;
      }
      if (platform === 'joomla')
        return saved
          ? Response.json({
              data: {
                attributes: {
                  path:
                    'local-images:/' +
                    JSON.parse(opts.body ?? '{}')
                      .path?.split('/')
                      .pop(),
                },
              },
            })
          : new Response(null, { status: 404 });
      const item = {
        id: 3,
        slug: new URL(url).searchParams.get('slug'),
        source_url: 'https://demo.test/image.png',
      };
      return Response.json(opts.method === 'POST' ? item : saved ? [item] : []);
    };
    const handle = createRouterHandler(
      { sites: [site], default_site_id: 'a' },
      {
        clientFactory: (s) =>
          new MirasaiHostClient(s, {
            fetchImpl,
            tokenResolver: () => ({ type: platform === 'wordpress' ? 'basic' : 'header', value: 'a:b' }),
          }),
      },
    );
    const call = async (a) =>
      (
        await handle({
          method: 'tools/call',
          id: 1,
          params: { name: 'mirasai/media-upload', arguments: { site_id: 'a', ...a } },
        })
      ).result.structuredContent;
    const files = [{ path: 'a.png' }, { path: 'b.png' }];
    for (const f of files) fs.writeFileSync(path.join(dir, f.path), png);
    fs.symlinkSync('a.png', path.join(dir, 'link.png'));
    for (const p of ['link.png', '../a.png', 'a.svg'])
      assert.ok((await call({ files: [{ path: p }], dry_run: true })).error);
    const preview = await call({ files, dry_run: true });
    assert.equal(preview.manifest.files.length, 2);
    assert.equal(writes, 0);
    const args = { files, manifest: preview.manifest, confirm_guarded_write: true };
    fs.writeFileSync(path.join(dir, 'b.png'), '<svg/>');
    assert.ok((await call(args)).error);
    assert.equal(writes, 0);
    fs.writeFileSync(path.join(dir, 'b.png'), png);
    assert.deepEqual(
      (await call(args)).results.map((x) => x.status),
      ['uploaded', 'duplicate'],
    );
    assert.equal(writes, 1);
  });

test('media refuses stale bytes, redirects and unconfirmed writes, stops after unknown result', async (t) => {
  const dir = fs.realpathSync(fs.mkdtempSync(path.join(os.tmpdir(), 'ma-')));
  t.after(() => fs.rmSync(dir, { recursive: true }));
  const site = {
    site_id: 'a',
    platform: 'wordpress',
    url: 'https://demo.test/sub/wp-json/mirasai/v1/mcp',
    media_root: dir,
  };
  let writes = 0,
    deny = false;
  const fetchImpl = async (url, opts) => {
    assert.match(url, /^https:\/\/demo.test\/sub\/wp-json\/wp\/v2\/media/);
    assert.equal(opts.redirect, 'error');
    if (opts.method === 'GET') return Response.json([]);
    writes++;
    throw new Error('lost response');
  };
  const handle = createRouterHandler(
    { sites: [site], default_site_id: 'a' },
    {
      clientFactory: (s) =>
        new MirasaiHostClient(s, {
          fetchImpl,
          tokenResolver: () => ({ type: deny ? 'header' : 'basic', value: 'a:b' }),
        }),
    },
  );
  const files = [{ path: 'a.png', alt: 'First' }, { path: 'b.pdf' }];
  const call = async (a) =>
    (
      await handle({
        method: 'tools/call',
        id: 1,
        params: { name: 'mirasai/media-upload', arguments: { site_id: 'a', files, ...a } },
      })
    ).result.structuredContent;
  fs.writeFileSync(path.join(dir, 'a.png'), png);
  fs.writeFileSync(path.join(dir, 'b.pdf'), '%PDF-1.4\n%%EOF');
  const { manifest } = await call({ dry_run: true });
  const args = { manifest, confirm_guarded_write: true };
  assert.equal((await call({ manifest })).code, 'manifest_mismatch');
  fs.writeFileSync(path.join(dir, 'b.pdf'), '%PDF-1.5\n%%EOF');
  assert.equal((await call(args)).code, 'manifest_mismatch');
  fs.writeFileSync(path.join(dir, 'b.pdf'), '%PDF-1.4\n%%EOF');
  assert.equal(
    (await call({ ...args, files: [{ path: 'a.png', alt: 'Other' }, files[1]] })).code,
    'manifest_mismatch',
  );
  deny = true;
  assert.equal((await call({ dry_run: true })).code, 'media_auth_unavailable');
  deny = false;
  assert.equal(writes, 0);
  assert.deepEqual(
    (await call(args)).results.map((x) => x.status),
    ['unknown', 'pending'],
  );
  assert.equal(writes, 1);
});

test('JPEG optimization sends the reviewed output without touching the source', async (t) => {
  const { spawnSync } = await import('node:child_process');
  const { createHash } = await import('node:crypto');
  const original = spawnSync('magick', ['-size', '2200x400', 'gradient:navy-white', 'jpeg:-']);
  if (original.error?.code === 'ENOENT') return t.skip('requires ImageMagick 7');
  assert.equal(original.status, 0);
  const dir = fs.realpathSync(fs.mkdtempSync(path.join(os.tmpdir(), 'ma-')));
  t.after(() => fs.rmSync(dir, { recursive: true }));
  const site = {
    site_id: 'a',
    platform: 'wordpress',
    url: 'https://demo.test/wp-json/mirasai/v1/mcp',
    media_root: dir,
  };
  const source = path.join(dir, 'sample.jpg');
  fs.writeFileSync(source, original.stdout);
  let uploaded;
  const fetchImpl = async (url, opts) => {
    if (opts.method === 'GET') return Response.json([]);
    uploaded = opts.body;
    return Response.json({ id: 42, slug: new URL(url).searchParams.get('slug') });
  };
  const handle = createRouterHandler(
    { sites: [site], default_site_id: 'a' },
    {
      clientFactory: (s) =>
        new MirasaiHostClient(s, { fetchImpl, tokenResolver: () => ({ type: 'basic', value: 'a:b' }) }),
    },
  );
  const call = async (a) =>
    (
      await handle({
        method: 'tools/call',
        id: 1,
        params: {
          name: 'mirasai/media-upload',
          arguments: { site_id: 'a', files: [{ path: 'sample.jpg' }], optimize: true, ...a },
        },
      })
    ).result.structuredContent;
  const { manifest } = await call({ dry_run: true });
  assert.equal((await call({ manifest, confirm_guarded_write: true })).results[0].status, 'uploaded');
  assert.equal(createHash('sha256').update(uploaded).digest('hex'), manifest.files[0].sha256);
  assert.equal(
    spawnSync('magick', ['identify', '-format', '%w', 'jpeg:-'], { input: uploaded }).stdout.toString(),
    '1920',
  );
  assert.deepEqual(fs.readFileSync(source), original.stdout);
});
