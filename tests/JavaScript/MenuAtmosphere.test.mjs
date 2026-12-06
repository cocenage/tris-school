import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';

const source = readFileSync(new URL('../../public/js/tris-atmosphere.js', import.meta.url), 'utf8');
let Menu;
runInNewContext(source, {
    window: {}, localStorage: { getItem: () => null },
    HTMLElement: class {}, customElements: { get: () => undefined, define: (_, value) => { Menu = value; } },
    navigator: {}, document: { hidden: false }, clearTimeout: () => {},
    setTimeout: () => 1,
});

function element() {
    const node = new Menu();
    node.dataset = { active: 'true' };
    node.isConnected = true;
    node.icon = { innerHTML: '' };
    node.city = { textContent: '' };
    node.temp = { textContent: '' };
    node.condition = { textContent: '' };
    node.toggleAttribute = () => {};
    node.removeAttribute = () => {};
    node.load = () => {};
    return node;
}

test('menu has a neutral atmosphere before weather returns', () => {
    const node = element();
    node.update();
    assert.equal(node.dataset.scene, 'neutral');
    assert.equal(node.temp.textContent, '');
    assert.equal(node.condition.textContent, 'Загружаем погоду…');
});

test('expired weather falls back without displaying stale temperature', () => {
    const node = element();
    node.weather = { available: true, observed_at: 1, temperature: 30 };
    node.temp.textContent = '30°';
    node.update();
    assert.equal(node.weather, null);
    assert.equal(node.dataset.scene, 'neutral');
    assert.equal(node.temp.textContent, '');
});

test('valid weather replaces the decorative fallback', () => {
    const node = element();
    node.paintFallback();
    node.paint({ scene: 'rain', night: false, city: 'Милан', condition: 'Дождь', temperature: 8 });
    assert.equal(node.dataset.scene, 'rain');
    assert.equal(node.dataset.material, 'wet');
    assert.equal(node.temp.textContent, '8°');
});
