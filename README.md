# CRM-MRO — hosting di Vercel (Docker + PHP/FrankenPHP)

## Langkah 1 — Hosting dulu, tanpa database
1. Buat repository GitHub **private**. Unggah ISI folder ini sehingga `Dockerfile` berada di AKAR repository
   (bukan di dalam subfolder).
2. vercel.com > Add New > Project > impor repository tersebut. Pada layar konfigurasi, pastikan
   **Framework Preset = Container** (jika ada di daftar) dan Root Directory dikosongkan. Klik Deploy.
3. Setelah selesai, buka `https://NAMA-PROYEK.vercel.app/health.php`.
   Hasil `{"status":"ok",...}` = HOSTING BERHASIL.
4. Buka `/` : akan muncul pesan "Koneksi database gagal". Itu NORMAL sebelum database dipasang.

Bila langkah 3 gagal, lihat Deployment > Build Logs dan Runtime Logs, lalu kirim isinya.

## Langkah 2 — Pasang database (nanti)
Impor dump (disimpan di luar Git) lalu `database/vercel_tables.sql` ke MySQL/MariaDB eksternal.
Di Vercel > Settings > Environment Variables isi `DATABASE_URL` (mysql://USER:PASS@HOST:PORT/NAMA_DB)
dan `DB_SSL=1`, lalu redeploy. Detail variabel lain ada di `.env.example`.

## Jangan commit
Dump SQL asli, isi `uploads/`, dan file `.env` (sudah diabaikan oleh `.gitignore`).
