# 🛡️ DigiQA Enterprise (Q-Apps Contact Center Quality Governance)

Platform tata kelola mutu contact center terpadu untuk pemantauan KPI resmi (**Compliance Accuracy / CA ≥ 85%** & **First Contact Resolution / FCR 100%**), pemeringkatan performa agen, lembaran evaluasi sampling harian QA, distribusi tiket otomatis berbasis keadilan kuota 2-Week, manajemen tenaga kerja NAKER, dan pencadangan otomatis ke Google Drive.

> **Dokumentasi Lengkap (Word & Markdown):** Lihat direktori [doc/](file:///c:/xampp/htdocs/digiQa/doc) untuk [doc/README.md](file:///c:/xampp/htdocs/digiQa/doc/README.md), dokumen teknis [DigiQA_Dokumentasi_Teknis_Lengkap.docx](file:///c:/xampp/htdocs/digiQa/doc/DigiQA_Dokumentasi_Teknis_Lengkap.docx), dan panduan alur pengguna [DigiQA_User_Journey_Lengkap.docx](file:///c:/xampp/htdocs/digiQa/doc/DigiQA_User_Journey_Lengkap.docx).

---

## 🧭 Prinsip Arsitektur & Pemisahan Pipeline Data

DigiQA memisahkan secara ketat dua jalur data di tabel `ca_assessments` untuk menjaga integritas angka eksekutif:

```mermaid
flowchart LR
    subgraph Harian ["1. Pipeline Operasional Harian (source = CRM_RAW)"]
        CRM["Upload Tarikan iCRM 62 Kolom + iChat + Omni"] --> MATCH["Matching Engine V2 & Filter H-1"]
        MATCH --> POOL[("Pool Cadangan Mentah")]
        POOL -->|"Distribusi Harian (14/QA)"| BUCKET["Antrean Sampling QA (Target 1 & Target 2 Locked)"]
        RM["Real Monitoring (Live)"] -->|"Cross-Elimination"| BUCKET
        BR["Monitoring Bad Rating"] -->|"Cross-Elimination"| BUCKET
        BUCKET -->|"Observasi & Skor SOP"| DONE["Sampling Selesai (COMPLETED)"]
    end

    subgraph Bulanan ["2. Pipeline Dasbor Eksekutif (source != CRM_RAW)"]
        NAKER["Master NAKER (Plotting TL & Trainer)"] --> DM["Data Master & Import (/settings)"]
        QSF["Import Excel QSF 7 Kanal / Input Manual"] --> DM
        DM -->|"Data Matang Resmi"| DB[("ca_assessments + ca_assessment_scores")]
        DB --> D1["Dashboard Global"]
        DB --> D2["QA Analytics (Anev)"]
        DB --> D3["Agent Scorecards"]
        DB --> D4["Success Board"]
    end
```

1. **Data Mentah Operasional (`source = 'CRM_RAW'`)**: Dipakai eksklusif untuk pool & distribusi antrean sampling QA harian (`/auto-distribution` & `/evaluasi-sampling`). **Tidak pernah** dihitung pada Dasbor Eksekutif (Modul 1–4).
2. **Data Matang Resmi (`source != 'CRM_RAW'` & `score_ca IS NOT NULL`)**: Berasal dari unggahan berkas final QSF per kanal atau input manual evaluasi di `/settings`, yang menjadi acuan resmi Dashboard Global, Anev Ranking, Agent Scorecards, dan Portal Under-Team.

---

## ⚙️ Mekanisme Operasional Inti

### 1. Skema Pemerataan CSO 2-Week (`DEFAULT_145_2W`), Target 1 & Target 2, & Sticky Lock
- **Klasifikasi Roster Operasional NAKER (`SamplingTargetEngineService::getUnderTeamRoster`)**:
  - **Under-Team Q-Apps** *(~145–147 CSO aktif Semarang)*: **Digilive / MyIcon** (`10/hari`), **Inbound** (`3/hari`), **Digi DM / Sosmed** (`1/hari`: full `DIGI DM` pada Tgl 1–15, full `SOSMED` pada Tgl 16–Akhir), serta **Email** *(kondisional masuk antrean Under-Team, disebar hingga tuntas ≤ Tgl 15 & akhir bulan)*.
  - **Luar Under-Team (Eksternal Kondisional)**: **Back Office** dan **Outbound Call**, dipisahkan dari kuota wajib Under-Team dan hanya ditarik kondisional (maks `1/hari`) apabila file transaksi diunggah.
- **Target 1 & Target 2 (`Strict 0x Only`)**:
  - **Target 1 (Tgl 1–15)** dan **Target 2 (Tgl 16–Akhir Bulan)**: Setiap QA Evaluator wajib menyampling setiap CSO Under-Team **1x pada Target 1** dan **1x pada Target 2**.
  - Target bulanan per evaluator tersinkron otomatis menjadi `2 × jumlah Under-Team CSO` *(standar 290 untuk 145 CSO, menyesuaikan dinamis dengan roster NAKER aktif)* via `SamplingTargetEngineService::ensurePeriodTargetsSynced()` tanpa memerlukan tombol manual *Generate Snapshot*.
  - CSO yang sudah terisi slotnya pada paruh berjalan **dilarang keras** didistribusikan ulang ke QA yang sama (`Strict 0x Only`).
- **Kunci Melekat Anti-Reset (`Sticky Lock`)**:
  - Begitu tiket masuk antrean QA, `target_1_locked` / `target_2_locked` pada `sampling_target_cso` langsung terkunci.
  - Aksi *Recall* maupun pembersihan antrean standar tidak mereset nama CSO yang sudah tersampling (`0`), kecuali Supervisor membuka kunci slot non-`COMPLETED` secara eksplisit.

### 2. Multi-Source Matching, Validasi H-1, & Eliminasi Ganda
- **Matching iCRM vs iChat vs Omni**: Digilive mengutamakan kecocokan referensi transaksi/tiket iCRM (`idTiketCrm` / cross-ref), sedangkan saluran Non-Digilive mengacu pada identitas CSO terverifikasi NAKER (`NakerVerificationService::cleanCsoName`) dengan eliminasi otomatis transaksi bot/self-service (`VIA BOTIKA`, `MY ICONNET MOBILE`, `PLN MOBILE`, `SYSTEM`).
- **Strict H-1 Rule**: Hari kerja biasa (Selasa–Minggu) mewajibkan transaksi tepat H-1; khusus hari Senin diberikan toleransi akhir pekan 3 hari (Jumat–Minggu).
- **Eliminasi Silang Otomatis**: Tiket yang sudah diobservasi langsung di modul **Real Monitoring** atau ditandai pada **Monitoring Bad Rating** otomatis tereliminasi dari distribusi ulang.

### 3. Siklus Kesiapan QA, SLA 7 Hari, & `+ Kuota SPV`
- **Siklus Shift QA (`SamplingQaAttendanceService`)**: Login QA tercatat otomatis berstatus **`STANDBY` (`is_ready = false`)**. QA wajib menekan tombol **Ready (`ON_DUTY`)** untuk menerima/mengerjakan tiket, dan **End Shift** saat selesai.
- **Siklus Tiket (`SamplingWorkflowService`)**: `ASSIGNED` → `IN_PROGRESS` *(On Cek)* → `PENDING` *(Hold)* / `SKIPPED` *(Blank/Silent)* / `COMPLETED` *(Selesai + Skor CA & FCR)*.
- **Anti-Abandon SLA 7 Hari**: Tiket non-`COMPLETED` berusia `> 7 hari` otomatis dialihkan ke status `ABANDONED`.
- **`+ Kuota SPV`**: QA dapat mengajukan penambahan kuota jika tiket harian selesai; tiket ekstra SPV berlaku **1 hari (24 jam)**.

---

## 🔐 Arsitektur Autentikasi & Flow RBAC Lengkap

### 1. Mekanisme Sesi & Keamanan (`AuthController` & `AuthContext`)
1. **Token & Single Active Session**: Login (`POST /api/login`) via Laravel Sanctum menghapus seluruh token lama user (`$user->tokens()->delete()`), mencatat IP, device, timestamp login, serta menginisiasi kehadiran `STANDBY` bila role adalah QA.
2. **Validasi Sesi & Auto-Logout**: `GET /api/me` memverifikasi status aktif (`inactive`/`nonaktif`/`disabled` langsung mencabut token & mengembalikan HTTP 401). Di frontend (`AuthContext.jsx`), heartbeat dikirim setiap **60 detik** (`/api/user/heartbeat`) dan sesi otomatis logout jika idle **20 menit**.
3. **Sinkronisasi Peran dari Master NAKER (`UserController::syncFromNaker`)**:
   - `SUPERVISOR` & `KOORDINATOR_QA` → role **`supervisor`**
   - `QUALITY_ASSURANCE` → role **`quality_assurance`**
   - `TEAM_LEADER` → role **`team_leader`** *(me-resolve `team_leader_id` & `under_team_count`)*
   - `TRAINER` → role **`trainer`** *(me-resolve `trainer_id` & `under_team_count`)*
   - Operasional CSO → role **`agent`** *(injeksi opsional dengan `include_cso`)*

### 2. Matriks Hak Akses Menu, Rute, & Data per Role

| Modul / Fitur | Rute URL | `supervisor` / `admin` / `superadmin` | `quality_assurance` / `qa` | `team_leader` / `tl` | `trainer` | `agent` / `cso` |
|:---|:---|:---:|:---:|:---:|:---:|:---:|
| **Dashboard Utama (Hub)** | `/` | ✅ | ✅ | ✅ | ✅ | ✅ |
| **Dashboard Global** | `/dashboard-global` | ✅ | ✅ | ✅ *(Filter TL/All)* | ✅ *(Filter TRN/All)* | ✅ |
| **QA Analytics (Anev)** | `/anev` | ✅ | ✅ | ✅ | ✅ | ✅ |
| **Agent Scorecards** | `/rekap-agent` | ✅ | ✅ | ✅ *(Blind Audit)* | ✅ *(Blind Audit)* | ✅ *(Blind Audit)* |
| **Success Board (Tim QA)** | `/pencapaian-qa` | ✅ | ✅ | ❌ *(Diblokir Guard)* | ❌ *(Diblokir Guard)* | ❌ *(Diblokir Guard)* |
| **Rekap Tim Binaan** | `/rekap-under-team` | ✅ *(via UnderTeamRoute)* | ❌ *(Diblokir Guard)* | ✅ *(Blind Audit)* | ✅ *(Blind Audit)* | ❌ *(Diblokir Guard)* |
| **QA Policy Hub** | `/kebijakan` | ✅ | ✅ | ✅ | ✅ | ✅ |
| **Sampling Ticket** | `/evaluasi-sampling` | ✅ *(Audit Global)* | ✅ *(Antrean Pribadi)* | ❌ *(Redirect `/rekap-under-team`)* | ❌ *(Redirect `/rekap-under-team`)* | ❌ *(Redirect)* |
| **Real Monitoring** | `/real-monitoring` | ✅ *(Lihat Semua QA)* | ✅ *(Hanya Input Sendiri)* | ❌ *(Redirect `/rekap-under-team`)* | ❌ *(Redirect `/rekap-under-team`)* | ❌ *(Redirect)* |
| **Ticketing / Auto Distribution** | `/auto-distribution` | ✅ **Eksklusif** | ❌ | ❌ | ❌ | ❌ |
| **Data Master & Import** | `/settings` | ✅ **Eksklusif** | ❌ | ❌ | ❌ | ❌ |
| **Cloud Backup (Google Drive)** | `/backup-drive` | ✅ **Eksklusif + Re-Auth** | ❌ | ❌ | ❌ | ❌ |
| **User Setting & Kelola Akun** | `/kelola-akun` | ✅ **Eksklusif** | ❌ | ❌ | ❌ | ❌ |
| **Riwayat NAKER** | `/riwayat-naker` | ✅ **Eksklusif** | ❌ | ❌ | ❌ | ❌ |

### 3. Protokol Kerahasiaan Identitas QA Evaluator (**Blind Audit Rule**)
- Role **`team_leader`**, **`trainer`**, dan **`agent` / `cso`** **tidak diperbolehkan** melihat nama asli QA Evaluator.
- Seluruh respons API (`AgentRecapController::assessmentScores`, `ImportController::exportQsf`, `SamplingDistributionController::bucketTickets`) serta tampilan UI dan file ekspor PDF/Excel (`QASamplingWorksheet.jsx`) otomatis menyamarkan identitas evaluator menjadi **`QA Evaluator (Terproteksi)`** / **`Terproteksi (Blind Audit)`**.
- Hanya `supervisor`, `admin`, `superadmin`, dan QA Evaluator pemilik evaluasi terkait yang dapat melihat identitas evaluator secara terbuka.

> [!NOTE]
> **Catatan Audit Middleware Backend**: Di `backend/routes/api.php`, grup middleware `auth:sanctum` saat ini membungkus rute `/me` dan `/logout`, sementara controller seperti `BackupSettingController` (`checkSupervisorAuth` + `verifyAuth`), `RealMonitoringController` (filter ownership QA), `AgentRecapController`, dan `SamplingDistributionController` menegakkan otorisasi langsung melalui `$request->user()` dan parameter kontekstual.

---

## 📊 Matriks Parameter SOP 7 Saluran Layanan

Setiap saluran dievaluasi dengan total bobot baku **100 Poin**:

| Saluran Layanan | Jumlah Parameter | Total Bobot | Fokus Parameter Utama |
|:---|:---:|:---:|:---|
| **Digilive (iChat / MyIcon+)** | 18 | 100 Poin | Salam pembuka/penutup, ejaan & tanda baca, probing terstruktur, proses hold, etika/empati, akurasi solusi & pencatatan CRM |
| **Inbound Call** | 14 | 100 Poin | Salam pembuka/penutup, verifikasi data, intonasi & kejelasan suara, magic words, akurasi solusi & konfirmasi transaksi |
| **Email Inbound** | 15 | 100 Poin | Sapaan & struktur penulisan email, verifikasi data, ketepatan identifikasi tiket, solusi tuntas & informasi kanal layanan |
| **Social Media (DM / Socmed)** | 8 | 100 Poin | Sapa nama akun, kreativitas kalimat, menyimak kritis, empati, kelengkapan solusi & kemampuan menulis |
| **Outbound Call (OBC)** | 12 | 100 Poin | Salam, verifikasi pelanggan, kemampuan negosiasi/konfirmasi, etika komunikasi & kelengkapan informasi |
| **Email Outbound** | 15 | 100 Poin | Kepatuhan upaya telepon 3x sebelum email, tata penulisan email, validasi data, konfirmasi laporan & kesesuaian CRM |
| **Back Office (BO Escalation)** | 3 | 100 Poin | Kesesuaian analisa (40), kesesuaian pencatatan & eskalasi (40), serta penggunaan kalimat efektif (20) |

---

## 🛠️ Stack Teknologi & Struktur Direktori

- **Backend**: Laravel 11 (PHP 8.2/8.3), Eloquent ORM, Laravel Sanctum, Google API Client (`google/apiclient`), `maatwebsite/excel`, `spatie/laravel-backup`, MySQL 8, Queue Worker & Laravel Scheduler.
- **Frontend**: React 18, Vite 5, React Router DOM v6, Tailwind CSS 3, Lucide React, Recharts, SheetJS (`xlsx`), jsPDF + `html2canvas`.

```text
digiQa/
├── backend/
│   ├── app/
│   │   ├── Exports/                  # Multi-sheet workbook & per-entity export
│   │   ├── Http/Controllers/Api/     # 13 REST controllers (Auth, Dashboard, Sampling, Import, Backup, dll.)
│   │   ├── Jobs/                     # ProcessSystemBackup (Google Drive archive)
│   │   ├── Models/                   # 42 Eloquent models
│   │   └── Services/
│   │       ├── Sampling/             # Engine Distribusi, Target 2W, Attendance, NAKER Verification, Workflow
│   │       ├── GoogleDriveConfigService.php
│   │       ├── NakerImportService.php
│   │       ├── NotificationService.php
│   │       └── QsfImportService.php
│   ├── database/
│   │   ├── migrations/               # 44 skema migrasi database
│   │   └── seeders/                  # DatabaseSeeder (root supervisor), QappsMasterSeeder, MonthlyTrendSeeder
│   └── routes/
│       ├── api.php                   # Katalog REST API & SSE stream
│       └── console.php               # Custom Artisan commands & production cron schedule
├── frontend/
│   └── src/
│       ├── components/               # Layout, Sidebar, MobileNav, Navbar, ProfileModal, Common
│       ├── context/                  # AuthContext, DialogContext, SyncContext
│       ├── pages/                    # 18 komponen halaman modul
│       ├── services/api.js           # Dynamic base URL resolution & Axios client
│       └── utils/                    # cookie, formatters, qsfTemplateGenerator, ticketValidation
├── doc/                              # Dokumentasi terpusat (README sinkron & DOCX teknis lengkap)
├── docker-compose.yml                # Kontainerisasi: frontend (Nginx), backend, queue, scheduler, db, redis
└── run_digiqa.bat / stop_digiqa.bat  # Launcher lokal Windows 1-klik
```

---

## ⚡ Panduan Instalasi & Menjalankan

### Prasyarat Minimum
- **PHP** ≥ 8.2 (`pdo_mysql`, `mbstring`, `fileinfo`, `zip`, `curl`, `gd`) & **Composer**
- **Node.js** ≥ 18 & **NPM**
- **MySQL / MariaDB** (Port `3306`)

### 1. Mode Lokal Windows (1-Klik)
```cmd
run_digiqa.bat
```
Menjalankan backend Laravel di `http://127.0.0.1:8000` dan frontend Vite di `http://127.0.0.1:5173`. Gunakan `stop_digiqa.bat` untuk menghentikan seluruh layanan.

### 2. Instalasi Manual
```bash
# Backend
cd backend
composer install
cp .env.example .env
php artisan key:generate
# Sesuaikan DB_DATABASE=qa_db, DB_USERNAME, DB_PASSWORD pada backend/.env
php artisan migrate --seed
php artisan serve --port=8000

# Frontend (terminal terpisah)
cd frontend
npm install
npm run dev
```

### 3. Deployment Docker (`docker-compose.yml`)
```bash
docker-compose up -d --build
docker-compose exec backend php artisan migrate --seed
```
Layanan yang dijalankan otomatis: `frontend` *(port `${APP_PORT:-8080}`)*, `backend` *(PHP-FPM)*, `queue` *(`queue:work`)*, `scheduler` *(`schedule:work`)*, `db` *(MySQL)*, dan `redis`.

### 4. Akun Awal Sistem (`DatabaseSeeder`)
- **Username**: `supervisor` | **Email**: `supervisor@digiqa.id` | **Password**: `password` | **Role**: `supervisor`
- Akun QA, Team Leader, Trainer, dan CSO berikutnya dibuat otomatis via **User Setting → Injeksi dari Master NAKER** (`/kelola-akun`) atau tambah manual.

### 5. Perintah Artisan & Jadwal Otomatis (`routes/console.php`)
- `sampling:check-daily-import` *(06:30 WIB)* — Pengingat Supervisor bila tarikan CRM hari berjalan belum diunggah.
- `sampling:distribute-daily` *(06:45 WIB)* — Pre-distribusi otomatis untuk QA berstatus `ON_DUTY`.
- `backup:system {period}` *(01:00 / Senin 02:00 / Tgl 1 03:00 WIB)* & `backup:clean` *(04:00 WIB)* — Pencadangan terkompresi ke Google Drive.
- `qapps:sync-fcr`, `sampling:generate-target {period}`, `sampling:distribute {period}`, `sampling:repair-digilive-icrm` — Utilitas sinkronisasi manual CLI.

---

## 📚 Daftar Dokumen di Repositori

| Dokumen | Lokasi | Keterangan |
|:---|:---|:---|
| **Dokumentasi Teknis Lengkap (.docx)** | [DigiQA_Dokumentasi_Teknis_Lengkap.docx](file:///c:/xampp/htdocs/digiQa/doc/DigiQA_Dokumentasi_Teknis_Lengkap.docx) | Panduan teknis menyeluruh dari arsitektur, alur bisnis, data separation, hingga flow RBAC & Blind Audit |
| **User Journey Lengkap (.docx)** | [DigiQA_User_Journey_Lengkap.docx](file:///c:/xampp/htdocs/digiQa/doc/DigiQA_User_Journey_Lengkap.docx) | Peta perjalanan pengguna per peran RBAC, touchpoint antarmuka, & penanganan edge cases |
| **README Terpusat (`doc/`)** | [doc/README.md](file:///c:/xampp/htdocs/digiQa/doc/README.md) | Versi Markdown ringkas di dalam folder dokumentasi |
| **FRD & Kamus Data** | [FRD.md](file:///c:/xampp/htdocs/digiQa/FRD.md) | Spesifikasi kebutuhan fungsional & rancangan ERD awal |
| **Manual Book Operasional** | [FLOWAPPS_MANUAL_BOOK_PANDUAN_OPERASIONAL.md](file:///c:/xampp/htdocs/digiQa/FLOWAPPS_MANUAL_BOOK_PANDUAN_OPERASIONAL.md) | Panduan prosedural operasional harian & bulanan |
| **Panduan Google Drive & Docker** | [PANDUAN_KONEKSI_GOOGLE_DRIVE_BACKUP.md](file:///c:/xampp/htdocs/digiQa/PANDUAN_KONEKSI_GOOGLE_DRIVE_BACKUP.md) • [DOCKER_DEPLOYMENT_GUIDE.md](file:///c:/xampp/htdocs/digiQa/DOCKER_DEPLOYMENT_GUIDE.md) | Setup OAuth2/Service Account Google Drive & deployment container |
