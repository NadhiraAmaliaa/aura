<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Atur Ulang Password – AURA</title>
    <style>
        body { font-family: -apple-system, Segoe UI, Arial, sans-serif; background: #f1f5f9; margin: 0; padding: 24px 12px; color: #1f2937; }
        .container { max-width: 600px; margin: 0 auto; background: #fff; border-radius: 12px; overflow: hidden; box-shadow: 0 4px 14px rgba(0,0,0,0.08); }
        .header { background: #1a5c35; color: #fff; padding: 28px 32px; }
        .header .brand { margin: 0; font-size: 24px; font-weight: 700; letter-spacing: 1px; }
        .header .tagline { margin: 4px 0 0; font-size: 13px; opacity: 0.85; }
        .body { padding: 32px; }
        .body p { line-height: 1.6; margin: 0 0 16px; font-size: 15px; }
        .btn-wrap { text-align: center; margin: 8px 0 24px; }
        .btn { display: inline-block; padding: 12px 28px; background: #1a5c35; color: #ffffff !important; text-decoration: none; border-radius: 8px; font-size: 15px; font-weight: 600; }
        .link { word-break: break-all; font-size: 13px; color: #555; }
        .footer { padding: 18px 32px; background: #f9fafb; border-top: 1px solid #e5e7eb; font-size: 12px; color: #888; text-align: center; }
    </style>
</head>
<body>
    <div class="container">
        <div class="header">
            <p class="brand">AURA</p>
            <p class="tagline">Sistem Absensi Peserta Magang</p>
        </div>
        <div class="body">
            <p>Yth. {{ $name }},</p>
            <p>
                Kami menerima permintaan untuk mengatur ulang password akun Admin AURA Anda.
                Klik tombol di bawah ini untuk membuat password baru.
            </p>

            <div class="btn-wrap">
                <a href="{{ $url }}" class="btn">Atur Ulang Password</a>
            </div>

            <p>
                Tautan ini berlaku selama <strong>{{ $expireMinutes }} menit</strong> dan hanya dapat
                digunakan satu kali. Setelah password diubah, Anda akan keluar dari semua perangkat dan
                masuk kembali dengan NIK dan password baru.
            </p>
            <p>
                Jika Anda tidak meminta pengaturan ulang password, abaikan email ini. Password Anda
                tidak akan berubah.
            </p>
            <p class="link">
                Jika tombol tidak berfungsi, salin tautan berikut ke browser Anda:<br>
                {{ $url }}
            </p>

            <p style="margin-top: 24px; font-size: 13px; color: #888;">
                Email ini dikirim otomatis oleh AURA. Mohon tidak membalas email ini.
            </p>
        </div>
        <div class="footer">
            AURA &mdash; Sistem Absensi Peserta Magang &middot; PTPN Holding
        </div>
    </div>
</body>
</html>
