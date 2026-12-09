# SRAMS — Student Research Archive Management System
Holy Name University · PHP 8 + **PostgreSQL 14+**

Built on the group's approved ERD. Every table in the diagram is here under the
same name; additions are marked `[ADDED]` in the schema with the reason, so each
one can be justified during the defense.

---

## Install

### Portable Windows setup

For the project-local PHP, PostgreSQL, and semantic-search runtimes, start SRAMS
from PowerShell in the project folder:

    powershell -ExecutionPolicy Bypass -File scripts/start-local.ps1

Open <http://127.0.0.1:8080/>. Stop the local services with:

    powershell -ExecutionPolicy Bypass -File scripts/stop-local.ps1

Runtime binaries, the local database, and Python packages are kept in ignored
`.runtime/` and `.venv/` folders. This setup uses PostgreSQL port `15432` because
port `5432` is reserved on this Windows machine. The semantic-search model is
downloaded on its first use. Scanned PDF pages and image uploads are OCR indexed
in the background after upload.

### PostgreSQL
1. Install PostgreSQL 14 or newer (pgAdmin comes with the Windows installer).
2. Open **SQL Shell (psql)** or pgAdmin's Query Tool and run:

       \i database/srams_postgres.sql

   Or from a terminal:

       psql -U postgres -f database/srams_postgres.sql

### PHP
3. Enable the PostgreSQL driver. In `php.ini`, uncomment both lines:

       extension=pdo_pgsql
       extension=pgsql

   Restart Apache. Confirm with `phpinfo()` that **pdo_pgsql** is listed.
4. Copy this folder to `C:\xampp\htdocs\srams`
5. Edit `config/db.php` if your PostgreSQL password is not `postgres`.
6. Open <http://localhost/srams/> and sign in:

       Email:    admin@hnu.edu.ph
       Password: Admin12345

   Change it right away from **Account settings**.

Everything after that happens through the interface. The librarian grants
Program Head, the Program Head creates faculty and grants Class Adviser, and the
Class Adviser imports students from a CSV. No further SQL by hand.

### Intelligent semantic search

Semantic search uses a local Python service running
`sentence-transformers/all-MiniLM-L6-v2`. From the project folder, create an
environment and install its dependency:

    py -3.12 -m venv .venv
    .venv\Scripts\activate
    python -m pip install -r ai_service\requirements.txt
    python ai_service\server.py

Keep that terminal running while using SRAMS. The model weights download from
Hugging Face the first time a semantic search is performed; after that, query
and research text are embedded locally. The PHP connection and model identifier
are set by `SEMANTIC_SERVICE_URL` and `SEMANTIC_MODEL_NAME` in `config/db.php`.
Existing abstracts are embedded and cached the first time they are included in
a semantic search; new or edited abstracts are refreshed on the next search.

### OCR for scanned research

Choose the PDF/DOCX path for digital manuscripts or the scanned-pages path for
scanned PDFs and JPG/PNG pages; both paths support multiple files. Image-only PDF
pages and uploaded scans are recognized with Tesseract. The worker adds an
invisible searchable text layer to scanned PDFs and converts image scans into
searchable PDFs. Extracted text is also stored in `file.ocr_text` for keyword
search. The local Windows launcher starts the OCR queue worker automatically.

For a separate XAMPP setup, install Tesseract 5 with English and Filipino language data,
install PyMuPDF into the Python environment, then keep the workerrunning:

    python -m pip install -r ocr_service/requirements.txt    php scripts/ocr_pending.php --watch
The worker marks each file `done` or `failed`; `php scripts/ocr_pending.php`processes the current queue once and exits.
Retry failed files with `php scripts/ocr_pending.php --retry-failed`.
Set `SRAMS_OCR_LANGUAGE` to a `+`-separated Tesseract language list to use other
trained data, such as `eng+fil`.

### File integrity ledger and LogCrypt

On an existing database, apply the integrity migration, then establish a
baseline for files already in the archive:

    php scripts/apply_integrity_migration.php
    php scripts/backfill_integrity.php

New uploads are SHA-256 hashed and recorded in an append-only, hash-linked
ledger. If OCR creates a searchable PDF, the ledger records both the uploaded
source hash and the derived PDF hash. File retrieval checks the ledger and the
stored bytes before serving a document. Existing files are baselined from the
bytes present when the backfill runs; this protects them from future changes but
cannot establish whether they were changed before that initial baseline.

LogCrypt chains and HMAC-seals activity-log entries. Set
`SRAMS_LOGCRYPT_KEY` to the same random secret on every application server and
keep it backed up; local development creates a private key under `.runtime/`.
The included server router and Apache rule block web access to `.runtime/`.
The Activity logs page has a **Verify log integrity** action. The local file
ledger is tamper-evident but is not replicated across independent blockchain
nodes; independent public-chain anchoring requires a selected network and its
transaction credentials.

### Email notifications and password verification

Configure an SMTP relay before relying on notifications. SRAMS uses SMTP when
`SRAMS_SMTP_HOST` is set (or `SRAMS_MAIL_TRANSPORT=smtp`); otherwise it falls
back to PHP `mail()`. Set these environment variables on the web server process
and restart it:

    SRAMS_MAIL_TRANSPORT=smtp
    SRAMS_SMTP_HOST=<institution SMTP host>
    SRAMS_SMTP_PORT=587
    SRAMS_SMTP_SECURE=tls
    SRAMS_SMTP_USERNAME=<SMTP account>
    SRAMS_SMTP_PASSWORD=<SMTP password or app password>
    SRAMS_MAIL_FROM=<approved sender address>
    SRAMS_MAIL_FROM_NAME=SRAMS

Use `SRAMS_SMTP_SECURE=ssl` with port 465 for implicit TLS, or `none` only for
a trusted local relay. SMTP username and password may both be omitted when the
relay does not require authentication. Keep credentials outside the repository.
The sender address must be permitted by the SMTP provider. The app reports when
the relay rejects a message; successful SMTP acceptance means the relay took
responsibility for delivery, but the recipient's mail provider may still delay
or reject it.

On an existing database, apply the password verification challenge table once:

    psql -U postgres -d srams_db -f database/migrations/20261107_password_change_challenge.sql

Apply the sign-in cooldown migration on existing databases:

    psql -h 127.0.0.1 -p 15432 -U postgres -d srams_db -f database/migrations/20261209_login_cooldown.sql

Five incorrect sign-in attempts start a one-minute cooldown. Each further
incorrect password after a cooldown adds one minute to the next cooldown.
Successful sign-in and administrator password resets clear the failed attempts.

To add the current college and program catalog to an existing database, apply:

    psql -h 127.0.0.1 -p 15432 -U postgres -d srams_db -f database/migrations/20261127_program_catalog.sql

The migration is safe to re-run. It keeps the old general BSBA entry labeled as
legacy so existing faculty and research records remain attached to their
original program; the three current BSBA majors are available for new records.

Apply the research-output permissions migration on existing databases.
Librarians can archive works, and program heads can restore them.

    psql -h 127.0.0.1 -p 15432 -U postgres -d srams_db -f database/migrations/20261209_archive_only_admin.sql

To enable Librarian agenda creation, updates, and archival in an existing database,
apply the agenda permission migration and sign out and back in:

    psql -U postgres -d srams_db -f database/migrations/20261107_librarian_agenda_permissions.sql

Faculty creation emails the new account's randomly generated temporary password.
Password changes email a one-time 6-digit code, valid for 10 minutes and limited
to five attempts. Role/status changes and access-request decisions also notify
the affected user.

### Scanning research QR codes

Research QR codes contain only the abstract as plain text,
rather than a vNote wrapper or web link, so scanning does not require internet
access or send the phone to a browser URL. A generic QR reader can display the
text directly; the built-in camera behavior varies by phone. Codes are generated
locally in the browser. Run `npm install` and
`npm run vendor:qr` after checkout to install and copy the local QR generator
library into `assets/`. A single standard QR code can hold up to 2,953 UTF-8
bytes; longer abstracts are reported as too
large rather than being silently truncated.

---

## What changed from the MySQL version

| MySQL | PostgreSQL |
|---|---|
| `AUTO_INCREMENT` | `GENERATED ALWAYS AS IDENTITY` |
| `ENUM('a','b')` inline | real `CREATE TYPE ... AS ENUM` types |
| table named `user` | `app_user` — `user` is a reserved word |
| `TINYINT(1)` flags | `BOOLEAN` |
| `GROUP_CONCAT(...)` | `STRING_AGG(...)` |
| `LIKE` | `ILIKE` (case-insensitive without a collation trick) |
| `FULLTEXT KEY` | generated `tsvector` column + GIN index |
| `lastInsertId()` | `INSERT ... RETURNING id` |
| `INSERT IGNORE` | `ON CONFLICT DO NOTHING` |
| `ON UPDATE CURRENT_TIMESTAMP` | a `BEFORE UPDATE` trigger |
| `DATE_FORMAT(NOW(),'%Y-%m-01')` | `date_trunc('month', NOW())` |
| `YEARWEEK(d, 3)` | `date_trunc('week', d)` |
| `NOW() - INTERVAL 7 DAY` | `NOW() - INTERVAL '7 days'` |
| `SUM(col = 'x')` | `COUNT(*) FILTER (WHERE col = 'x')` |
| `TIMESTAMP` | `TIMESTAMPTZ` — stores the time zone |
| IP stored as `VARCHAR(45)` | `INET`, validated by the database |

The PHP structure, the front end, and the ERD are unchanged.

---

## Two things PostgreSQL does better here

**Full-text search understands word stems.** The `search_vector` column is a
generated `tsvector` weighted so a title match ranks above an abstract match.
Searching *farming* finds a paper titled *"…for Seaweed Farmers"* — MySQL
FULLTEXT matches only the literal word. `database/srams_postgres.sql` has the
ranked query ready at the bottom; swap it into `api/search.php` once the archive
grows past a few hundred records.

**Semantic search uses cached model embeddings.** SRAMS uses
`all-MiniLM-L6-v2` to embed the query and research title, keywords, and abstract.
The vectors are cached in `research_embedding` as JSONB, so the feature does
not require `pgvector`. Larger deployments can add the extension and move
similarity ranking into PostgreSQL:

    CREATE EXTENSION vector;
    ALTER TABLE research_embedding ADD COLUMN vec vector(384);
    CREATE INDEX ON research_embedding USING hnsw (vec vector_cosine_ops);

    SELECT research_id FROM research_embedding ORDER BY vec <=> $1 LIMIT 10;

The local Python service handles embeddings; the PHP endpoint caches and ranks
them for the current archive.

---

## File map

    database/srams_postgres.sql   full schema + seed data + the first admin
    ai_service/server.py          local all-MiniLM-L6-v2 embedding service
    ai_service/requirements.txt   Python model dependency

    config/db.php           PDO pgsql connection, upload limits, access window
    includes/auth.php       session, effectiveRole(), can(), requirePermission(), logActivity()
    includes/helpers.php    input parsing, access rules, author and agenda syncing

    index.php               sign-in form
    login_process.php       verifies the password, builds the session
    logout.php              ends the session
    dashboard.php           one shell for all six roles
    file.php                serves a manuscript only after checking access

    api/lookups.php         programs, years, agenda, sections for dropdowns
    api/search.php          keyword search with filters (searches OCR text too)
    api/semantic_search.php model-embedding search, cached in research_embedding
    api/viewer.php          one work + whether this user may open the full text
    api/upload.php          manuscript upload, validated by real MIME type
    scripts/ocr_pending.php background queue worker for scanned manuscripts
    scripts/ocr_document.py PDF text extraction and Tesseract page OCR
    api/outputs.php         list · update · restrict · archive · restore
    api/agenda.php          research agenda create · update · archive · restore
    api/requests.php        submit · list · accept · reject view requests
    api/accounts.php        grant · revoke · create faculty · toggle · student status
    api/class_list.php      CSV import of student accounts
    api/logs.php            activity log feed
    api/stats.php           dashboard figures
    api/password.php        change own password
    api/report.php          CSV export (all · program · agenda · requests)

    assets/style.css        shared stylesheet
    assets/app.js           front end; every page fetches from /api/
    uploads/                manuscripts — .htaccess blocks direct access

---

## Walking through all six roles

    Librarian      → grant Program Head to a faculty member
    Program Head   → create a faculty account, grant Class Adviser
    Class Adviser  → upload a manuscript, upload a class list, grant Technical Adviser
    Student        → search, open a public work, request a restricted one
    Class Adviser  → accept or reject that request
    CRP            → view the dashboard and the research agenda

## How a role is decided

`app_user.user_role` holds the base role. Class Adviser and Technical Adviser
are boolean flags on the `faculty` row, which is how the ERD ties both back to
Faculty. `effectiveRole()` in `includes/auth.php` reads the flag first and falls
back to the base role.

Rights are not written into PHP. `role_permission` maps a role to permission
keys, the session caches them at login, and every endpoint calls
`requirePermission('...')`. Changing what a Program Head may do is one row in
that table, not a code edit.

---

## Class list CSV

    stud_id_no,name,email
    2022-00451,Torralba Maria,m.torralba@hnu.edu.ph
    2022-00452,Cabagnot Jose,j.cabagnot@hnu.edu.ph

The student number becomes the temporary password and `must_change_pw` is set,
so a banner asks the student to change it on first sign-in.

---

## Points worth raising in the defense

- Passwords use `password_hash()` and `password_verify()`; the login error never
  reveals whether the email or the password was wrong.
- Every query is a PDO prepared statement with `EMULATE_PREPARES` off.
- `session_regenerate_id(true)` on login blocks session fixation.
- Permissions are data in `role_permission`, not `if` statements.
- Enum types, `CHECK` constraints, and `INET` mean invalid data is rejected by
  the database, not only by the application.
- Uploads are checked with `finfo` against the file's own bytes, not the
  extension a browser claims.
- `/uploads` is denied by `.htaccess`. `file.php` is the only route in, and it
  checks the access level, adviser assignment, and approved request before
  sending a single byte. A blocked attempt is logged.
- Advisers see only their own works and their own sections.
- Approved access expires after 7 days (`ACCESS_DAYS` in `config/db.php`).
- Nothing is hard-deleted — archiving is a status change, so the audit trail
  stays whole.
- Every state change writes to `activity_log` with the actor, entity, and IP.

---

## Not built yet

**Email notifications** when a view request is decided.
