import assert from 'node:assert/strict';
import test from 'node:test';
import vm from 'node:vm';
import { readFileSync } from 'node:fs';

// comic.js against a three-slide strip: arrows and taps follow the reading
// direction, the page is kept per episode, and view links keep it.
const source = readFileSync(new URL('../../public/assets/comic.js', import.meta.url), 'utf8');

function page({ rtl = false, saved = null, hash = '' } = {}) {
  const jumps = [];
  const listeners = {};
  const stored = new Map(saved ? [['kip:comic:7:2', saved]] : []);
  const article = { getAttribute: () => '2', closest: () => unit };
  const unit = { getAttribute: () => '/story/read/salt/2' };
  const slides = ['e2p1', 'e2p2', 'e2end'].map(id => ({ id, scrollIntoView: () => jumps.push(id) }));
  const strip = {
    clientWidth: 100, scrollLeft: 0,
    getAttribute: k => (k === 'dir' && rtl ? 'rtl' : null),
    closest: () => article,
    getBoundingClientRect: () => ({ left: 0, width: 300 }),
    addEventListener: (t, fn) => { listeners['strip-' + t] = fn; },
  };
  const link = { attrs: { 'data-comic-view': 'scroll' }, getAttribute(k) { return this.attrs[k]; }, setAttribute(k, v) { this.attrs[k] = v; }, addEventListener: (t, fn) => { listeners['link-' + t] = fn; } };
  const reader = { getAttribute: () => '7' };
  const bar = {
    attrs: { 'data-p-start': '20', 'data-p-end': '60' }, props: {},
    getAttribute(k) { return this.attrs[k]; }, setAttribute(k, v) { this.attrs[k] = v; },
    style: { setProperty: (k, v) => { bar.props[k] = v; } },
  };
  const pct = { textContent: '60%' };
  const Kip = {
    init: fn => fn(),
    $: sel => ({ '[data-js-module~="comic"]': reader, '.comic-strip': strip, '.h-entry': article, '.reader-progress': bar, '.reader-pct': pct }[sel] || null),
    $$: sel => (sel === '.comic-slide' ? slides : sel === '[data-comic-view]' ? [link] : []),
  };
  vm.runInNewContext(source, {
    window: {
      Kip, location: { hash }, requestAnimationFrame: fn => fn(),
      localStorage: { getItem: k => stored.get(k) ?? null, setItem: (k, v) => stored.set(k, v) },
    },
    document: { getElementById: id => slides.find(s => s.id === id) || null, addEventListener: (t, fn) => { listeners[t] = fn; } },
  });
  const press = key => listeners.keydown({ key, target: { closest: () => null }, preventDefault() {} });
  const tap = x => listeners['strip-click']({ target: { tagName: 'IMG' }, clientX: x });
  return { jumps, press, tap, strip, stored, link, listeners, bar, pct };
}

test('arrows and outer-third taps turn left to right', () => {
  const p = page();
  p.press('ArrowRight');
  p.tap(290);
  p.tap(150);
  p.press('ArrowLeft'); // already on the first slide
  assert.deepEqual(p.jumps, ['e2p2', 'e2p2']);
});

test('right to left turns the other way', () => {
  const p = page({ rtl: true });
  p.press('ArrowRight'); // back from the first page: nowhere to go
  p.press('ArrowLeft');
  p.tap(10);
  assert.deepEqual(p.jumps, ['e2p2', 'e2p2']);
});

test('the page is kept per episode, restored unless the link names one, and carried to another view', () => {
  const p = page({ saved: 'e2p2' });
  assert.deepEqual(p.jumps, ['e2p2']);
  p.strip.scrollLeft = -100;
  p.listeners['strip-scroll']();
  assert.equal(p.stored.get('kip:comic:7:2'), 'e2p2');
  p.listeners['link-click']();
  assert.equal(p.link.attrs.href, '/story/read/salt/2?view=scroll#e2p2');
  assert.deepEqual(page({ saved: 'e2p2', hash: '#e2p1' }).jumps, []);
});

test('the percent and the bar move across the episode as pages turn', () => {
  const p = page({ rtl: true });
  const shown = () => [p.pct.textContent, p.bar.props['--p-end'], p.bar.attrs['aria-valuenow']];
  assert.deepEqual(shown(), ['20%', '20%', '20']);
  p.strip.scrollLeft = -100;
  p.listeners['strip-scroll']();
  assert.deepEqual(shown(), ['40%', '40%', '40']);
  p.strip.scrollLeft = -200;
  p.listeners['strip-scroll']();
  assert.deepEqual(shown(), ['60%', '60%', '60']);
});
