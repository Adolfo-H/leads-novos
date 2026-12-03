import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';

// Evaluate the same Alpine state/methods used by the rendered Blade view.
const page = readFileSync(new URL('../../../resources/views/pages/contacts/⚡whatsapp.blade.php', import.meta.url), 'utf8');
const tabs = readFileSync(new URL('../../../resources/views/contacts/whatsapp-tabs.blade.php', import.meta.url), 'utf8');
const search = readFileSync(new URL('../../../resources/views/contacts/whatsapp-pesquisa-simples.blade.php', import.meta.url), 'utf8');
const expression = page.match(/EC_WA_TAB_URL_V20261201[^\n]*\n\s*x-data="([^"]+)"/)?.[1];
assert.ok(expression, 'Alpine state not found');

function setup(path) {
  let current = new URL(path, 'https://prospector.example');
  let replacements = 0;
  const saved = { livewire: { snapshot: 'preserved' }, other: 42 };
  const history = { state: saved, replaceState(state, title, href) {
    assert.equal(state, saved);
    current = new URL(href, current);
    replacements++;
  }};
  const window = { get location() { return current; }, history };
  const mount = () => {
    const instance = runInNewContext(`(${expression})`, { window, URL, URLSearchParams });
    instance.init();
    return instance;
  };
  return { mount, get url() { return current; }, get replacements() { return replacements; } };
}

test('search remains in company after Livewire remount from operation URL', () => {
  const ctx = setup('/contatos/verificacao-whatsapp?aba=operation&busca=teste#wa12-operation');
  const state = ctx.mount();
  assert.equal(state.tab, 'operation');
  state.selectTab('company');
  assert.equal(state.tab, 'company');
  assert.equal(ctx.url.searchParams.get('aba'), 'company');
  assert.equal(ctx.url.searchParams.get('busca'), 'teste');
  assert.equal(ctx.url.hash, '#wa12-company');
  assert.equal(ctx.mount().tab, 'company');
  state.selectTab('company');
  assert.equal(ctx.replacements, 1);
});

test('query and hash support all three tabs, with explicit anchors winning', () => {
  for (const [url, expected] of [
    ['?aba=company', 'company'], ['?aba=operation', 'operation'], ['?aba=numbers', 'numbers'],
    ['?aba=operation#wa11-empresa', 'company'], ['?aba=operation#wa12-company', 'company'],
    ['?aba=company#wa16-review', 'operation'], ['?aba=operation#wa8-lista', 'numbers'],
    ['?aba=company#wa12-operation', 'operation'], ['?aba=invalid', 'numbers'], ['', 'numbers'],
  ]) assert.equal(setup('/contatos/verificacao-whatsapp' + url).mount().tab, expected, url);
});

test('intentional navigation back to number list or operations works after company search', () => {
  const ctx = setup('/contatos/verificacao-whatsapp?aba=company#wa12-company');
  const state = ctx.mount();
  state.selectTab('numbers');
  assert.equal(ctx.mount().tab, 'numbers');
  assert.equal(ctx.url.hash, '#wa8-lista');
  state.selectTab('operation');
  assert.equal(ctx.mount().tab, 'operation');
  assert.equal(ctx.url.hash, '#wa12-operation');
  state.selectTab('invalid');
  assert.equal(ctx.mount().tab, 'operation');
});

test('all tab controls use the same navigation and the search uses an explicit HTTP action', () => {
  for (const tab of ['numbers','company','operation']) assert.ok(tabs.includes(`x-on:click="selectTab('${tab}')"`));
  assert.ok(page.includes(`x-on:click="selectTab('operation')">Verificar números agora`));
  assert.ok(page.includes(`x-on:wa12-show-numbers.window="selectTab('numbers')"`));
  assert.ok(search.includes(`method="POST" action="{{ route('contacts.whatsapp.public-search-http-v2') }}"`));
  assert.ok(search.includes('name="wa88_name"'));
  assert.ok(search.includes('@csrf'));
  assert.ok(!search.includes('wire:submit="searchPublicCompanyV88"'));
  assert.ok(search.includes('Atualizar resultados'));
  assert.ok(search.includes('wire:poll.visible.12s'));
  assert.ok(page.includes('wire:poll.30s'));
});
