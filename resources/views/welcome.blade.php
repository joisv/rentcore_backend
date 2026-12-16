<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>SewaKasir - Aplikasi Kasir & Manajemen Usaha Rental</title>
    <meta name="description" content="SewaKasir membantu usaha rental mengelola booking, pengembalian, denda keterlambatan, stok multi-cabang, peran kasir, dan cetak struk termal Bluetooth.">
    <meta property="og:site_name" content="SewaKasir">
    <meta property="og:title" content="SewaKasir - Aplikasi Kasir & Manajemen Usaha Rental">
    <meta property="og:description" content="Aplikasi kasir dan manajemen usaha rental dengan booking, denda otomatis, multi-cabang, dan struk termal Bluetooth.">
    <style>
        :root {
            --bg: #F8FAFC;
            --card: #FFFFFF;
            --ink: #0F172A;
            --muted: #475569;
            --subtle: #64748B;
            --border: #E2E8F0;
            --accent: #0F766E;
            --accent-soft: #F0FDFA;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Inter, Helvetica, Arial, sans-serif;
            background: var(--bg);
            color: var(--ink);
            line-height: 1.65;
            -webkit-font-smoothing: antialiased;
        }
        a { color: var(--accent); }
        .topbar {
            background: var(--card);
            border-bottom: 1px solid var(--border);
            padding: 14px 20px;
        }
        .topbar-inner, .container {
            max-width: 900px;
            margin: 0 auto;
        }
        .topbar-inner {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            flex-wrap: wrap;
        }
        .brand {
            font-weight: 800;
            font-size: 16px;
            letter-spacing: 0.04em;
            color: var(--ink);
            text-decoration: none;
        }
        .nav-links {
            display: flex;
            gap: 16px;
            font-size: 13px;
            font-weight: 600;
        }
        .nav-links a {
            color: var(--muted);
            text-decoration: none;
        }
        .container {
            padding: 36px 16px 56px;
        }
        .hero {
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 32px 28px;
            margin-bottom: 20px;
            box-shadow: 0 1px 3px rgba(15, 23, 42, 0.04);
        }
        h1 {
            margin: 0 0 10px;
            font-size: 34px;
            line-height: 1.2;
            font-weight: 800;
            letter-spacing: -0.02em;
        }
        h2 {
            margin: 0 0 12px;
            font-size: 20px;
            line-height: 1.3;
            font-weight: 800;
        }
        p { margin: 0 0 12px; }
        .lead {
            color: var(--muted);
            font-size: 16px;
            max-width: 720px;
        }
        .card {
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 28px;
            margin-bottom: 20px;
            box-shadow: 0 1px 3px rgba(15, 23, 42, 0.04);
        }
        .features {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
            gap: 14px;
            margin-top: 16px;
        }
        .feature {
            border: 1px solid var(--border);
            border-radius: 10px;
            padding: 16px;
            background: var(--bg);
        }
        .feature h3 {
            margin: 0 0 6px;
            font-size: 15px;
            font-weight: 700;
        }
        .feature p {
            margin: 0;
            color: var(--muted);
            font-size: 14px;
        }
        .notice {
            background: var(--accent-soft);
            border-color: #CCFBF1;
        }
        .notice ul {
            margin: 12px 0 16px;
            padding-left: 20px;
            color: var(--muted);
        }
        .notice li { margin-bottom: 6px; }
        footer {
            color: var(--subtle);
            font-size: 13px;
            text-align: center;
            padding-top: 8px;
        }
        footer a { color: var(--muted); font-weight: 600; }
        @media (max-width: 600px) {
            h1 { font-size: 28px; }
            .hero, .card { padding: 22px 18px; }
        }
    </style>
</head>
<body>
    <header class="topbar">
        <div class="topbar-inner">
            <a class="brand" href="/">SewaKasir</a>
            <nav class="nav-links" aria-label="Navigasi utama">
                <a href="#fitur">Fitur</a>
                <a href="#google-sign-in">Google Sign-In</a>
                <a href="https://sewakasir.online/privacy-policy">Kebijakan Privasi</a>
            </nav>
        </div>
    </header>

    <main class="container">
        <section class="hero">
            <h1>SewaKasir</h1>
            <p class="lead">
                Aplikasi kasir &amp; manajemen usaha rental untuk toko, penyewaan kamera, alat outdoor, dan bisnis sewa lainnya.
                Dikembangkan oleh <strong>Time2Shine</strong>.
            </p>
        </section>

        <section class="card" id="fitur">
            <h2>Fitur Utama SewaKasir</h2>
            <p class="lead">Semua kebutuhan operasional usaha rental dalam satu aplikasi.</p>
            <div class="features">
                <article class="feature">
                    <h3>Booking &amp; Pengembalian</h3>
                    <p>Catat booking sewa, jadwal pengambilan, dan pengembalian unit secara akurat.</p>
                </article>
                <article class="feature">
                    <h3>Denda Keterlambatan Otomatis</h3>
                    <p>Hitung denda keterlambatan secara otomatis berdasarkan aturan usaha Anda.</p>
                </article>
                <article class="feature">
                    <h3>Inventori Multi-Cabang</h3>
                    <p>Kelola stok unit di setiap cabang dan lakukan transfer stok antar-cabang.</p>
                </article>
                <article class="feature">
                    <h3>Peran Owner &amp; Kasir</h3>
                    <p>Atur hak akses owner dan kasir agar setiap transaksi tetap terkendali dan aman.</p>
                </article>
                <article class="feature">
                    <h3>Cetak Struk Termal Bluetooth</h3>
                    <p>Cetak struk pembayaran langsung dari aplikasi ke printer termal Bluetooth.</p>
                </article>
            </div>
        </section>

        <section class="card notice" id="google-sign-in">
            <h2>Transparansi Data Google Sign-In</h2>
            <p>
                Saat Anda masuk menggunakan Google, SewaKasir hanya meminta informasi profil dasar untuk keperluan autentikasi akun
                dan pengelolaan akses toko/cabang:
            </p>
            <ul>
                <li>Nama</li>
                <li>Alamat email</li>
                <li>Foto profil</li>
            </ul>
            <p>
                Seluruh data ditransmisikan melalui koneksi aman HTTPS. SewaKasir tidak menjual data pengguna kepada pihak ketiga.
                Pelajari lebih lanjut di <a href="https://sewakasir.online/privacy-policy">Kebijakan Privasi SewaKasir</a>.
            </p>
        </section>
    </main>

    <footer>
        <p>
            &copy; {{ date('Y') }} SewaKasir &bull; Dikembangkan oleh Time2Shine &bull;
            <a href="https://sewakasir.online/privacy-policy">Kebijakan Privasi</a>
        </p>
    </footer>
</body>
</html>
