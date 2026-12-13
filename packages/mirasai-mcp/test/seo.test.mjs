import test from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { createRouterHandler } from '../src/mcp-stdio.mjs';

test('SEO discovery and calls use the same content ID on both hosts and route only to the selected site', async () => {
  const sites = ['joomla', 'wordpress'].map(platform => ({ site_id: platform, platform }));
  const calls = [];
  const handler = createRouterHandler({ sites, default_site_id: 'wordpress' }, {
    clientFactory({ platform }) {
      return {
        toolsList: async () => ({ tools: JSON.parse(execFileSync('php', ['-r', `
          $wp = $argv[1] === 'wordpress';
          $path = $wp ? 'mirasai-wp' : 'mirasai-joomla/packages/lib_mirasai';
          foreach (['ToolInterface', 'AbstractTool', 'SeoTool'] as $name) require "$path/src/Tool/$name.php";
          $class = $wp ? Mirasai\\WordPress\\Tool\\SeoTool::class : Mirasai\\Library\\Tool\\SeoTool::class;
          echo json_encode(array_map(fn($name)=>(new $class($name))->toMcpTool(),array_keys($class::REPORTS)));
        `, platform], { cwd: fileURLToPath(new URL('../../', import.meta.url)) })) }),
        callTool: async (name, args) => { calls.push([platform, name, args]); return {}; },
      };
    },
  });
  const reply = await handler({ id: 1, method: 'tools/list' });
  const seo = reply.result.tools.filter(tool => tool.name.startsWith('seo/'));
  assert.equal(seo.length, 6);
  for (const tool of seo) {
    assert.equal(tool.inputSchema.properties.id.type, 'integer');
    assert.equal(tool.metadata.risk_level, 'read');
    assert.deepEqual(tool.metadata.site_ids.sort(), ['joomla', 'wordpress']);
  }
  await handler({ id: 2, method: 'tools/call', params: { name: 'seo/audit', arguments: { site_id: 'joomla', id: 7 } } });
  assert.deepEqual(calls, [['joomla', 'seo/audit', { id: 7 }]]);
});
