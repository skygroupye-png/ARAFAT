import http from 'node:http';

const port = Number(process.env.PORT || 3000);
const host = '0.0.0.0';

const html = `<!doctype html>
<html lang="ar" dir="rtl">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <title>AutoMate AI — Android Project</title>
  <meta name="description" content="Smart auto-reply assistant for messaging apps with keyword rules, contact filters, WorkManager scheduling, driving mode, and local JSON backup." />
  <style>
    :root {
      --bg: #0f172a;
      --card: #1e293b;
      --border: #334155;
      --text: #f8fafc;
      --muted: #94a3b8;
      --accent: #10b981;
      --accent-soft: rgba(16, 185, 129, 0.14);
    }
    * { box-sizing: border-box; }
    body {
      margin: 0;
      min-height: 100vh;
      font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
      background: radial-gradient(circle at top, #1e293b 0%, var(--bg) 60%);
      color: var(--text);
      display: grid;
      place-items: center;
      padding: 24px;
    }
    main {
      width: 100%;
      max-width: 680px;
      background: var(--card);
      border: 1px solid var(--border);
      border-radius: 16px;
      padding: 28px;
      box-shadow: 0 20px 50px rgba(0, 0, 0, 0.35);
    }
    .badge {
      display: inline-block;
      padding: 4px 12px;
      border-radius: 999px;
      background: var(--accent-soft);
      color: #6ee7b7;
      font-size: 13px;
      font-weight: 600;
      margin-bottom: 14px;
    }
    h1 {
      margin: 0 0 10px;
      font-size: 24px;
    }
    p {
      margin: 0 0 16px;
      color: var(--muted);
      line-height: 1.7;
    }
    .box {
      background: rgba(15, 23, 42, 0.65);
      border: 1px solid var(--border);
      border-radius: 12px;
      padding: 16px;
      margin-top: 16px;
    }
    .box h2 {
      margin: 0 0 8px;
      font-size: 15px;
      color: var(--text);
    }
    ul {
      margin: 0;
      padding-right: 18px;
      color: var(--muted);
      line-height: 1.8;
      font-size: 14px;
    }
    code {
      font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
      background: rgba(148, 163, 184, 0.14);
      padding: 2px 6px;
      border-radius: 6px;
      color: #e2e8f0;
      direction: ltr;
      display: inline-block;
    }
  </style>
</head>
<body>
  <main>
    <span class="badge">Android Kotlin + Jetpack Compose</span>
    <h1>AutoMate AI</h1>
    <p>
      هذا المستودع هو مشروع تطبيق أندرويد أصلي في مجلد <code>app/</code> ولا يعمل كتطبيق ويب داخل المتصفح.
      تم توفير خادم المعاينة هذا لإبقاء بيئة المعاينة مستقرة دون التأثير على ملفات بناء Gradle.
    </p>
    <div class="box">
      <h2>بناء وتشغيل نسخة الأندرويد (APK)</h2>
      <ul>
        <li>عبر GitHub Actions باستخدام المسار <code>.github/workflows/build-apk.yml</code> لإنتاج ملف <code>app-debug.apk</code>.</li>
        <li>أو محلياً عبر Android Studio / Gradle بالأمر <code>./gradlew assembleDebug</code> واختبارات <code>./gradlew testDebugUnitTest</code>.</li>
      </ul>
    </div>
  </main>
</body>
</html>`;

const server = http.createServer((req, res) => {
  if (req.url === '/healthz') {
    res.writeHead(200, { 'Content-Type': 'application/json; charset=utf-8' });
    res.end(JSON.stringify({ ok: true, project: 'AutoMate AI Android' }));
    return;
  }
  res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' });
  res.end(html);
});

server.listen(port, host, () => {
  console.log(`Preview companion server listening on http://${host}:${port}`);
});
