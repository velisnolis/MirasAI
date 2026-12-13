#!/usr/bin/env node
// Run locally with a dedicated Google desktop client and a per-site Search Console account.
import { createHash, randomBytes } from 'node:crypto';
import { readFile, writeFile } from 'node:fs/promises';
import { createServer } from 'node:http';
import { once } from 'node:events';
import { isAbsolute } from 'node:path';

const scope = 'https://www.googleapis.com/auth/webmasters.readonly';

async function connect([clientFile, site, property, output]) {
  if (!clientFile || !site || !property || !output || !isAbsolute(output)) {
    throw new Error('Usage: node scripts/search-console-connect.mjs CLIENT.json https://example.org/ sc-domain:example.org /private/output.json');
  }
  const { origin, hostname, protocol, port } = new URL(site);
  if (protocol !== 'https:' || port || site !== origin + '/' ||
      ![site, 'sc-domain:' + hostname, 'sc-domain:' + hostname.replace(/^www\./, '')].includes(property)) {
    throw new Error('Use an exact HTTPS root and its matching Search Console property.');
  }
  const { installed } = JSON.parse(await readFile(clientFile, 'utf8'));
  if (!installed?.client_id || !installed?.client_secret) throw new Error('Expected Google desktop OAuth credentials.');
  const { client_id, client_secret } = installed;
  const verifier = randomBytes(48).toString('base64url');
  const state = randomBytes(32).toString('base64url');
  const server = createServer();
  server.listen(0, '127.0.0.1');
  try {
    await once(server, 'listening');
    const redirect_uri = 'http://127.0.0.1:' + server.address().port + '/';
    const params = new URLSearchParams({
      client_id, redirect_uri, scope, state, response_type: 'code', access_type: 'offline',
      prompt: 'consent', code_challenge_method: 'S256',
      code_challenge: createHash('sha256').update(verifier).digest('base64url'),
    });
    const code = await new Promise((resolve, reject) => {
      const timer = setTimeout(() => reject(new Error('Consent timed out.')), 300000);
      timer.unref();
      server.on('request', (req, res) => {
        const callback = new URL(req.url, redirect_uri);
        if (callback.href.split('?')[0] !== redirect_uri || callback.searchParams.get('state') !== state) {
          res.writeHead(400).end();
          return;
        }
        clearTimeout(timer);
        res.writeHead(200, { 'Cache-Control': 'no-store', 'Content-Type': 'text/plain' }).end('MirasAI: return to the terminal.');
        resolve(callback.searchParams.get('code'));
      });
      console.log('Open in a browser on this machine:\nhttps://accounts.google.com/o/oauth2/v2/auth?' + params);
    });
    if (!code) throw new Error('Consent denied.');
    const reply = await fetch('https://oauth2.googleapis.com/token', {
      method: 'POST', redirect: 'error', signal: AbortSignal.timeout(15000),
      body: new URLSearchParams({ client_id, client_secret, code, redirect_uri,
        grant_type: 'authorization_code', code_verifier: verifier }),
    });
    const grant = await reply.json();
    if (!reply.ok || grant.scope !== scope || !grant.refresh_token || !grant.access_token) {
      throw new Error('Read-only offline grant unavailable.');
    }
    const check = await fetch('https://www.googleapis.com/webmasters/v3/sites/' + encodeURIComponent(property), {
      headers: { Authorization: 'Bearer ' + grant.access_token }, redirect: 'error', signal: AbortSignal.timeout(15000),
    });
    if (!check.ok || !['siteOwner','siteFullUser','siteRestrictedUser'].includes((await check.json()).permissionLevel)) {
      throw new Error('Check property access and enable the Search Console API.');
    }
    await writeFile(output, JSON.stringify({ site, property, client_id, client_secret, refresh_token: grant.refresh_token }),
      { flag: 'wx', mode: 0o600 });
    console.log('Private configuration created. Keep it outside the web root and source control.');
  } finally {
    server.close();
    server.closeAllConnections();
  }
}

connect(process.argv.slice(2)).catch(error => {
  console.error(error instanceof SyntaxError ? 'Invalid JSON.' : error.message);
  process.exitCode = 1;
});
