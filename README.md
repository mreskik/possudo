# posv1-laravel (sudopos)

Backend **POS kasir** SUDO. Aplikasi ini berjalan **lokal di komputer kasir** tiap cabang: menyediakan API untuk
frontend POS/Kiosk, menyimpan transaksi di database lokal, mencetak struk ke printer, lalu **menyinkronkan**
datanya dengan ERP lewat `sudobridge`. Kasir tetap bisa berjualan walau internet putus; data dikirim begitu
koneksi kembali.

## Arsitektur singkat

```
Browser kasir (frontend POS / Kiosk)
        │  HTTP
        ▼
posv1-laravel (Apache + PHP, lokal)  ──►  MySQL/MariaDB lokal (mr_* master, tr_* transaksi)
        │                │
        │                └──►  sudopayment  (QRIS / payment gateway)
        ▼
sudobridge  ◄──►  DB ERP (sudocore2)  ◄──  sudomobile (order dari aplikasi mobile)
```

- **Setup pertama kali:** wizard memilih cabang dengan akun ERP, lalu menarik data master (menu, harga, pajak,
  metode bayar, dst) dan menyimpannya ke tabel `mr_*` lokal.
- **Push ke ERP:** dayshift, order, dan pembayaran lokal dikirim berkala ke ERP (`sync:push`).
- **Pull order mobile:** order dari sudomobile yang sudah dibayar ditarik ke `tr_order` lokal lewat WebSocket
  ke `sudobridge` (`mobile-order:pull`).

## Teknologi

PHP `^8.3` · Laravel 13 · MySQL/MariaDB · `mike42/escpos-php` (cetak ESC/POS ke printer Windows) ·
`textalk/websocket` · Windows Service via NSSM · Apache.

## Struktur folder

| Folder | Isi |
|---|---|
| `app/Http/Controllers` | Pintu API: auth, setup, order, payment, dayshift, kiosk, sync, dll |
| `app/Services` | Logika bisnis (order, pembayaran, cetak, sinkronisasi, pull order mobile) |
| `app/Console/Commands` | Perintah Artisan untuk background job (lihat di bawah) |
| `app/Models` | Model tabel lokal |
| `routes/api.php` | Semua endpoint API (`/api/...`) |
| `routes/web.php` | Menyajikan frontend: `/` → `public/pos`, `/kiosk` → `public/kiosk` |
| `database/migrations` | Skema database lokal |
| `public/pos`, `public/kiosk` | Hasil build frontend POS dan Kiosk |
| `public/poslama` | Build POS versi lama |
| `deploy/nssm` | Skrip pasang/lepas background job sebagai Windows Service |

Kode sumber frontend POS ada di project terpisah `sudopos/posv1-vue`.

## Menjalankan untuk pengembangan

```bash
composer install
cp .env.example .env          # lalu isi nilainya (lihat bagian Konfigurasi)
php artisan key:generate
php artisan migrate
php artisan serve             # atau lewat Apache
```

Prasyarat: PHP 8.3+, Composer, MySQL/MariaDB. `vendor/` ikut di-commit karena kasir tidak menjalankan
`composer install` saat update.

## Konfigurasi (`.env`)

`.env` berisi rahasia dan **tidak boleh di-commit**. Salin dari `.env.example`, isi nilainya sendiri.

| Kunci | Fungsi |
|---|---|
| `SERVER_ENDPOINT` | Alamat `sudobridge` (setup, sync, push, pull) |
| `PAYMENT_GATEWAY_ENDPOINT` | Alamat `sudopayment` (QRIS) |
| `SYNC_PUSH_INTERVAL_SECONDS` | Jeda push data ke ERP |
| `HTTP_VERIFY_SSL` | Verifikasi sertifikat SSL saat memanggil server |
| `DB_*` | Koneksi database lokal |
| `APP_VERSION`, `APP_RELEASE_DATE` | Versi yang ditampilkan POS dan dikirim ke ERP (`X-App-Version`) |

Sisanya adalah kunci bawaan Laravel (log, session, cache, mail).

## Background job

Empat proses berjalan terus sebagai Windows Service:

| Service | Perintah Artisan | Fungsi |
|---|---|---|
| `POS-SendHeartbeat` | `heartbeat:send` | Kirim denyut branch ke ERP tiap 5 detik saat dayshift terbuka |
| `POS-PullMobileOrder` | `mobile-order:pull` | Tarik order mobile yang sudah dibayar ke `tr_order` lokal |
| `POS-KioskCheckPendingPayment` | `kiosk:check-pending-payment` | Cek status pembayaran order Kiosk/POS yang masih pending, tiap 1 menit |
| `POS-SyncPush` | `sync:push` | Push dayshift, order, dan pembayaran lokal ke ERP |

Pasang atau lepas (jalankan PowerShell **sebagai Administrator**):

```powershell
cd deploy\nssm
.\install-services.ps1 -PhpPath "C:\xampp\php\php.exe"   # idempotent, aman diulang
.\uninstall-services.ps1
```

Perlu `nssm.exe` (sudah ada di `deploy/nssm`). Status kesehatan tiap job dicatat di tabel `sys_job_health`.

## Update dan rilis

- Update di kasir dilakukan oleh **`posUpdater`**: hentikan service → unduh zip rilis → ganti folder →
  kembalikan `.env`, `storage/app`, dan `public/img` → `php artisan migrate --force` → nyalakan service.
- Zip diambil dari **GitHub Release** repo ini: lampirkan berkas bernama persis **`posv1-laravel.zip`** ke rilis
  terbaru (isi: source lengkap termasuk `vendor/` dan build frontend, **tanpa** `.env`).
- Karena `.env` kasir dipertahankan saat update, `APP_VERSION` di `.env` tidak ikut berubah otomatis.

## Dokumentasi

Dokumentasi API dan background job ada di repo terpisah **`documentation`**:

- `documentation/sudopos/posv1-laravel/DOKUMENTASI API/` — setup, master, POS/order/payment, Kiosk, sync.
- `documentation/sudopos/posv1-laravel/DOKUMENTASI BACKGROUND JOB/` — tiap job dan pola umumnya.

Daftar endpoint terkini bisa dibuat dengan `php artisan route:list --path=api`.
