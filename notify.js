// Decotak — SMS / Email / OTP gateway.
// Works as a Netlify Function and (via server.js) on any Node.js 18+ host (Iranian VPS/cloud).
// All secrets come from environment variables — see .env.example
const crypto = require('crypto');
const hits = new Map();
const J = (c, o) => ({ statusCode: c, headers: { 'content-type': 'application/json; charset=utf-8' }, body: JSON.stringify(o) });
const env = k => process.env[k] || '';
const smsirOn = () => !!(env('SMSIR_API_KEY') && (env('SMSIR_LINE') || env('SMS_TEMPLATES')));
const kavOn = () => !!env('KAVENEGAR_API_KEY');
const smsOn = () => smsirOn() || kavOn();
const smtpOn = () => !!(env('SMTP_HOST') && env('SMTP_USER') && env('SMTP_PASS'));
const resendOn = () => !!(env('RESEND_API_KEY') && env('MAIL_FROM'));
const mailOn = () => smtpOn() || resendOn();
const okPhone = p => /^09\d{9}$/.test(p || '');
const okMail = m => /^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(m || '');
const templates = () => { try { return JSON.parse(env('SMS_TEMPLATES') || '{}'); } catch { return {}; } };

function limited(ip) {
  const now = Date.now(), a = (hits.get(ip) || []).filter(t => now - t < 3600e3);
  a.push(now); hits.set(ip, a);
  return a.length > 30;
}
async function postJson(url, headers, body) {
  const r = await fetch(url, { method: 'POST', headers: { 'content-type': 'application/json', ...headers }, body: JSON.stringify(body) });
  if (!r.ok) throw new Error(url + ' ' + r.status);
  return r;
}
// ev = event name (e.g. order_confirmed); params = { CODE, DATE }
async function sendSms(to, text, ev, params = {}) {
  const tpl = ev && templates()[ev];
  if (smsirOn()) {
    if (tpl) {
      return postJson('https://api.sms.ir/v1/send/verify', { 'x-api-key': env('SMSIR_API_KEY'), accept: 'application/json' }, {
        mobile: to, templateId: Number(tpl),
        parameters: Object.entries(params).filter(([, v]) => v !== '').map(([name, value]) => ({ name, value: String(value) }))
      });
    }
    return postJson('https://api.sms.ir/v1/send/bulk', { 'x-api-key': env('SMSIR_API_KEY'), accept: 'application/json' },
      { lineNumber: Number(env('SMSIR_LINE')), messageText: text, mobiles: [to] });
  }
  const base = `https://api.kavenegar.com/v1/${env('KAVENEGAR_API_KEY')}`;
  if (tpl) {
    const p = new URLSearchParams({ receptor: to, template: String(tpl) });
    const vals = Object.values(params).filter(v => v !== '');
    ['token', 'token2', 'token3'].forEach((k, i) => { if (vals[i] !== undefined) p.set(k, String(vals[i]).replace(/\s+/g, '-')); });
    const r = await fetch(`${base}/verify/lookup.json?${p}`);
    if (!r.ok) throw new Error('kavenegar ' + r.status);
    return;
  }
  const p = new URLSearchParams({ receptor: to, message: text });
  if (env('KAVENEGAR_SENDER')) p.set('sender', env('KAVENEGAR_SENDER'));
  const r = await fetch(`${base}/sms/send.json`, { method: 'POST', headers: { 'content-type': 'application/x-www-form-urlencoded' }, body: p });
  if (!r.ok) throw new Error('kavenegar ' + r.status);
}
async function sendMail(to, subject, text) {
  if (smtpOn()) {
    const nodemailer = require('nodemailer');
    const t = nodemailer.createTransport({ host: env('SMTP_HOST'), port: Number(env('SMTP_PORT') || 465), secure: env('SMTP_SECURE') !== '0', auth: { user: env('SMTP_USER'), pass: env('SMTP_PASS') } });
    await t.sendMail({ from: env('MAIL_FROM') || env('SMTP_USER'), to, subject, text });
    return;
  }
  await postJson('https://api.resend.com/emails', { authorization: 'Bearer ' + env('RESEND_API_KEY') },
    { from: env('MAIL_FROM'), to: [to], subject, text });
}
const sign = s => crypto.createHmac('sha256', env('OTP_SECRET')).update(s).digest('hex');

exports.handler = async (event) => {
  if (event.httpMethod !== 'POST') return J(405, { ok: false });
  const origins = env('ALLOWED_ORIGINS');
  const h = event.headers || {};
  if (origins && h.origin && !origins.split(',').map(s => s.trim()).includes(h.origin)) return J(403, { ok: false });
  let b; try { b = JSON.parse(event.body || '{}'); } catch { return J(400, { ok: false }); }
  const ip = h['x-nf-client-connection-ip'] || h['x-forwarded-for'] || h['client-ip'] || 'x';
  try {
    if (b.action === 'status') return J(200, { ok: true, sms: smsOn(), email: mailOn(), otp: !!env('OTP_SECRET'), templates: Object.keys(templates()).length });
    if (limited(ip)) return J(429, { ok: false, error: 'rate' });
    if (b.action === 'sms') {
      if (!smsOn()) return J(200, { ok: false, error: 'sms_not_configured' });
      if (!okPhone(b.to) || !b.text || String(b.text).length > 300) return J(400, { ok: false });
      await sendSms(b.to, String(b.text), b.event, b.params || {}); return J(200, { ok: true });
    }
    if (b.action === 'email') {
      if (!mailOn()) return J(200, { ok: false, error: 'email_not_configured' });
      if (!okMail(b.to) || !b.text || String(b.text).length > 2000) return J(400, { ok: false });
      await sendMail(b.to, String(b.subject || 'Decotak').slice(0, 120), String(b.text)); return J(200, { ok: true });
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
  } catch (e) { return J(502, { ok: false, error: 'provider_failed' }); }
};
