const assert = require('assert');
const { handler, TEMPLATES } = require('./notify');

(async () => {
  assert.deepStrictEqual(TEMPLATES, {
    otp: 792122,
    signup: 659677,
    order_confirmed: 421284,
    ready: 604420,
    survey: 159632,
    order_new: 691928,
    low_stock: 159632
  });
  const call = body => handler({ httpMethod: 'POST', headers: {}, body: JSON.stringify(body) });
  let r = await handler({ httpMethod: 'GET', headers: {}, body: '' });
  assert.strictEqual(r.statusCode, 405);
  r = await call({ action: 'status' });
  const status = JSON.parse(r.body);
  assert.strictEqual(status.ok, true);
  assert.strictEqual(status.provider, 'sms.ir');
  assert.strictEqual(status.sms, false);
  assert.strictEqual(status.templates, 7);
  r = await call({ action: 'sms', to: '09120000000', text: 'سلام', event: 'ready', params: { CODE: 'DT-1' } });
  assert.strictEqual(JSON.parse(r.body).error, 'sms_not_configured');
  r = await call({ action: 'sms', to: '123', text: 'سلام' });
  assert.strictEqual(r.statusCode, 400);
  r = await call({ action: 'otp_send', phone: '09120000000' });
  assert.strictEqual(JSON.parse(r.body).error, 'otp_not_configured');
  process.env.OTP_SECRET = 'test-secret-value-not-for-production';
  process.env.SMSIR_API_KEY = 'fake';
  r = await call({ action: 'otp_verify', phone: '09120000000', code: '11111', token: '1.abc' });
  assert.strictEqual(JSON.parse(r.body).ok, false);
  console.log('notify tests passed');
})().catch(e => { console.error(e); process.exit(1); });
