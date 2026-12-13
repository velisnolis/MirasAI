// Feed one JSON record per line: {host,version,sources,workerSource}.
// Only execute reviewed worker hashes passed explicitly on the command line.
import { createRequire } from 'node:module';
import { createInterface } from 'node:readline';
import assert from 'node:assert/strict';
import { compileStyle, sha256 } from '../../packages/mirasai-mcp/src/style-compiler.mjs';

const pw = createRequire(import.meta.url)(process.env.PLAYWRIGHT_MODULE || 'playwright');
const pins = process.argv.slice(2);
const inputs = [];
for await (const line of createInterface({input:process.stdin})) {
  const item = JSON.parse(line);
  assert.equal(sha256(item.workerSource),pins[inputs.length], 'Unreviewed worker');
  assert.equal(new URL(item.sources.compile_contract.base_url).origin,'https://'+item.host);
  inputs.push(item);
}
assert.ok(inputs.length && inputs.length === pins.length);

function variants({sources,workerSource}) {
  const base = {sources,workerSource,baseUrl:sources.compile_contract.base_url,
    vars:{...sources.overrides.less},variation:sources.overrides.internal_style,
    customLess:sources.overrides.custom_less || ''};
  const platform = sources.filepath+'platform.less';
  const missing = '../packages/theme-joomla/less/dialog.less';
  const original = {};
  if (sources.imports[platform]?.includes(missing) && !sources.imports['/templates/yootheme/packages/theme-joomla/less/dialog.less']) {
    original.missingDialog = {...base};
    if (!process.env.DIAGNOSE_MISSING_DIALOG) throw new Error('Missing dialog.less');
    console.log('DIAGNOSTIC ONLY: all other cases omit the missing dialog.less import');
    sources = {...sources,imports:{...sources.imports,[platform]:sources.imports[platform].replace('@import "'+missing+'";','')}};
    base.sources = sources;
  }
  const patch = {...base,vars:{...base.vars,'@global-primary-background':'#1267ab','@global-font-family':"'Roboto', sans-serif"},
    customLess:base.customLess + '\n@import (css) url("https://fonts.googleapis.com/css2?family=Roboto");\n.miras-probe { color: @global-primary-background; padding-left: (3px * 7); font-family: @global-font-family; background-image: url("/images/miras-probe.svg"); }'};
  const child = sources.filepath.replace('/yootheme/','/yootheme-child/');
  const imports = {...sources.imports,[child+'probe.less']:'.miras-child { margin-left: (4px + 7px); background: url("../images/child.svg"); }',
    [sources.filename]:sources.imports[sources.filename]+'\n@import "'+child+'probe.less";'};
  return {...original,base,patch,child:{...patch,sources:{...sources,imports}},invalid:{...base,customLess:'.probe { color: @miras-missing-variable; }'}};
}

async function browserCompile(page, workerUrl, {sources,vars,variation,customLess}) {
  const {filename,filepath,imports} = sources;
  const style = {filename,filepath,imports,vars:Object.keys(sources.vars || {}).length ? sources.vars : {}};
  const overrides = {...vars};
  if (variation) overrides['@internal-style'] = variation;
  return page.evaluate(async ({workerUrl,style,overrides,customLess,desturl})=>{
    const worker = new Worker(workerUrl);
    const call = (id,cmd,data)=>new Promise((resolve,reject)=>{
      worker.onerror = event=>reject(new Error(event.message));
      worker.onmessage = ({data:reply})=>{
        if (reply.id === id) reply.error ? reject(new Error(String(reply.error))) : resolve(reply.result);
      };
      worker.postMessage([id,{cmd,data}]);
    });
    let timer;
    try {
      return await Promise.race([new Promise((_,reject)=>{timer=setTimeout(()=>reject(new Error('timeout')),30000);}),
        (async ()=>{
          const raw = await call(1,'css',{style,vars:overrides,input:customLess});
          if (raw.errors?.length || !raw.css) return {ok:false,errors:raw.errors?.map(String)};
          const out = await call(2,'minify',{style:{desturl},css:raw.css});
          return {ok:true,raw_css:raw.css,css:out.css,rtl:out.rtl};
        })()]);
    } finally {clearTimeout(timer);worker.terminate();}
  },{workerUrl,style,overrides,customLess,desturl:sources.desturl});
}

for (const item of inputs) {
  const {host,version,sources,workerSource} = item;
  console.log(host,version,sources.filename,Object.keys(sources.imports).length,sources.etag);
  const cases = variants(item);
  const ref = {};
  for (const [name,args] of Object.entries(cases)) {
    const out = ref[name] = await compileStyle(args);
    console.log('router',name,out.ok,out.bytes,out.sha256?.slice(0,16),out.errors?.[0]?.slice(0,150));
    assert.equal(out.ok,!['invalid','missingDialog'].includes(name));
    if (name==='patch') for (const marker of ['#1267ab','21px','Roboto','fonts.googleapis.com','miras-probe.svg']) assert.ok(out.css.includes(marker),marker);
    if (name==='child') assert.ok(out.css.includes('.miras-child') && out.css.includes('child.svg'));
  }
  for (const engine of ['chromium','firefox','webkit']) {
    const browser = await pw[engine].launch({headless:true});
    try {
      const ctx = await browser.newContext({serviceWorkers:'block'});
      const workerUrl = 'https://'+host+'/'+sources.compile_contract.worker;
      const base = sources.compile_contract.base_url;
      const blocked = [];
      await ctx.route('**/*',route=>{
        const url = route.request().url();
        if (url===base) return route.fulfill({contentType:'text/html',body:'<!doctype html><title>Style test</title>'});
        if (url===workerUrl) return route.fulfill({contentType:'application/javascript',body:workerSource});
        blocked.push(new URL(url).hostname);
        return route.abort();
      });
      const page = await ctx.newPage();
      await page.goto(base);
      for (const [name,args] of Object.entries(cases)) {
        const start = Date.now();
        const out = await browserCompile(page,workerUrl,args);
        assert.equal(out.ok,ref[name].ok);
        if (!out.ok) assert.match(out.errors.join(' '),name==='invalid'?/miras-missing-variable/:/dialog\.less/);
        const diffs = out.ok ? ['raw_css','css','rtl'].filter(key=>out[key]!==ref[name][key]) : [];
        console.log(engine,browser.version(),name,Date.now()-start,diffs.length ? diffs : 'PASS');
        for (const key of diffs) {
          const index = [...out[key]].findIndex((c,i)=>c!==ref[name][key][i]);
          console.log(key,index,...[out,ref[name]].map(v=>v[key].slice(Math.max(0,index-32),index+50)));
          process.exitCode = 1;
        }
      }
      // A host-side proposal is represented here by cases.patch held outside the page.
      await page.exposeFunction('started',()=>signal());
      let signal;
      const started = new Promise(resolve=>{signal=resolve;});
      await page.evaluate(()=>{
        const NativeWorker=window.Worker;
        window.Worker=class extends NativeWorker {
          postMessage(...args) {super.postMessage(...args);window.started();}
        };
      });
      const pending = browserCompile(page,workerUrl,cases.patch).then(()=>false,()=>true);
      await Promise.race([started,pending]);
      await page.close();
      assert.ok(await pending,'closing should cancel the pending preview');
      const reopened = await ctx.newPage();
      await reopened.goto(base);
      const again = await browserCompile(reopened,workerUrl,cases.patch);
      assert.ok(again.css===ref.patch.css && again.rtl===ref.patch.rtl);
      console.log('close and recompile PASS, blocked requests',blocked.length);
      assert.equal(blocked.length,0);
    } finally {await browser.close();}
  }
}
