# 🛡️ DigiQA Enterprise — Ringkasan Teknis & Arsitektur (`doc/`)

> Dokumen ini merupakan salinan tersinkronisasi dari [README.md](file:///c:/xampp/htdocs/digiQa/README.md) pada root proyek dan menjadi sumber ringkas bersama dokumen Word resmi: **[DigiQA_Dokumentasi_Teknis_Lengkap.docx](file:///c:/xampp/htdocs/digiQa/doc/DigiQA_Dokumentasi_Teknis_Lengkap.docx)** serta **[DigiQA_User_Journey_Lengkap.docx](file:///c:/xampp/htdocs/digiQa/doc/DigiQA_User_Journey_Lengkap.docx)**.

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
2. **Data Matang Resmi (`source != 'CRM_RAW'` & `score_ca IS NOT NULL`)**: Berasal dari unggahan berkas final QSF per kanal atau input manual evaluasi di `/settings`, menjadi acuan resmi Dashboard Global, Anev Ranking, Agent Scorecards, dan Portal Under-Team.

---

## ⚙️ Mekanisme Operasional Inti

1. **Skema Pemerataan CSO 2-Week (`DEFAULT_145_2W`), Target 1 & Target 2, & Sticky Lock**:
   - **Under-Team Q-Apps** *(~145–147 CSO aktif Semarang)*: **Digilive / MyIcon** (`10/hari`), **Inbound** (`3/hari`), **Digi DM / Sosmed** (`1/hari`: `DIGI DM` pada Tgl 1–15, `SOSMED` pada Tgl 16–Akhir), serta **Email** *(kondisional masuk antrean Under-Team, tuntas ≤ Tgl 15 & akhir bulan)*.
   - **Luar Under-Team (Eksternal Kondisional)**: **Back Office** & **Outbound Call** di luar kuota wajib Under-Team (kondisional maks `1/hari` jika diunggah).
   - **Target 1 (`Tgl 1–15`) & Target 2 (`Tgl 16–Akhir`)**: Strict `0x Only` (1x/CSO/QA per paruh). Target evaluator disinkronkan otomatis (`2 × Under-Team CSO`) via `SamplingTargetEngineService::ensurePeriodTargetsSynced()` tanpa tombol *Generate Snapshot* ataupun *Distribusi Penuh*.
   - **Sticky Lock Melekat Anti-Reset**: `target_1_locked` / `target_2_locked` terkunci segera setelah tiket dibagi dan tetap melekat saat Recall/reset default kecuali dibuka secara eksplisit oleh Supervisor.
2. **Multi-Source Matching, Strict H-1, & Cross-Elimination**:
   - Digilive mencocokkan referensi transaksi iCRM; Non-Digilive mengacu pada CSO NAKER (`NakerVerificationService::cleanCsoName`) sambil memfilter transaksi bot/self-service.
   - Strict H-1 untuk hari kerja biasa; khusus hari Senin toleransi Jumat–Minggu.
   - Eliminasi silang otomatis dari **Real Monitoring** & **Monitoring Bad Rating**.
3. **Shift QA, Workflow Tiket, SLA 7 Hari, & `+ Kuota SPV`**:
   - QA login berstatus **`STANDBY`** hingga klik **Ready (`ON_DUTY`)** (`SamplingQaAttendanceService`).
   - Status tiket: `ASSIGNED` → `IN_PROGRESS` → `PENDING` / `SKIPPED` / `COMPLETED`; usia `> 7 hari` non-`COMPLETED` otomatis `ABANDONED`.
   - Tiket ekstra dari `+ Kuota SPV` memiliki masa aktif 24 jam.

---

## 🔐 Ringkasan Arsitektur RBAC & Blind Audit

| Role (`users.role`) | Sumber Mapping NAKER | Modul Khusus & Kontrol | Pembatasan & Blind Audit |
|:---|:---|:---|:---|
| `supervisor` / `admin` / `superadmin` | `SUPERVISOR`, `KOORDINATOR_QA` | Akses penuh semua modul termasuk Ticketing (`/auto-distribution`), Data Master (`/settings`), Cloud Backup (`/backup-drive` + verifikasi password), User Setting (`/kelola-akun`), Riwayat NAKER, Unlock Slot, Recall, & Reset | Melihat identitas QA Evaluator secara terbuka |
| `quality_assurance` / `qa` | `QUALITY_ASSURANCE` | Hub, Dashboard 1–3, Success Board (`/pencapaian-qa`), Policy Hub (`/kebijakan`), Sampling Ticket (`/evaluasi-sampling`), Real Monitoring (`/real-monitoring` khusus input sendiri) | Diblokir dari menu SPV (`SupervisorRoute`) |
| `team_leader` / `tl` | `TEAM_LEADER` | Hub, Dashboard 1–3, Rekap Tim Binaan (`/rekap-under-team`), Policy Hub (`/kebijakan`) | Diblokir dari Sampling, Real Monitoring, Success Board, & menu SPV • **Terkena Blind Audit (`QA Evaluator (Terproteksi)`)** |
| `trainer` | `TRAINER` | Hub, Dashboard 1–3, Rekap Kelas Bimbingan (`/rekap-under-team`), Policy Hub (`/kebijakan`) | Diblokir dari Sampling, Real Monitoring, Success Board, & menu SPV • **Terkena Blind Audit (`QA Evaluator (Terproteksi)`)** |
| `agent` / `cso` | Operasional CSO (`include_cso`) | Hub, Dashboard 1–3, Policy Hub (`/kebijakan`) | Diblokir dari Under-Team, Sampling, Real Monitoring, Success Board, & menu SPV • **Terkena Blind Audit (`QA Evaluator (Terproteksi)`)** |

---

## 🛠️ Ringkasan Deployment & CLI
- **Lokal Windows**: `run_digiqa.bat` / `stop_digiqa.bat` (Backend port `8000`, Frontend port `5173`).
- **Docker Compose**: `docker-compose up -d --build` (menjalankan `frontend`, `backend`, `queue`, `scheduler`, `db`, `redis`).
- **Scheduler Cron (`routes/console.php`)**: `01:00`/`02:00`/`03:00` backup Drive, `04:00` retensi backup, `06:30` cek import harian, `06:45` auto-distribusi QA Ready.
