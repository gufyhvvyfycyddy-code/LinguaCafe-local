import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = fs.readFileSync(new URL('../../resources/js/components/Layout.vue', import.meta.url), 'utf8');
const script = source.match(/<script>([\s\S]*?)<\/script>/)[1]
    .replace(/^\s*import .*$/gm, '')
    .replace('export default', 'globalThis.layout =');

function mountWith(props) {
    const calls = [];
    let onLoaded;
    class FontTypeService {
        constructor(language, callback) {
            calls.push(['request', language]);
            onLoaded = callback;
        }
        loadSelectedFontTypeIntoDom() { calls.push(['selected']); }
        loadDefaultFontTypeIntoDom() { calls.push(['default']); }
    }
    const context = { FontTypeService };
    vm.runInNewContext(script, context);
    context.layout.mounted.call({ $props: props, selectedLanguage: 'english' });
    if (onLoaded) onLoaded();
    return calls;
}

test('public layout never requests protected language fonts', () => {
    assert.deepEqual(mountWith({ _userEmail: '' }), []);
});

test('authenticated layout requests and applies fonts even for a legacy user without a UUID', () => {
    assert.deepEqual(mountWith({ _userEmail: 'test@example.invalid', _userUuid: '' }),
        [['request', 'english'], ['selected'], ['default']]);
});
