# CRM-MRO — Catatan Perbaikan (Putaran 2: disesuaikan dengan skema SQL asli)

> Putaran 1 dikerjakan **tanpa melihat skema database**. Putaran 2 ini memakai dump asli
> `crm_mro_ticketing.sql` (MariaDB 10.4.28): skema diperbaiki lewat `database/migrasi_perbaikan.sql`
> dan kode disesuaikan. Kali ini alur penuh **sudah dijalankan** terhadap database (65 skenario, lihat bawah).

## Yang saya temukan setelah melihat skema asli

| # | Temuan | Dampak | Perbaikan |
|---|--------|--------|-----------|
| S1 | **Data gate sudah rusak di database Anda**: gate #2, #3 (Closed, `actual_start` NULL, Actual TAT **740344** hari), gate #5 (`actual_start = 0000-00-00`), gate #1 (`plan_end_date` NULL) | Putaran 1 hanya *menandai* data rusak, tidak memperbaikinya | Migrasi memulihkan data (dengan bukti dari `engine_gate_logs`) dan menulis jejak `Data Repair` per gate |
| S2 | `closed_at` ada, tetapi bertipe DATETIME dan di putaran 1 saya **pinjam** sebagai "Actual End" (`tanggal + 00:00:00`) | Koreksi tanggal menimpa jejak waktu penutupan asli | Kolom baru **`actual_end` DATE**. `closed_at` kembali jadi jejak waktu tombol ditekan (`NOW()`) |
| S3 | `engine_tat_items`, `work_center_diary`, `engine_gate_logs`, `engine_projects` **tanpa FK, tanpa CHECK, tanpa index** | `0000-00-00`, gate yatim, tanggal akhir < awal bisa masuk | FK + `CHECK` tanggal/status + index. Terbukti menolak data buruk (lihat bawah) |
| S4 | Aturan "hanya 1 gate Active per engine" hanya dijaga PHP | Dua tab/klik bersamaan bisa menembusnya | `UNIQUE (customer_id, engine_scope, active_slot)` pada kolom virtual |
| S5 | `customers.pic_name` & `pic_email` **NOT NULL tanpa default**, sementara form "Tambah Maskapai" hanya mengisi `company_name` | Gagal di strict mode (di XAMPP non-strict hanya tersimpan kosong) | Dibuat nullable |
| S6 | Dropdown form tiket & kartu landing **tidak memfilter** `eo_assignments.is_active` / `customer_pics.is_active`, padahal server memvalidasi `is_active = 1` | EO melihat opsi/kartu yang kemudian ditolak / terpental | Filter `is_active = 1` ditambahkan |
| S7 | Kode penuh guard `SHOW TABLES / SHOW COLUMNS` (karena skema belum diketahui) | Bila guard salah, fitur **mati tanpa pesan** | Semua guard dibuang; kolom/tabel dipakai langsung |
| S8 | PHP >= 8.1 melempar exception mysqli, PHP 8.0 (XAMPP Anda) tidak | Perilaku error berbeda antar versi | `mysqli_report(MYSQLI_REPORT_OFF)` di `Config/db.php` |
| S9 | `sql_mode` XAMPP non-strict | Tanggal tidak valid disimpan jadi `0000-00-00` tanpa error (akar bug #1) | `Config/db.php` memakai `STRICT_TRANS_TABLES,NO_ZERO_DATE,…` per sesi |

**Koreksi atas catatan putaran 1:** saya menyarankan `ALTER TABLE ... ADD UNIQUE` pada `work_center_diary` dan
`engine_projects`. **Jangan dijalankan** — kedua unique key itu sudah ada (`uq_diary_gate_date`, `uq_cust_engine`),
jadi `ON DUPLICATE KEY` di kode sudah benar sejak awal; perintah itu hanya akan membuat indeks ganda.
Kolom `closed_at` memang ada, tetapi pemakaiannya seperti dijelaskan di S2.

## Langkah pemasangan (urutan penting)

1. **Backup database** (phpMyAdmin → Export).
2. Jalankan `database/migrasi_perbaikan.sql` (phpMyAdmin → tab SQL). Aman dijalankan ulang.
3. Timpa folder aplikasi dengan isi zip ini. **Kode baru dan migrasi harus dipasang bersamaan**: kode putaran 1
   tidak kompatibel dengan skema baru (ia menulis `closed_at` sebagai tanggal, sedangkan CHECK kini mewajibkan `actual_end`).
4. Buka gate yang baru dipulihkan: gate #2, #3, #4 sekarang Closed dengan Actual Start = Plan Start (bukan tebakan
   liar — cocok dengan log Anda: "dimulai 2026-11-27", gate #4 "1 hari"); gate #5 dikembalikan ke **Planned** karena
   log mencatat Actual Start **2026-11-28** (masa depan). Bila tanggal-tanggal itu keliru, gunakan **Koreksi Manual**.

## Hasil pengujian (benar-benar dijalankan)

Lingkungan: PHP 8.3 + MariaDB 10.11 di sandbox, dump asli Anda + migrasi, aplikasi dijalankan lewat HTTP
(login, CSRF, form sungguhan), hasil diverifikasi langsung di baris database.

* **65 dari 65 skenario lulus**: mulai/tutup/koreksi gate, diary (termasuk upsert tanggal sama), gate Active ganda ditolak,
  jalur bug asli (buat gate langsung dengan Actual Start), toggle status mesin, otorisasi antar-customer,
  alur tiket penuh (buat → kirim → reject → revisi → approve), kelola EO/PIC/password, export CSV.
* Constraint terbukti menolak: `0000-00-00`, Active tanpa Actual Start, Closed tanpa Actual End, End < Start,
  Active ganda (huruf/spasi beda), `plan_days = 0`, diary yatim; hapus gate ikut menghapus diary & log (CASCADE).
* Migrasi dijalankan 2× tanpa error dan tanpa mengulang perbaikan data.
* Kode putaran 1 + database asli: tes yang sama **gagal** (masih menampilkan 740344 hari) — jadi tes ini memang mendeteksi masalah.

**Yang belum bisa saya uji:** MariaDB **10.4.28** dan PHP **8.0.28** persis seperti XAMPP Anda (sandbox hanya 10.11 / 8.3).
Langkah paling berisiko beda versi adalah `UNIQUE` pada kolom virtual (langkah D, sengaja ditaruh **terakhir** di skrip):
bila gagal, semua perbaikan lain sudah terpasang dan PHP tetap menolak gate Active ganda. Kode tidak memakai fitur PHP ≥ 8.1.

## Perubahan perilaku yang perlu Anda tahu
* EO **tanpa penugasan aktif** kini melihat dropdown customer **kosong** di form tiket (sebelumnya melihat semua customer lalu ditolak saat submit).
* Penugasan EO yang dinonaktifkan tidak lagi muncul sebagai kartu engine di landing.
* Gate Active yang dibuat/ditutup mengisi `actual_end`/`closed_at` sesuai arti barunya (lihat S2).

## Belum dikerjakan (butuh keputusan Anda)
1. **`customer_pics.engine_scope` berisi "CFM56-7B, V2500"** (form admin menggabung dengan koma) → landing menganggapnya **satu**
   container bernama persis itu. Skema sebenarnya sudah menyiapkan tabel **`pic_engine_scopes`** (kosong, belum dipakai kode)
   untuk satu-PIC-banyak-engine; memakainya menyentuh landing, form tiket, `manage_customers`, `eo_scope`, dan workspace.
2. **`users.engine_scope`** (mis. Mutiara = CFM56) tidak dibaca di mana pun: semua user customer melihat **semua** engine
   milik maskapainya. Apakah akun PIC memang harus dibatasi ke engine-nya sendiri?
3. Hubungkan tiket ke gate (`crm_tickets.gate_id`) agar tambahan TAT yang di-approve masuk ke gate tertentu.
4. Tabel/kolom sisa yang tidak dipakai kode (`tat_items`, `wcd_entries`, `pic_engine_scopes`, `customer_pics.engine_or_scope`,
   `users.engine_scope`) — daftar `DROP` ada di akhir skrip migrasi, **tidak dijalankan otomatis**.
5. `change_password.php` belum memakai CSRF (dilindungi karena wajib mengisi password saat ini); DB masih `root` tanpa password.

---

# Catatan Putaran 1 (tetap berlaku)

## Aplikasi ini untuk apa
Portal ticketing MRO engine (PHP + MySQL) antara **GMF (EO/staff)**, **Customer (maskapai)** dan **Admin**.
- EO mengajukan tiket (PO Procurement / SubCon / Execution & Finding) → Internal Review → dikirim ke Customer → Customer *Approve* atau *Reject/Revisi*.
- Per **engine scope** ada **Workspace**: *TAT Items* (gate: Plan vs Actual TAT), *Work Center Diary* (catatan harian per gate), Project Management, LLP, Workscope, dan tab Action (Customer / Internal).

## Bug TAT Status Item (yang utama)

| # | Bug | Dampak | Perbaikan |
|---|-----|--------|-----------|
| 1 | `mro_workspace.php` insert gate: tipe `bind_param` `"isssisiss"` mengikat **actual_start sebagai integer** (`(int)"2026-11-20"` = 2026) | Gate yang dibuat dengan Actual Start langsung tersimpan `0000-00-00`/gagal; `execute()` tidak dicek sehingga tetap muncul pesan sukses | Kolom & tipe dibangun berpasangan, `execute()` dicek, error ditampilkan |
| 2 | Tanggal `0000-00-00` dihitung apa adanya | Actual TAT jadi ±740.000 hari | Tanggal divalidasi ketat; data rusak ditandai "TIDAK VALID — perlu koreksi", tidak dihitung |
| 3 | Tidak ada `date_default_timezone_set` (PHP default UTC) | Jam 00:00–07:00 WIB "hari ini" mundur 1 hari → TAT & default tanggal meleset | `Asia/Jakarta` di PHP + `SET time_zone '+07:00'` di MySQL (`Config/db.php`) |
| 4 | Koreksi manual Actual TAT pada gate Active tidak berpengaruh (tampilan selalu dihitung ulang dari Actual Start) | Koreksi "tersimpan" tapi angka tidak berubah | Actual TAT selalu diturunkan dari tanggal (Start, dan End untuk Closed); input angka bebas dihapus |
| 5 | Tutup gate selalu memakai **hari tombol ditekan** | Gate yang telat ditutup → Actual TAT membengkak | Form tutup gate punya **Actual End**; TAT dikunci sampai tanggal itu |
| 6 | `start_gate` bisa dijalankan pada gate Closed/Active, tanggal masa depan, tanpa cek engine | Gate Closed bisa "hidup" lagi (unlock) | Hanya status Planned, tanggal ≤ hari ini, `WHERE gate_status='Planned'` |
| 7 | Plan End = start+(days−1) tetapi `tat_gate_helper.php` memakai start+days & TAT eksklusif | Konvensi ganda | Satu konvensi **inklusif** di workspace; helper ditandai tidak terpakai |
| 8 | Toggle mesin → Closed berhasil di form, tapi `landing.php` tetap menampilkan Open bila masih ada tiket belum Approved | Terlihat seperti bug simpan | Closed ditolak (dengan pesan) bila masih ada gate belum Closed / tiket belum Approved; gate baru ditolak pada mesin Closed |
| 9 | Diary boleh tanggal masa depan / sebelum Actual Start | Data diary tidak konsisten dengan TAT | Divalidasi |

Tambahan di tab TAT Items: ringkasan **Total Plan, Tambahan TAT Approved (dari tiket), Revised Plan, Actual vs Revised**, indikator *terlambat mulai*, *melewati Plan End*, dan *lebih cepat dari plan*.

## Perbaikan alur kerja
- **EO tidak punya UI revisi** setelah Customer reject (`revise_ticket.php` yatim). Sekarang ada form **Revisi / Balas Customer** di Workspace → Action Internal, plus catatan Customer terlihat oleh EO.
- `revise_ticket.php`: `bind_param` `"…isiii"` mengikat nama file lampiran sebagai integer (tersimpan `0`) — diperbaiki; log memakai tahap tiket yang sebenarnya.
- Log "BALASAN CUSTOMER" sebelumnya mencatat tahap palsu `3. Sent to Customer` padahal tiket di tahap 2 — diperbaiki.
- **Customer sebelumnya melihat tiket Internal Review** (termasuk estimasi biaya) sebelum dikirim EO, dan bisa reject/balas. Kini customer hanya melihat tahap 3/4 (atau tahap 2 yang sudah ia beri catatan).
- Approve / Kirim ke Customer berpindah dari link GET → POST + CSRF, lalu kembali ke tab asal.

## Keamanan
- EO bisa membuka/mengedit gate **customer/engine mana pun** lewat URL → kini dicek ke `eo_assignments` (atau tiket miliknya); semua query gate dibatasi customer **dan** engine.
- `ticket_form.php`: validasi scope EO di server (sebelumnya hanya isi dropdown).
- CSRF ditambahkan: `update_stage`, `revise_ticket`, `manage_eo` (termasuk toggle yang sebelumnya GET).
- `uploads/security.htaccess` salah nama (tidak aktif) dan isinya `AddHandler cgi-script .php` (justru mengeksekusi PHP). Diganti `uploads/.htaccess` yang menolak eksekusi.
- `reset_demo_user.php` bisa diakses anonim dan menghapus user → hanya CLI/admin.
- Login: `session_regenerate_id`, pesan error seragam. Export CSV: filter customer (`customer_id` vs `customer`) diperbaiki + proteksi formula injection.
- `Actions/create_ticket.php` (tanpa CSRF & duplikat) dijadikan redirect ke `ticket_form.php`.
- `require "partials/…"` / `"config/…"` disesuaikan dengan nama folder asli `Partials/`, `Config/` (gagal di Linux).


---
## Adaptasi hosting Vercel/Docker
Lihat `DEPLOY-VERCEL.md`. File baru: `Config/db_connect.php`, `Config/session.php`, `Config/storage.php`, `download.php`,
`scripts/import_uploads.php`, `database/vercel_tables.sql`, `Dockerfile`, `Caddyfile`, `docker/php.ini`, `docker-compose.yml`, `.env.example`.
Diubah: `Config/db.php`, `Config/firebase.php` (env), `login.php`, `logout.php`, `Config/auth.php`, `Config/security.php` (session),
`ticket_form.php`, `Actions/revise_ticket.php`, `mro_workspace.php` (lampiran di DB), serta baris kosong sebelum `<?php` dihapus di 8 file
(penyebab baris kosong di awal export CSV).
