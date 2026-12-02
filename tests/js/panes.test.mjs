import assert from 'node:assert/strict';
import test from 'node:test';
import vm from 'node:vm';
import { readFileSync } from 'node:fs';

// panes.js runs against a small fake page: the reader box, its two top-bar
// controls, a bar link to the same sheet, and a scrolling Contents list.
const source = readFileSync(new URL('../../public/assets/panes.js', import.meta.url), 'utf8');

class El {
  constructor(tag, attrs = {}, classes = []) {
    this.tagName = tag.toUpperCase(); this.attrs = { ...attrs }; this.cls = new Set(classes);
    this.listeners = {}; this.parentNode = null; this.children = [];
    this.classList = {
      contains: c => this.cls.has(c),
      toggle: (c, force) => { const on = force === undefined ? !this.cls.has(c) : force; on ? this.cls.add(c) : this.cls.delete(c); return on; },
      add: c => this.cls.add(c), remove: c => this.cls.delete(c),
    };
  }
  add(child) { child.parentNode = this; this.children.push(child); return child; }
  getAttribute(k) { return k in this.attrs ? this.attrs[k] : null; }
  setAttribute(k, v) { this.attrs[k] = String(v); }
  addEventListener(type, fn) { (this.listeners[type] ||= []).push(fn); }
  closest(sel) {
    const hrefs = sel.includes('#contents') ? ['#contents', '#text'] : [];
    for (let el = this; el; el = el.parentNode) { if (el.tagName === 'A' && hrefs.includes(el.getAttribute('href'))) { return el; } }
    return null;
  }
  matches(sel) { return sel === ':target' && this.page.location.hash === '#' + this.attrs.id; }
  getBoundingClientRect() { return this.rect(); }
  click() { this.page.click(this); }
}

function page() {
  const location = { hash: '' };
  const docListeners = {}, winListeners = {};
  const body = new El('body');
  const reader = body.add(new El('div', { 'data-js-module': 'keys panes' }, ['reader']));
  const ctlContents = reader.add(new El('a', { href: '#contents' }, ['rt-ctl', 'is-open']));
  const ctlText = reader.add(new El('a', { href: '#text' }, ['rt-ctl', 'is-open']));
  const barContents = reader.add(new El('a', { href: '#contents' }, ['bar-item']));
  const contents = reader.add(new El('aside', { id: 'contents' }));
  const text = reader.add(new El('aside', { id: 'text' }));
  // the list box shows 100px; each row is 20px tall at its index
  const list = contents.add(new El('ol'));
  list.scrollTop = 0; list.scrollHeight = 400; list.clientHeight = 100; list.overflowY = 'auto';
  list.rect = () => ({ top: 0, bottom: 100 });
  const rows = Array.from({ length: 20 }, (_, i) => {
    const li = list.add(new El('li'));
    li.rect = () => ({ top: i * 20 - list.scrollTop, bottom: i * 20 + 20 - list.scrollTop, height: 20 });
    return li;
  });
  rows[15].cls.add('is-current');
  const all = [body, reader, ctlContents, ctlText, barContents, contents, text, list, ...rows];
  const p = { location, reader, ctlContents, ctlText, barContents, contents, list, rows, observers: [] };
  all.forEach(el => { el.page = p; });
  const fire = (target, extra = {}) => {
    const e = { target, button: 0, defaultPrevented: false, preventDefault() { this.defaultPrevented = true; }, ...extra };
    (docListeners.click || []).forEach(fn => fn(e));
    return e;
  };
  p.click = target => fire(target);
  p.fire = fire;
  const select = (sel, root) => {
    if (sel === '[data-js-module~="panes"]') { return [reader]; }
    if (sel.startsWith('.rt-ctl')) { return [ctlContents, ctlText]; }
    if (sel === 'li.is-current') { return rows.filter(r => r.cls.has('is-current')); }
    throw new Error('unexpected selector ' + sel + (root ? '' : ''));
  };
  const Kip = { init: fn => fn(), $: (s, r) => select(s, r)[0] || null, $$: (s, r) => select(s, r) };
  const context = {
    window: { Kip, location, MutationObserver: true, addEventListener: (t, fn) => { (winListeners[t] ||= []).push(fn); } },
    document: { body, getElementById: id => all.find(el => el.attrs.id === id) || null, addEventListener: (t, fn) => { (docListeners[t] ||= []).push(fn); } },
    getComputedStyle: el => ({ overflowY: el.overflowY || 'visible' }),
    MutationObserver: class { constructor(fn) { p.observers.push(fn); } observe() {} },
  };
  context.window.MutationObserver = context.MutationObserver;
  vm.runInNewContext(source, context);
  return p;
}

test('the top-bar controls become disclosure buttons, open by default', () => {
  const p = page();
  for (const [ctl, id] of [[p.ctlContents, 'contents'], [p.ctlText, 'text']]) {
    assert.equal(ctl.getAttribute('role'), 'button');
    assert.equal(ctl.getAttribute('aria-controls'), id);
    assert.equal(ctl.getAttribute('aria-expanded'), 'true');
  }
});

test('a control click collapses its panel and a second click restores it', () => {
  const p = page();
  const e = p.fire(p.ctlContents);
  assert.equal(e.defaultPrevented, true, 'the #contents jump is replaced by the toggle');
  assert.equal(p.reader.classList.contains('no-contents'), true);
  assert.equal(p.ctlContents.classList.contains('is-open'), false);
  assert.equal(p.ctlContents.getAttribute('aria-expanded'), 'false');
  p.fire(p.ctlContents);
  assert.equal(p.reader.classList.contains('no-contents'), false);
  assert.equal(p.ctlContents.getAttribute('aria-expanded'), 'true');
  assert.equal(p.reader.classList.contains('no-text'), false, 'the other panel is untouched');
});

test('Space on a control toggles it like a button', () => {
  const p = page();
  let prevented = false;
  p.ctlText.listeners.keydown.forEach(fn => fn({ key: ' ', preventDefault() { prevented = true; } }));
  assert.equal(prevented, true, 'Space does not scroll the page');
  assert.equal(p.reader.classList.contains('no-text'), true);
});

test('a second tap on the link of an open sheet closes it', () => {
  const p = page();
  const opening = p.fire(p.barContents);
  assert.equal(opening.defaultPrevented, false, 'a closed sheet opens through its #contents link');
  p.location.hash = '#contents';
  const closing = p.fire(p.barContents);
  assert.equal(closing.defaultPrevented, true);
  assert.equal(p.location.hash, 'sheet-close');
  assert.equal(p.reader.classList.contains('no-contents'), false, 'a bar link never collapses the desktop panel');
});

test('modified clicks belong to the browser', () => {
  const p = page();
  const e = p.fire(p.ctlContents, { metaKey: true });
  assert.equal(e.defaultPrevented, false);
  assert.equal(p.reader.classList.contains('no-contents'), false);
});

test('the contents list opens on the current chapter and moves only when it does', () => {
  const p = page();
  assert.ok(p.list.scrollTop > 0, 'row 15 sat below the fold, so the list scrolled to it');
  p.list.scrollTop = 0; // the reader scrolls the list back up by hand
  p.observers.forEach(fn => fn([]));
  assert.equal(p.list.scrollTop, 0, 'a class change that leaves the current row in place never yanks the list');
  p.rows[15].cls.delete('is-current'); p.rows[18].cls.add('is-current');
  p.observers.forEach(fn => fn([]));
  assert.ok(p.list.scrollTop > 0, 'infinite scroll moved the current chapter, so the list follows');
});
