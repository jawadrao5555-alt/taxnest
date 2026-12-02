import assert from 'node:assert/strict';
import { assertControlContrast } from './ui-control-contrast.mjs';

const billingPaths = {
  di: '/billing/plans',
  pos: '/pos/billing',
  fbrpos: '/fbr-pos/billing',
};

async function requireTheme(page, dark) {
  await page.waitForFunction(
    expected => document.documentElement.classList.contains('dark') === expected,
    dark,
    { timeout: 5000 }
  );
}

async function openPage(page, baseUrl, path, dark, dismiss) {
  const url = new URL(path, baseUrl);
  const response = await page.goto(url.href, { waitUntil: 'domcontentloaded' });
  assert(response?.ok(), `${url.pathname}: expected a successful signed-in page`);
  assert.equal(new URL(page.url()).pathname, url.pathname);
  await requireTheme(page, dark);
  await dismiss(page);
}

async function verifyHealthcare(page, baseUrl, dark, dismiss, screenshot) {
  const controls = [
    ['/health/dashboard', '[data-health-module="opd"] > p', 'Healthcare OPD module description'],
    ['/health/settings', 'main a[href$="/health/settings/modules"] > p', 'Healthcare Settings module description'],
    ['/health/billing', 'main h1 + p', 'Healthcare Billing counter description'],
  ];
  for (const [path, selector, label] of controls) {
    await openPage(page, baseUrl, path, dark, dismiss);
    await assertControlContrast(page.locator(selector), label);
    await screenshot(path.split('/').at(-1));
  }
}

async function verifyBilling(page, baseUrl, product, dark, fixture, dismiss, screenshot) {
  const plansPath = billingPaths[product];
  const checkoutPath = product === 'di' ? '/billing/checkout' : plansPath + '/checkout';
  const { planId, planName, originalPlanId } = fixture;
  await openPage(page, baseUrl, plansPath, dark, dismiss);
  const plans = page.locator('[data-company-billing]');
  const planCard = id => plans.locator('.tn-billing-plan').filter({
    has: page.locator(product === 'di'
      ? `input[name="plan_id"][value="${id}"]`
      : `[data-configured-cycle-quote="${id}"]`),
  });
  const currentBadge = planCard(originalPlanId).getByText(
    product === 'di' ? 'Current Plan' : 'YOUR PLAN', { exact: true });
  await currentBadge.waitFor({ state: 'visible' });
  const plan = planCard(planId);
  await assertControlContrast(plan.getByRole('heading', { name: planName, exact: true }), 'Plan name');
  if (product === 'di') {
    await openPage(page, baseUrl, checkoutPath + '?plan_id=' + planId, dark, dismiss);
  } else {
    const period = plan.getByLabel('Billing period', { exact: true });
    const review = plan.getByRole('link', { name: 'Review this package and period' });
    await assertControlContrast(period, 'Plan billing period');
    await assertControlContrast(plan.locator('.tn-billing-muted'), 'Plan availability description');
    await assertControlContrast(review, 'Plan review link');
    await Promise.all([page.waitForURL(url => url.pathname === checkoutPath), review.click()]);
    assert.equal(new URL(page.url()).searchParams.get('plan_id'), String(planId));
    await requireTheme(page, dark);
    await dismiss(page);
  }

  const form = page.locator(`[data-checkout-plan="${planId}"]`);
  const choice = form.getByLabel('Billing period and payable total', { exact: true });
  const review = form.getByRole('button', { name: 'Select period and review quote' });
  await assertControlContrast(choice, 'Checkout billing period');
  await assertControlContrast(review, 'Checkout review quote');
  await choice.focus();
  await page.keyboard.press('Tab');
  await assertControlContrast(review, 'Checkout review quote keyboard focus', { minimum: 3, focus: true });
  await screenshot('checkout');

  const cycles = await choice.locator('option').evaluateAll(options => options.map(option => option.value));
  assert(cycles.length, 'Checkout has no available billing cycle');
  await choice.selectOption(cycles[0]);
  const shownTotal = (await choice.locator('option:checked').innerText()).split('PKR ')[1]?.trim();
  assert(shownTotal, 'Checkout period did not display a payable total');
  const quote = page.locator('#selected-package-quote');
  assert.equal(await quote.count(), 0, 'The new checkout session already has a saved quote');
  const [submission, navigation] = await Promise.all([
    page.waitForRequest(request => new URL(request.url()).pathname === checkoutPath && request.method() === 'POST'),
    page.waitForNavigation({ waitUntil: 'domcontentloaded' }),
    review.click(),
  ]);
  const submitted = new URLSearchParams(submission.postData() ?? '');
  assert.equal(submitted.get('plan_id'), String(planId));
  assert.equal(submitted.get('billing_cycle'), cycles[0]);
  const reviewUrl = new URL(page.url());
  assert(navigation?.ok(), 'Checkout did not render a successful review');
  assert.equal(reviewUrl.pathname, checkoutPath);
  assert.equal(reviewUrl.searchParams.get('plan_id'), String(planId));
  // Request the review again to check that the selected quote survived navigation.
  await openPage(page, baseUrl, checkoutPath + '?plan_id=' + planId, dark, dismiss);
  assert.equal(await quote.locator('input[name="billing_cycle"]').inputValue(), cycles[0]);
  assert.equal(await quote.locator('input[name="pricing_plan_id"]').inputValue(), String(planId));
  const paid = quote.getByLabel('Amount you paid (PKR)', { exact: true });
  await assertControlContrast(paid, 'Checkout paid amount');
  assert((await quote.innerText()).includes('PKR ' + shownTotal), 'Saved quote changed the chosen total');
  assert.equal(Number(await paid.inputValue()), Number(shownTotal.replaceAll(',', '')));
  await assertControlContrast(quote.getByLabel('Payment method'), 'Checkout payment method');
  await assertControlContrast(quote.getByLabel('Transaction reference', { exact: true }), 'Checkout transaction reference');
  const submitReceipt = quote.getByRole('button', { name: 'Submit receipt for review' });
  await assertControlContrast(submitReceipt, 'Checkout receipt review');
  await quote.locator('input[name="proof"]').focus();
  await page.keyboard.press('Tab');
  await assertControlContrast(submitReceipt, 'Checkout receipt review keyboard focus', { minimum: 3, focus: true });
  await screenshot('quote');

  // Quote selection writes only a fictional pending selection in the disposable DB.
  await openPage(page, baseUrl, plansPath, dark, dismiss);
  await currentBadge.waitFor({ state: 'visible' });
}

export async function websiteBillingContrastWorkflow(page, journey, viewport, { baseUrl, dismiss, saveEvidenceScreenshot, pass }) {
  const { product, dark, cases } = journey.websiteBillingContrast;
  const label = `${journey.name}/${viewport.width}`;
  const screenshot = name => saveEvidenceScreenshot(page, `${journey.name}-${viewport.width}-${name}`);
  if (product === 'health') {
    await verifyHealthcare(page, baseUrl, dark, dismiss, screenshot);
    pass(`${label}: signed-in dashboard, Settings and Billing counter contrast`);
  } else {
    await verifyBilling(page, baseUrl, product, dark, cases[viewport.width], dismiss, screenshot);
    pass(`${label}: signed-in plan and checkout contrast, keyboard-focus review, quote total and unchanged active plan`);
  }
}
