// Feed ReloadScript::render() on stdin; this test uses Node's built-in modules only.
import assert from 'node:assert/strict';
import { runInNewContext } from 'node:vm';

let html = '';
for await (const part of process.stdin) html += part;
const script = html.replace(/^<script>\s*/, '').replace(/\s*<\/script>\s*$/, '');
const initial = JSON.parse(script.match(/const initial = (.*);/)[1]);
const same = { selectionIdentity: initial.selectionIdentity, bundleSetId: initial.bundleSetId };
const document = published => ({ schema: 1, applicationId: initial.applicationId, sessionId: initial.sessionId, published });
for (const [name, response, expected] of [
  ['unchanged', document(same), 0],
  ['first-poll replacement', document({ ...same, selectionIdentity: 'replacement' }), 1],
  ['CSS-only replacement', document({ ...same, bundleSetId: 'new-bundles' }), 1],
  ['unpublished', document(null), 0],
  ['foreign session', { ...document({ ...same, selectionIdentity: 'replacement' }), sessionId: 'other' }, 0],
  ['unsupported schema', { ...document(same), schema: 2 }, 0],
  ['malformed', null, 0],
  ['network interruption', new Error('restart'), 0],
]) {
  let reloads = 0;
  let next;
  let polls = 0;
  const window = {
    location: { reload: () => reloads++ },
    setTimeout: (callback, delay) => { assert.equal(delay, initial.interval); next = callback; },
  };
  runInNewContext(script, {
    window,
    fetch: async (url, options) => {
      polls++;
      assert.equal(url, initial.endpoint);
      assert.equal(options.cache, 'no-store');
      assert.equal(options.credentials, 'same-origin');
      if (response instanceof Error) throw response;
      return { ok: true, json: async () => response };
    },
  }, { timeout: 1000 });
  const first = next;
  next = null;
  await first();
  assert.equal(reloads, expected, name);
  assert.equal(polls, 1, name);
  assert.equal(typeof next, expected ? 'object' : 'function', name);
}
console.log('8 browser polling scenarios passed.');
