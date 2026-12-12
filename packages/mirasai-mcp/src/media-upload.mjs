import fs from 'node:fs';
import path from 'node:path';
import { createHash } from 'node:crypto';
import { spawnSync } from 'node:child_process';
import { isDeepStrictEqual } from 'node:util';
import { authHeadersForSite } from './site-client.mjs';

const fileLimit = 10_000_000;
const batchLimit = 50_000_000;
const sha = (data) => createHash('sha256').update(data).digest('hex');
const fail = (code) => {
  throw new Error(code);
};
const types = {
  jpg: 'image/jpeg',
  jpeg: 'image/jpeg',
  gif: 'image/gif',
  png: 'image/png',
  webp: 'image/webp',
  pdf: 'application/pdf',
};

export const mediaTool = {
  name: 'mirasai/media-upload',
  description:
    'Upload a batch from this site’s configured media_root. Preview with dry_run=true, then return the manifest and confirm_guarded_write=true. Optional optimize strips metadata and resizes JPEG, PNG and WebP to at most 1920px. Check unknown outcomes before retrying.',
  inputSchema: {
    type: 'object',
    required: ['site_id', 'files'],
    properties: {
      site_id: { type: 'string' },
      files: {
        type: 'array',
        minItems: 1,
        maxItems: 50,
        items: {
          type: 'object',
          required: ['path'],
          additionalProperties: false,
          properties: {
            path: { type: 'string' },
            title: { type: 'string' },
            alt: { type: 'string' },
          },
        },
      },
      optimize: { type: 'boolean' },
      dry_run: { type: 'boolean' },
      manifest: { type: 'object' },
      confirm_guarded_write: { type: 'boolean' },
    },
  },
  metadata: {
    risk_level: 'guarded_write',
    workflow_hint: 'preview_then_confirm',
    surface: 'advanced',
    platforms: ['wordpress', 'joomla'],
  },
};

function readFile(root, relative) {
  if (typeof relative !== 'string' || relative.length > 240) fail('invalid_path');
  let file = root;
  for (const part of relative.split('/')) {
    if (!/^[a-zA-Z0-9_-][a-zA-Z0-9_.-]*$/.test(part)) fail('invalid_path');
    file = path.join(file, part);
    if (fs.lstatSync(file).isSymbolicLink()) fail('symlink_refused');
  }
  if (fs.realpathSync(file) !== file || !fs.lstatSync(file).isFile()) fail('invalid_path');
  const fd = fs.openSync(file, fs.constants.O_RDONLY | fs.constants.O_NOFOLLOW | fs.constants.O_NONBLOCK);
  try {
    const stat = fs.fstatSync(fd);
    if (
      !stat.isFile() ||
      stat.nlink !== 1 ||
      stat.size > fileLimit ||
      stat.size < 8 ||
      fs.realpathSync(file) !== file
    )
      fail('invalid_file');
    const data = Buffer.alloc(stat.size);
    if (fs.readSync(fd, data) !== stat.size || fs.fstatSync(fd).size !== stat.size) fail('file_changed');
    return data;
  } finally {
    fs.closeSync(fd);
  }
}

function detect(b) {
  const magic = b.subarray(0, 12).toString('hex');
  if (
    magic.startsWith('89504e470d0a1a0a') &&
    b.toString('latin1', 12, 16) === 'IHDR' &&
    b.toString('latin1', b.length - 8, b.length - 4) === 'IEND'
  )
    return 'image/png';
  if (magic.startsWith('ffd8ff') && b.readUInt16BE(b.length - 2) === 0xffd9) return 'image/jpeg';
  if (/^474946383[79]61/.test(magic) && b.at(-1) === 59) return 'image/gif';
  if (magic.startsWith('52494646') && magic.endsWith('57454250') && b.readUInt32LE(4) + 8 === b.length)
    return 'image/webp';
  if (b.toString('latin1', 0, 5) === '%PDF-' && b.subarray(-1024).includes('%%EOF')) return 'application/pdf';
  fail('invalid_media');
}

function optimize(data, ext) {
  if (!['jpg', 'png', 'webp'].includes(ext)) return data;
  const r = spawnSync(
    'magick',
    [
      '-limit',
      'memory',
      '128MiB',
      '-limit',
      'map',
      '128MiB',
      '-limit',
      'disk',
      '0',
      '-limit',
      'width',
      '16000',
      '-limit',
      'height',
      '16000',
      ext + ':-',
      '-auto-orient',
      '-strip',
      '-resize',
      '1920x1920>',
      '-quality',
      '85',
      ext + ':-',
    ],
    { input: data, timeout: 20000, maxBuffer: fileLimit },
  );
  if (r.status !== 0 || detect(r.stdout) !== types[ext]) fail('optimization_failed');
  return r.stdout;
}

function prepare(site, args) {
  const wp = site.platform === 'wordpress';
  if (
    typeof site.media_root !== 'string' ||
    !site.media_root ||
    !path.isAbsolute(site.media_root) ||
    site.media_root === '/' ||
    fs.realpathSync(site.media_root) !== site.media_root
  )
    fail('media_root_required');
  if (args.site_id !== site.site_id || !Array.isArray(args.files) || !args.files.length || args.files.length > 50)
    fail('invalid_batch');
  for (const key of ['dry_run', 'optimize', 'confirm_guarded_write'])
    if (args[key] !== undefined && typeof args[key] !== 'boolean') fail('invalid_flag');
  const url = new URL(site.url);
  const marker = wp ? '/wp-json/' : '/api/';
  const at = url.pathname.lastIndexOf(marker);
  if (at < 0 || url.protocol !== 'https:' || url.username || url.password) fail('unsupported_endpoint');
  const endpoint =
    url.origin +
    url.pathname.slice(0, at) +
    (wp
      ? '/wp-json/wp/v2/media'
      : '/api/' + (url.pathname.includes('/api/index.php/') ? 'index.php/' : '') + 'v1/media/files');
  let total = 0,
    wire = 0;
  const files = args.files.map((item) => {
    if (
      !item ||
      typeof item !== 'object' ||
      Array.isArray(item) ||
      Object.keys(item).some((k) => !['path', 'title', 'alt'].includes(k))
    )
      fail('invalid_file');
    for (const k of ['title', 'alt'])
      if (Object.hasOwn(item, k) && (!wp || typeof item[k] !== 'string' || item[k].length > 500))
        fail('invalid_metadata');
    const input = readFile(site.media_root, item.path);
    total += input.length;
    if (total > batchLimit) fail('batch_too_large');
    const mime = detect(input);
    let ext = path.extname(item.path).slice(1).toLowerCase();
    if (mime !== types[ext]) fail('mime_mismatch');
    if (ext === 'jpeg') ext = 'jpg';
    const bytes = args.optimize ? optimize(input, ext) : input;
    const hash = sha(bytes),
      slug = 'mirasai-' + hash,
      name = slug + '.' + ext;
    const target = wp ? name : 'local-images:/' + name;
    const body = wp ? bytes : JSON.stringify({ path: target, content: bytes.toString('base64'), override: false });
    const size = Buffer.byteLength(body);
    wire += size;
    if (size > fileLimit || wire > batchLimit) fail('request_too_large');
    return {
      body,
      slug,
      info: {
        ...item,
        mime,
        target,
        source_bytes: input.length,
        source_sha256: sha(input),
        bytes: bytes.length,
        sha256: hash,
        request_bytes: size,
      },
    };
  });
  return {
    wp,
    endpoint,
    files,
    manifest: { site_id: site.site_id, endpoint, optimize: !!args.optimize, files: files.map((f) => f.info) },
  };
}

export async function uploadMedia(site, client, args) {
  let batch, auth;
  try {
    batch = prepare(site, args);
    if (args.dry_run !== true) {
      const { existing, ...reviewed } = args.manifest ?? {};
      if (
        args.confirm_guarded_write !== true ||
        !existing ||
        typeof existing !== 'object' ||
        Array.isArray(existing) ||
        !isDeepStrictEqual(reviewed, batch.manifest)
      )
        fail('manifest_mismatch');
    }
  } catch (e) {
    return {
      code: e.code ? 'media_unavailable' : e.message,
      error: 'Check media_root, files, size and metadata, then preview again.',
    };
  }
  const { wp, endpoint, files, manifest } = batch;
  try {
    auth = client.tokenResolver(site);
  } catch {
    return { error: 'Cannot resolve media credential.', code: 'media_auth_unavailable' };
  }
  if (auth?.type !== (wp ? 'basic' : 'header') || !auth.value || (wp && !auth.value.includes(':')))
    return { error: 'Native CMS credentials required.', code: 'media_auth_unavailable' };
  const headers = authHeadersForSite(site, auth);
  delete headers['X-MirasAI-Token'];
  const request = (suffix, opts = {}) =>
    client.fetchImpl(endpoint + suffix, {
      method: 'GET',
      redirect: 'error',
      signal: AbortSignal.timeout(60000),
      ...opts,
      headers: { ...headers, ...opts.headers },
    });
  const receipts = new Map();
  const checked = new Set();
  const results = files.map(({ info }) => ({ path: info.path, status: 'pending' }));
  // Complete all remote lookups before the first write.
  try {
    for (const { info, slug } of files) {
      if (checked.has(slug)) continue;
      checked.add(slug);
      const res = await request(wp ? '?slug=' + slug + '&context=edit' : '/' + info.target + '?mediatypes=0,3');
      if (!wp && res.status === 404) continue;
      if (!res.ok) fail('lookup_failed');
      const json = await res.json();
      if (wp && Array.isArray(json) && json.length === 0) continue;
      const row = wp ? json[0] : json.data?.attributes;
      if (wp ? !row?.id || row.slug !== slug || json.length !== 1 : row?.path !== info.target)
        fail('lookup_failed');
      receipts.set(
        slug,
        wp
          ? { id: row.id, url: row.source_url }
          : { target: info.target, path_on_site: 'images/' + info.target.slice('local-images:/'.length) },
      );
    }
  } catch {
    return { code: 'media_lookup_failed', error: 'Check native media access before uploading.', results };
  }
  const existing = Object.fromEntries(receipts);
  if (args.dry_run !== true) {
    for (const [slug, receipt] of Object.entries(args.manifest.existing)) {
      if (!isDeepStrictEqual(existing[slug], receipt))
        return { code: 'manifest_mismatch', error: 'Existing media changed. Preview the batch again.' };
    }
  }
  manifest.existing = existing;
  const seen = new Set();
  for (const [i, { body, info, slug }] of files.entries()) {
    const result = results[i];
    if (receipts.has(slug) || seen.has(slug)) {
      Object.assign(result, { status: 'duplicate', ...receipts.get(slug) });
      continue;
    }
    seen.add(slug);
    if (args.dry_run === true) continue;
    try {
      const params = new URLSearchParams({
        slug,
        title: info.title ?? path.parse(info.path).name,
        alt_text: info.alt ?? '',
      });
      const res = await request(wp ? '?' + params : '?mediatypes=0,3', {
        method: 'POST',
        body,
        headers: wp
          ? { 'Content-Type': info.mime, 'Content-Disposition': 'attachment; filename="' + info.target + '"' }
          : { 'Content-Type': 'application/json' },
      });
      if (!res.ok) {
        result.status = res.status >= 500 ? 'unknown' : 'failed';
        result.http_status = res.status;
        break;
      }
      const json = await res.json();
      if (wp ? !json.id || json.slug !== slug : json.data?.attributes?.path !== info.target) fail('unverified');
      const receipt = wp
        ? { id: json.id, url: json.source_url }
        : { target: info.target, path_on_site: 'images/' + info.target.slice('local-images:/'.length) };
      receipts.set(slug, receipt);
      Object.assign(result, { status: 'uploaded', ...receipt });
    } catch {
      result.status = 'unknown';
      break;
    }
  }
  const failed = results.some((r) => ['unknown', 'failed'].includes(r.status));
  return {
    manifest,
    results,
    dry_run: args.dry_run === true,
    ...(failed ? { error: 'Inspect receipts and preview again before retrying.', code: 'incomplete_upload' } : {}),
  };
}
