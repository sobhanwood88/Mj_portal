// Decotak — درگاه پیامک sms.ir و ایمیل، برای هاست لینوکس (Node.js 18+).
// رازها فقط از متغیر محیطی می‌آیند. نمونه: .env.example
//
// شناسه قالب‌های تأییدشده در پنل sms.ir:
//   otp              792122   پارامتر: CODE
//   signup           659677   پارامتر: NAME
//   order_confirmed  421284   پارامتر: CODE , DATE
//   ready            604420   پارامتر: CODE
//   survey           159632   پارامتر: CODE
//   order_new        691928   پارامتر: CODE
//   low_stock        159632   پارامتر: CODE
// نام پارامترها باید دقیقاً با «نام پارامتر» همان قالب در پنل sms.ir یکی باشد.
const crypto = require('crypto');

const TEMPLATES = {
  otp: 792122,
  signup: 659677,
  order_confirmed: 421284,
  ready: 604420,
  survey: 159632,
  order_new: 691928,
  low_stock: 159632
};
const TEMPLATE_PARAMS = {
  otp: ['CODE'],
  signup: ['NAME'],
  order_confirmed: ['CODE', 'DATE'],
  ready: ['CODE'],
  survey: ['CODE'],
  order_new: ['CODE'],
  low_stock: ['CODE']
};

const hits = new Map();
const J = (c, o) => ({ statusCode: c, headers: { 'content-type': 'application/json; charset=utf-8' }, body: JSON.stringify(o) });
const env = k => process.env[k] || '';
const smsOn = () => !!env('SMSIR_API_KEY');
const lineOn = () => !!env('SMSIR_LINE');
const smtpOn = () => !!(env('SMTP_HOST') && env('SMTP_USER') && env('SMTP_PASS'));
const resendOn = () => !!(env('RESEND_API_KEY') && env('MAIL_FROM'));
const mailOn = () => smtpOn() || resendOn();
const okPhone = p => /^09\d{9}$/.test(p || '');
const okMail = m => /^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(m || '');

function limited(ip) {
  const now = Date.now(), a = (hits.get(ip) || []).filter(t => now - t < 3600e3);
  a.push(now); hits.set(ip, a);
  return a.length > 30;
}

async function postJson(url, headers, body) {
  const r = await fetch(url, { method: 'POST', headers: { 'content-type': 'application/json', accept: 'application/json', ...headers }, body: JSON.stringify(body) });
  const t = await r.text();
  let msg = '';
  try { msg = (JSON.parse(t).message || JSON.parse(t).Message || ''); } catch { msg = t; }
  if (!r.ok) {
    const e = new Error('sms');
    e.detail = String(msg || ('HTTP ' + r.status)).slice(0, 180);
    throw e;
  }
  return t;
}

function templateParams(ev, params) {
  const allow = TEMPLATE_PARAMS[ev] || [];
  return allow
    .filter(name => params && params[name] !== undefined && String(params[name]) !== '')
    .map(name => ({ name, value: String(params[name]).slice(0, 100) }));
}

// ev = نام رویداد؛ params = { CODE, DATE, NAME }
async function sendSms(to, text, ev, params = {}) {
  if (!smsOn()) throw Object.assign(new Error('config'), { code: 'sms_not_configured' });
  const id = ev && TEMPLATES[ev];
  if (id) {
    return postJson('https://api.sms.ir/v1/send/verify', { 'x-api-key': env('SMSIR_API_KEY') }, {
      mobile: to,
      templateId: Number(id),
      parameters: templateParams(ev, params)
    });
  }
  if (!lineOn()) throw Object.assign(new Error('config'), { code: 'line_required' });
  return postJson('https://api.sms.ir/v1/send/bulk', { 'x-api-key': env('SMSIR_API_KEY') }, {
    lineNumber: Number(env('SMSIR_LINE')),
    messageText: String(text || '').slice(0, 500),
    mobiles: [to]
  });
}

async function sendMail(to, subject, text) {
  if (smtpOn()) {
    const nodemailer = require('nodemailer');
    const t = nodemailer.createTransport({
      host: env('SMTP_HOST'),
      port: Number(env('SMTP_PORT') || 465),
      secure: env('SMTP_SECURE') !== '0',
      auth: { user: env('SMTP_USER'), pass: env('SMTP_PASS') }
    });
    await t.sendMail({ from: env('MAIL_FROM') || env('SMTP_USER'), to, subject, text });
    return;
  }
  if (!resendOn()) throw Object.assign(new Error('config'), { code: 'email_not_configured' });
  await postJson('https://api.resend.com/emails', { authorization: 'Bearer ' + env('RESEND_API_KEY') },
    { from: env('MAIL_FROM'), to: [to], subject, text });
}

const sign = s => crypto.createHmac('sha256', env('OTP_SECRET')).update(s).digest('hex');

exports.handler = async (event) => {
  if (event.httpMethod !== 'POST') return J(405, { ok: false });
  const origins = env('ALLOWED_ORIGINS');
  const h = event.headers || {};
  const origin = h.origin || h.Origin || '';
  if (origins && origin && !origins.split(',').map(s => s.trim()).includes(origin)) return J(403, { ok: false });
  let b; try { b = JSON.parse(event.body || '{}'); } catch { return J(400, { ok: false }); }
  const ip = h['x-forwarded-for'] || h['x-real-ip'] || h['client-ip'] || 'x';
  try {
    if (b.action === 'status') return J(200, {
      ok: true,
      sms: smsOn(),
      line: lineOn(),
      email: mailOn(),
      otp: !!env('OTP_SECRET'),
      provider: 'sms.ir',
      templates: Object.keys(TEMPLATES).length
    });
    if (limited(String(ip).split(',')[0].trim())) return J(429, { ok: false, error: 'rate' });
    if (b.action === 'sms') {
      if (!okPhone(b.to) || !b.text || String(b.text).length > 500) return J(400, { ok: false });
      await sendSms(b.to, String(b.text), b.event, b.params || {});
      return J(200, { ok: true });
    }
    if (b.action === 'email') {
      if (!mailOn()) return J(200, { ok: false, error: 'email_not_configured' });
      if (!okMail(b.to) || !b.text || String(b.text).length > 2000) return J(400, { ok: false });
      await sendMail(b.to, String(b.subject || 'Decotak').slice(0, 120), String(b.text));
      return J(200, { ok: true });
    }
    if (b.action === 'otp_send') {
      const ch = (b.channel || b.kind) === 'email' ? 'email' : 'sms', to = b.to || b.phone;
      if (!env('OTP_SECRET') || (ch === 'sms' ? !smsOn() : !mailOn())) return J(200, { ok: false, error: 'otp_not_configured' });
      if (ch === 'sms' ? !okPhone(to) : !okMail(to)) return J(400, { ok: false });
      const code = String(crypto.randomInt(10000, 99999)), exp = Date.now() + 5 * 60e3;
      if (ch === 'sms') await sendSms(to, `Decotak: کد تأیید شما ${code}`, 'otp', { CODE: code });
      else await sendMail(to, 'کد تأیید Decotak', `کد تأیید شما: ${code}\nاین کد ۵ دقیقه اعتبار دارد.`);
      return J(200, { ok: true, token: `${exp}.${sign(`${to}:${code}:${exp}`)}` });
    }
    if (b.action === 'otp_verify') {
      if (!env('OTP_SECRET')) return J(200, { ok: false });
      const [exp, sig] = String(b.token || '').split('.'), to = b.to || b.phone;
      const good = Number(exp) > Date.now() && sig && sig === sign(`${to}:${b.code}:${exp}`);
      return J(200, { ok: !!good });
    }
    return J(400, { ok: false });
  } catch (e) {
    if (e.code === 'sms_not_configured' || e.code === 'email_not_configured' || e.code === 'otp_not_configured' || e.code === 'line_required') {
      return J(200, { ok: false, error: e.code });
    }
    return J(502, { ok: false, error: 'provider_failed', detail: e.detail || '' });
  }
};

exports.TEMPLATES = TEMPLATES;
