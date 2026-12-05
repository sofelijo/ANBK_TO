<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Akses sementara dihentikan - TOA</title>
    <link rel="icon" href="data:,">
    <style>
        *{box-sizing:border-box}body{margin:0;min-height:100vh;display:grid;place-items:center;padding:24px;background:#f8fafc;color:#0f172a;font-family:system-ui,sans-serif}main{max-width:560px;padding:36px;border:1px solid #e2e8f0;border-radius:20px;background:white}h1{font-size:26px;line-height:1.3}p{line-height:1.7;color:#475569}.brand{font-weight:800;color:#059669}a{display:inline-block;color:#047857;font-weight:700}[hidden]{display:none!important}
    </style>
</head>
<body>
<main>
    <p class="brand">TOA · Try Out Adaptif</p>
    <h1>Akses sementara dihentikan</h1>
    <p>{{ $message }}</p>
    <p>{{ $details ?? 'Pembatasan berlaku 7–10 Desember 2026, pukul 06.30–12.30 WIB. Siswa, operator, dan admin utama tetap dapat menggunakan TOA.' }}</p>
    @if($returnToExam ?? false)<p><a href="{{ route('assessments.index') }}">Kembali ke try out →</a></p>@endif
    <p>Halaman ini tidak memperbarui data atau memeriksa server secara otomatis.</p>
    <a id="resume" href="{{ route('dashboard') }}" hidden>Buka kembali TOA →</a>
    <noscript><p>Silakan buka kembali TOA setelah pukul 12.30 WIB.</p></noscript>
</main>
<script>
    (() => {
        // A local timer only. No fetch, polling, or automatic reload.
        const remaining = Math.max(0, Date.parse(@json($endsAt)) - @json(now()->getTimestampMs()));
        setTimeout(() => { document.getElementById('resume').hidden = false; }, remaining);
    })();
</script>
</body>
</html>
