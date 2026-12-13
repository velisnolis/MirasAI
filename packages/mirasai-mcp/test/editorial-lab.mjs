// Explicit opt-in only. Requires a disposable CMS draft with one text field set to "Dilluns".
// Run from a private lab directory containing state.json and a delegated credential.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRouterHandler } from '../src/mcp-stdio.mjs';

export async function exerciseDraft(platform, url, directory) {
  const { id, uid, field } = JSON.parse(readFileSync(directory + '/state.json', 'utf8'));
  process.env.MIRASAI_LAB_ACCESS = readFileSync(directory + '/credential', 'utf8').trim();
  const handler = createRouterHandler({
    schema_version: 1, client_only: true, default_site_id: 'lab',
    sites: [{ site_id: 'lab', label: 'Lab', platform, url, token_env: 'MIRASAI_LAB_ACCESS' }],
  });
  const request = async (method, params = {}) => (await handler({ jsonrpc: '2.0', id: 1, method, params })).result;
  const call = async (name, args = {}) => {
    const result = await request('tools/call', { name, arguments: args });
    return JSON.parse(result.content[0].text);
  };
  const names = (await request('tools/list')).tools.map(tool => tool.name);
  assert.ok(names.includes('changes/create') && !names.includes('changes/approve'));
  assert.ok(!names.some(name => name.startsWith('mirasai/')));
  assert.equal((await request('tools/call', { name: 'changes/approve', arguments: {} })).isError, true);
  const me = await call('access/me');
  assert.equal(me.user_id, uid);
  assert.equal(me.mode, 'autonomous');
  const target = { [platform === 'wordpress' ? 'post_id' : 'article_id']: id };
  const read = () => call('fields/list', target);
  const initial = await read();
  assert.equal(initial.fields[0].value, 'Dilluns');
  const args = { ...target, field, value: 'Diumenge', if_match: initial.etag };
  const draft = await call('changes/create', { tool: 'fields/update', arguments: args });
  assert.equal(draft.state, 'draft');
  assert.equal((await read()).etag, initial.etag);
  const apply = async (change_id, before, after) => {
    const preview = await call('changes/preview', { change_id });
    assert.deepEqual([preview.before, preview.after], [before, after]);
    assert.equal((await call('changes/apply', { change_id })).code, 'preview_required');
    const result = await call('changes/apply', { change_id, preview_token: preview.preview_token, confirm_guarded_write: true });
    assert.equal(result.state, 'applied');
    assert.equal((await read()).fields[0].value, after);
  };
  await apply(draft.change_id, 'Dilluns', 'Diumenge');
  const inverse = await call('changes/revert', { change_id: draft.change_id });
  assert.equal(inverse.reverts, draft.change_id);
  await apply(inverse.change_id, 'Diumenge', 'Dilluns');
  assert.ok((await call('changes/history')).changes.some(change => change.change_id === inverse.change_id));
}
