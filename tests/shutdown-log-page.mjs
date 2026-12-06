#!/usr/bin/env node
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import vm from 'node:vm';

const source = readFileSync(new URL('../emhttp/plugins/dynamix/include/Boot.php', import.meta.url), 'utf8');
const code = source.slice(source.indexOf('var bootlog_done'), source.indexOf('function reboot_now'))
  .replace(/<\?=_\('([^']*)'\)\?>/g, '$1')
  .replace(/<\?if \(\$syslog_saved\):\?>[\s\S]*?<\?endif;\?>/g, '');

function page() {
  const elements = new Map();
  const callbacks = { timers: [] };
  const $ = (selector) => {
    if (!elements.has(selector)) elements.set(selector, { text: '', hidden: true });
    const element = elements.get(selector);
    const query = {
      attr(name, value) { element[name] = value; return query; },
      prop(name, value) { element[name] = value; return query; },
      text(value) { element.text = typeof value === 'function' ? value(0, element.text) : value; return query; },
    };
    return query;
  };
  $.get = () => ({
    done(callback) { callbacks.done = callback; return this; },
    fail(callback) { callbacks.fail = callback; return this; },
  });
  const context = vm.createContext({ $, setTimeout: (callback) => callbacks.timers.push(callback) });
  vm.runInContext(code, context);
  context.bootlog_open();
  return { context, callbacks, elements };
}

test('a ready endpoint exposes the viewer', () => {
  const { callbacks, elements } = page();
  callbacks.done();
  callbacks.timers.forEach((callback) => callback());
  assert.equal(elements.get('.js-bootLogView').src, '/logterminal/shutdownlog/');
  assert.equal(elements.get('.js-bootLogView').hidden, false);
  assert.equal(elements.get('.js-bootLog').hidden, false);
});

test('a failed start gives feedback without loading a broken iframe', () => {
  const { callbacks, elements } = page();
  callbacks.fail();
  assert.match(elements.get('.js-bootLogNote').text, /could not be opened/);
  assert.equal(elements.has('.js-bootLogView'), false);
});

test('shutdown during startup does not navigate the iframe afterward', () => {
  const { context, callbacks, elements } = page();
  context.bootlog_closed();
  callbacks.done();
  callbacks.timers.forEach((callback) => callback());
  assert.equal(elements.has('.js-bootLogView'), false);
  assert.match(elements.get('.js-bootLogNote').text, /server stopped responding/);
});

test('startup failure and repeated shutdown notifications preserve one closure note', () => {
  const { context, callbacks, elements } = page();
  context.bootlog_closed();
  callbacks.fail();
  context.bootlog_closed();
  const note = elements.get('.js-bootLogNote').text;
  assert.equal(note.match(/server stopped responding/g).length, 1);
  assert.match(note, /could not be opened/);
});
