# LabGuard — Catholic University of Rwanda (CUR) Library System (PHP + MySQL)

Complete full-stack web application built with **HTML, CSS (Tailwind), JavaScript, PHP (PDO), and MySQL**.

## Files Included
- `index.html` — LabGuard frontend (CUR branding, blue-tinted glass library login screen, live Statistics, Borrow & Loans, Lost Books, Catalog, Students, and Printable Notice Sheet) connected to `api.php`.
- `api.php` — PHP JSON API with session authentication, PDO prepared statements (SQL-injection safe), automatic deadline escalation, and server-side enforcement of the 2-book limit and blacklist rules.
- `config.php` — Database connection settings (`DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS`).
- `schema.sql` — MySQL database schema (`admins`, `books`, `students`, `loans`) with foreign keys and sample CUR data.

Default Librarian Password: **`admin123`** (automatically hashed with PHP `password_hash()` on first login, and changeable under **Admin Settings**).

---

## Option 1: Free Live Hosting on InfinityFree (No Credit Card, No Ads)
1. Sign up for a free account at **https://www.infinityfree.com/** and create a free hosting account with a free subdomain (e.g., `labguard-cur.infinityfreeapp.com`).
2. Open the **Control Panel → MySQL Databases** and create a new database (e.g., `epiz_xxxx_labguard`). Note your **MySQL Hostname**, **Database Name**, **Username**, and **Password**.
3. Open **phpMyAdmin** for your new database, click **Import**, and upload **`schema.sql`**.
4. Edit **`config.php`** and paste your InfinityFree MySQL Hostname, Database Name, Username, and Password.
5. Open the **Online File Manager** (or FileZilla FTP) and upload `index.html`, `api.php`, and `config.php` into the **`htdocs/`** folder.
6. Visit your subdomain — LabGuard is live with a real MySQL database!

---

## Option 2: Local Offline Backup with XAMPP (Recommended for Defense Day)
Always keep a local XAMPP copy on your laptop in case campus Wi-Fi is slow during the presentation:
1. Start **Apache** and **MySQL** in the XAMPP Control Panel.
2. Copy this folder into `C:\xampp\htdocs\labguard\`.
3. Open `http://localhost/phpmyadmin`, create a database named **`labguard_cur`**, and import **`schema.sql`**.
4. Leave `config.php` with its default XAMPP settings (`127.0.0.1`, `labguard_cur`, `root`, empty password).
5. Open **`http://localhost/labguard/`** in your browser.
