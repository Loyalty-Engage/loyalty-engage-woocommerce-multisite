const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '..', 'assets/js/loyalty-page.js'), 'utf8');

async function renderScenario(currentTier = 'Brons', guest = false, pageText = {}, description = '', display = {}) {
  const children = { levels: [], rewards: [] };
  const requests = [];
  const clicks = [];
  const elements = {
    'lew-loyalty-page': { dataset: { apiBase: '/api', customerId: '1', coins: '10', points: '2000', currentTier } },
    'lew-levels-section': { hidden: true },
    'lew-levels': { innerHTML: '', appendChild(node) { children.levels.push(node); } },
    'lew-rewards-grid': { innerHTML: '', appendChild(node) { children.rewards.push(node); } },
    'lew-message': { textContent: '', className: '' }
  };
  if (guest) {
    elements['lew-loyalty-page'].dataset = { apiBase: '/api', customerId: '0', loginUrl: '/my-account/' };
  }
  if (display.levels === false) {
    delete elements['lew-levels'];
    delete elements['lew-levels-section'];
  }
  if (display.rewards === false) delete elements['lew-rewards-grid'];
  const document = {
    getElementById(id) { return elements[id] || null; },
    createElement() { return { className: '', innerHTML: '', querySelector() { return { addEventListener(event, handler) { clicks.push(handler); } }; } }; }
  };
  const window = {
    lewRestNonce: 'nonce',
    lewLoyaltyText: pageText,
    location: { href: '' },
    lewLoyaltyLevels: [
      { name: 'Brons', requiredPoints: 0 },
      { name: 'Zilver', requiredPoints: 500 },
      { name: 'Goud', requiredPoints: 1500 }
    ]
  };
  const fetch = (url, options) => { requests.push({ url, options }); if (display.catalogFails) return Promise.reject(new Error('Offline')); return Promise.resolve({
    ok: true,
    status: 200,
    json: () => Promise.resolve({ matchedProducts: [
      { loyalty: { title: 'Later cadeau - Een <img src=x> verblijf', description, imageUrl: 'https://images.example/reward.jpg?size=large&fit=cover', product_type: 'physical', coinPrice: 50, requiredLoyaltyTierName: 'Goud' }, shopify: { image: 'https://images.example/wc-fallback.jpg' }, storefront: { claimable: false, badgeLabel: display.badgeLabel || '' } },
      { loyalty: { title: 'Verrassing', product_type: 'future_type', coinPrice: 100 } },
      { loyalty: { title: 'Cadeaubon', product_type: 'discount_code', coinPrice: 50, sku: 'GIFT-50' }, shopify: { image: 'https://images.example/wc-voucher.jpg' }, storefront: { badgeLabel: display.voucherBadge || '' } },
      { loyalty: { title: 'Gouden cadeau', product_type: 'discount_code', coinPrice: 0, requiredTier: 'Goud', requiredPoints: 1500 } }
    ] })
  }); };

  vm.runInNewContext(source, { window, document, fetch, setTimeout });
  await new Promise(setImmediate);
  return { children, elements, requests, clicks, window };
}

test('guests see every reward and future level but can only navigate to login', async () => {
  const { children, requests, clicks, window } = await renderScenario('', true);
  assert.equal(children.rewards.length, 4);
  assert.equal(children.levels.length, 3);
  children.levels.forEach(level => assert.match(level.className, /is-locked/));
  children.rewards.forEach(reward => {
    assert.match(reward.innerHTML, /Log in om te sparen/);
    assert.doesNotMatch(reward.innerHTML, /Cadeaubon claimen|Cadeau kiezen|<select/);
  });
  clicks.forEach(click => click());
  assert.equal(window.location.href, '/my-account/');
  assert.equal(requests.length, 1);
  assert.equal(requests[0].options.method, 'GET');
  assert.equal(requests[0].url, '/api/products?includeAll=1');
  assert.equal(Object.hasOwn(requests[0].options.headers, 'X-WP-Nonce'), false);
});

test('shows configured future levels and every catalog reward', async () => {
  const { children, elements, requests } = await renderScenario();
  assert.equal(requests[0].options.headers['X-WP-Nonce'], 'nonce');
  assert.equal(elements['lew-levels-section'].hidden, false);
  assert.deepEqual(children.levels.map((level) => level.innerHTML.match(/<strong>(.*?)<\/strong>/)[1]), ['Brons', 'Zilver', 'Goud']);
  assert.match(children.levels[1].className, /is-locked/);
  assert.equal(children.rewards.length, 4);
  assert.match(children.rewards[0].innerHTML, /Later cadeau/);
  assert.match(children.rewards[0].innerHTML, /disabled/);
  assert.match(children.rewards[1].innerHTML, /Verrassing/);
  assert.match(children.rewards[1].innerHTML, /Binnenkort beschikbaar/);
  assert.match(children.rewards[2].innerHTML, /Nog 40 coins nodig/);
  assert.match(children.rewards[2].innerHTML, /disabled/);
});

test('an unconfigured current title must not mark all configured levels as achieved', async () => {
  const { children } = await renderScenario('Bourgondier');
  children.levels.slice(0, 3).forEach(level => assert.match(level.className, /is-locked/));
  assert.match(children.levels[3].className, /is-current/);
  assert.match(children.rewards[3].innerHTML, /Beschikbaar vanaf Goud/);
});

test('a known middle title reaches earlier levels but not later levels despite high points', async () => {
  const { children } = await renderScenario('Zilver');
  assert.match(children.levels[0].className, /is-reached/);
  assert.match(children.levels[1].className, /is-current/);
  assert.match(children.levels[2].className, /is-locked/);
});

test('customer-specific display names and templates do not change coin eligibility', async () => {
  const { children } = await renderScenario('Brons', false, {
    ui_coins_label: 'Smaakpunten', ui_points_label: 'Smaakpunten', ui_current_level: 'Jouw titel',
    ui_gift_type: '<img src=x>', ui_coins_needed: 'Nog {{coins}} {{coinsLabel}}'
  });
  assert.match(children.levels[0].innerHTML, /Jouw titel/);
  assert.match(children.levels[1].innerHTML, /Vanaf 500 Smaakpunten/);
  assert.match(children.rewards[2].innerHTML, /50 Smaakpunten/);
  assert.match(children.rewards[2].innerHTML, /disabled.*Nog 40 Smaakpunten/);
  assert.doesNotMatch(children.rewards[2].innerHTML, /coins/);
  assert.match(children.rewards[0].innerHTML, /&lt;img src=x&gt;/);
});

test('renders API images first, falls back to WooCommerce and invents no missing image', async () => {
  const { children } = await renderScenario();
  assert.match(children.rewards[0].className, /has-image/);
  assert.match(children.rewards[0].innerHTML, /src="https:\/\/images.example\/reward.jpg\?size=large&amp;fit=cover"/);
  assert.match(children.rewards[0].innerHTML, /loading="lazy" decoding="async"/);
  assert.doesNotMatch(children.rewards[0].innerHTML, /wc-fallback/);
  assert.match(children.rewards[2].innerHTML, /src="https:\/\/images.example\/wc-voucher.jpg"/);
  assert.doesNotMatch(children.rewards[1].innerHTML, /<img/);
  assert.doesNotMatch(children.rewards[1].className, /has-image/);
});

test('marks only the numeric level requirement for optional CSS hiding', async () => {
  const { children } = await renderScenario();
  assert.match(children.rewards[3].innerHTML, /<span class="lew-card__requirement">.*Vanaf 1500 punten<\/span>/);
  assert.match(children.rewards[3].innerHTML, /disabled.*Beschikbaar vanaf Goud/);
  assert.doesNotMatch(children.rewards[2].innerHTML, /lew-card__requirement/);
});

test('exposes title suffixes for styling without changing the full title or inserting HTML', async () => {
  const { children } = await renderScenario();
  assert.match(children.rewards[0].innerHTML, /<span class="lew-card__name">Later cadeau<\/span>/);
  assert.match(children.rewards[0].innerHTML, /<span class="lew-card__subtitle">Een &lt;img src=x&gt; verblijf<\/span>/);
  assert.match(children.rewards[0].innerHTML, /title="Later cadeau - Een &lt;img src=x&gt; verblijf"/);
  assert.doesNotMatch(children.rewards[0].innerHTML, /<img src=x>/);
  assert.doesNotMatch(children.rewards[2].innerHTML, /lew-card__subtitle/);
});

test('prefers the existing API description over the long title suffix', async () => {
  const { children } = await renderScenario('Brons', false, {}, 'De bestaande API-subtitel <strong>veilig</strong>');
  const html = children.rewards[0].innerHTML;
  assert.match(html, /<span class="lew-card__name">Later cadeau<\/span>/);
  assert.match(html, /<span class="lew-card__subtitle">De bestaande API-subtitel &lt;strong&gt;veilig&lt;\/strong&gt;<\/span>/);
  assert.doesNotMatch(html, /<span class="lew-card__subtitle">Een/);
  assert.match(html, /disabled/);
});

test('levels still render while the rewards block is disabled', async () => {
  const { children, elements, requests } = await renderScenario('Brons', false, {}, '', { rewards: false });
  assert.equal(children.levels.length, 3);
  assert.equal(elements['lew-levels-section'].hidden, false);
  assert.equal(children.rewards.length, 0);
  assert.equal(requests.length, 1);
});

test('configured levels remain visible if the catalog fails and rewards are disabled', async () => {
  const { children, elements } = await renderScenario('Brons', false, {}, '', { rewards: false, catalogFails: true });
  assert.equal(children.levels.length, 3);
  assert.equal(elements['lew-levels-section'].hidden, false);
});

test('rewards retain tier restrictions when the titles block is disabled', async () => {
  const { children } = await renderScenario('Zilver', false, {}, '', { levels: false });
  assert.equal(children.levels.length, 0);
  assert.equal(children.rewards.length, 4);
  assert.match(children.rewards[3].innerHTML, /disabled.*Beschikbaar vanaf Goud/);
});

test('no catalog request is made when both titles and rewards are disabled', async () => {
  const { children, requests } = await renderScenario('Brons', false, {}, '', { levels: false, rewards: false });
  assert.equal(requests.length, 0);
  assert.equal(children.levels.length, 0);
  assert.equal(children.rewards.length, 0);
});

test('per-reward badges override global labels and remain escaped without changing eligibility', async () => {
  const { children } = await renderScenario('Brons', false, {}, '', { badgeLabel: 'Olijfolie <img src=x>', voucherBadge: 'Cadeaukaart' });
  assert.match(children.rewards[0].innerHTML, /<span class="lew-card__type">Olijfolie &lt;img src=x&gt;<\/span>/);
  assert.doesNotMatch(children.rewards[0].innerHTML, /<img src=x>/);
  assert.match(children.rewards[0].innerHTML, /disabled.*Binnenkort beschikbaar/);
  assert.match(children.rewards[2].innerHTML, /<span class="lew-card__type">Cadeaukaart<\/span>/);
  assert.match(children.rewards[3].innerHTML, /<span class="lew-card__type">Cadeaubon<\/span>/);
});
