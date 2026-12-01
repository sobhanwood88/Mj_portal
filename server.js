// اجرای دکوتاک روی هاست لینوکس:  node server.js
// فایل .env را کنار همین فایل بگذارید. مسیر API:  POST /api/notify
const http = require('http'), fs = require('fs'), path = require('path');
const { handler } = require('./notify');

try {
  for (const l of fs.readFileSync(path.join(__dirname, '.env'), 'utf8').split('\n')) {
    const m = l.match(/^\s*([A-Z0-9_]+)\s*=\s*(.*)\s*$/);
    if (m && !process.env[m[1]]) process.env[m[1]] = m[2].replace(/^["']|["']$/g, '');
  }
} catch {}

const PORT = Number(process.env.PORT || 3000);
const HOST = process.env.HOST || '0.0.0.0';
const INDEX = path.join(__dirname, 'index.html');

const server = http.createServer((req, res) => {
  const url = (req.url || '/').split('?')[0];
  if (url === '/api/notify') {
    let body = '';
    req.on('data', d => { body += d; if (body.length > 1e5) req.destroy(); });
    req.on('end', async () => {
      try {
        const r = await handler({ httpMethod: req.method, headers: req.headers, body });
        res.writeHead(r.statusCode, r.headers);
        res.end(r.body);
      } catch (e) {
        res.writeHead(500, { 'content-type': 'application/json; charset=utf-8' });
        res.end(JSON.stringify({ ok: false }));
      }
    });
    return;
  }
  if (url !== '/' && url !== '/index.html' && url !== '/dashboard') {
    // هر مسیر دیگر هم همان صفحه است تا لینک‌های داخلی خراب نشوند
  }
  res.writeHead(200, { 'content-type': 'text/html; charset=utf-8', 'cache-control': 'no-cache' });
  fs.createReadStream(INDEX).pipe(res);
});

server.listen(PORT, HOST, () => console.log('Decotak on http://' + HOST + ':' + PORT));
