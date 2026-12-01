// Run Decotak on any Node.js 18+ server (e.g. an Iranian VPS):  node server.js
// Serves index.html (SPA fallback) and the notify API at /api/notify and /.netlify/functions/notify
const http = require('http'), fs = require('fs'), path = require('path');
const { handler } = require('./netlify/functions/notify');
try { for (const l of fs.readFileSync(path.join(__dirname, '.env'), 'utf8').split('\n')) { const m = l.match(/^\s*([A-Z0-9_]+)\s*=\s*(.*)\s*$/); if (m && !process.env[m[1]]) process.env[m[1]] = m[2].replace(/^["']|["']$/g, ''); } } catch {}
const PORT = process.env.PORT || 3000, INDEX = path.join(__dirname, 'index.html');
http.createServer((req, res) => {
  if (req.url.split('?')[0] === '/api/notify' || req.url.split('?')[0] === '/.netlify/functions/notify') {
    let body = ''; req.on('data', d => { body += d; if (body.length > 1e5) req.destroy(); });
    req.on('end', async () => {
      const r = await handler({ httpMethod: req.method, headers: req.headers, body });
      res.writeHead(r.statusCode, r.headers); res.end(r.body);
    });
    return;
  }
  res.writeHead(200, { 'content-type': 'text/html; charset=utf-8', 'cache-control': 'no-cache' });
  fs.createReadStream(INDEX).pipe(res);
}).listen(PORT, () => console.log('Decotak running on port ' + PORT));
