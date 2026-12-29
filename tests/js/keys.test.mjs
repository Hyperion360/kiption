import assert from 'node:assert/strict';
import test from 'node:test';
import vm from 'node:vm';
import { readFileSync } from 'node:fs';

// keys.js against a small fake reader: the T key has to reach the Text
// panel even after the reader collapsed it with its top-bar control.
const source = readFileSync(new URL('../../public/assets/keys.js', import.meta.url), 'utf8');

function page({ collapsed, panelStyle = { display: 'block', position: 'static' } }) {
  const location = { hash: '', search: '', href: '' };
  const cls = new Set(['reader']);
  if (collapsed) { cls.add('no-text'); }
  const reader = { dataset: {}, classList: { contains: c => cls.has(c) } };
  const scrolled = [];
  const panel = { id: 'text', style: panelStyle, scrollIntoView: opts => scrolled.push(opts) };
  const clicks = [];
  const ctl = { click: () => { clicks.push('text'); cls.delete('no-text'); } };
  const listeners = {};
  const Kip = {
    init: fn => fn(),
    $: sel => {
      if (sel === '[data-js-module~="keys"]') { return reader; }
      if (sel === '.rt-ctl[href="#text"]') { return ctl; }
      return null; // no hint bar, no open sheet
    },
  };
  vm.runInNewContext(source, {
    window: { Kip, location, getComputedStyle: el => el.style, matchMedia: () => ({ matches: true }) },
    document: { documentElement: { getAttribute: () => null }, getElementById: id => (id === 'text' ? panel : null), addEventListener: (t, fn) => { listeners[t] = fn; } },
  });
  const press = key => {
    const e = { key, target: { nodeType: 1, tagName: 'BODY', closest: () => null }, defaultPrevented: false, preventDefault() { this.defaultPrevented = true; } };
    listeners.keydown(e);
    return e;
  };
  return { press, clicks, scrolled, location, isCollapsed: () => cls.has('no-text') };
}

test('T reopens a collapsed Text panel through its control, then scrolls to it', () => {
  const p = page({ collapsed: true });
  const e = p.press('t');
  assert.deepEqual(p.clicks, ['text'], 'the control did the reopening, so its aria-expanded stays true to the panel');
  assert.equal(p.isCollapsed(), false);
  assert.equal(p.scrolled.length, 1);
  assert.equal(e.defaultPrevented, true);
});

test('T leaves an open Text panel alone and only scrolls to it', () => {
  const p = page({ collapsed: false });
  p.press('t');
  assert.deepEqual(p.clicks, [], 'a second toggle would have collapsed the open panel');
  assert.equal(p.scrolled.length, 1);
});

test('T on a phone opens the Text sheet through the hash', () => {
  const p = page({ collapsed: false, panelStyle: { display: 'none', position: 'fixed' } });
  p.press('t');
  assert.equal(p.location.hash, '#text');
  assert.deepEqual(p.clicks, []);
});

for (const [name, classes, mode, turns] of [
  ['a comic page strip keeps the arrows for turning pages', ['comic', 'comic-paged'], null, false],
  ['a scrolling comic ignores the text reader pages mode', ['comic'], 'pages', true],
]) {
  test(name, () => {
    const location = { hash: '', search: '', href: '' };
    const reader = { dataset: { next: '/story/read/salt/2' }, classList: { contains: c => classes.includes(c) } };
    const listeners = {};
    vm.runInNewContext(source, {
      window: { Kip: { init: fn => fn(), $: sel => (sel === '[data-js-module~="keys"]' ? reader : null) }, location },
      document: { documentElement: { getAttribute: () => mode }, addEventListener: (t, fn) => { listeners[t] = fn; } },
    });
    listeners.keydown({ key: 'ArrowRight', target: { nodeType: 1, tagName: 'BODY', closest: () => null }, preventDefault() {} });
    assert.equal(location.href, turns ? '/story/read/salt/2' : '');
  });
}
