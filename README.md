# DeadDrop

## Overview & Tech Stack

DeadDrop shares burn-after-reading notes and optional one-time attachments. Send an **Inbox Drop** to a registered user or give someone a **Link Drop** URL. The app uses procedural PHP 8.x with `mysqli`, MariaDB, vanilla JavaScript, and custom CSS. All frontend assets are local, with no frameworks or CDNs.

## Core Features

- **Accounts and lockout.** Register with a username and email, then sign in with either. Five counted failures lock the account for ten minutes after the last counted failure. Successful sign-in clears the failure count.
- **Two delivery modes.** A Link Drop shows a share URL once after creation, with Copy Link and Email Link controls. The URL works without an account. An Inbox Drop goes to the selected recipient's inbox and opens under that account.
- **Preview, then burn.** Opening a drop shows its metadata. Selecting **Reveal & Burn Drop** consumes its single view and clears the stored note body in a transaction. Available expiration options are 15 minutes, 1 hour, 24 hours, 7 days, and Never.
- **Attachments.** Upload one TXT, PDF, PNG, JPG, or JPEG file up to **2 MB** (2,097,152 bytes). A successful reveal can issue a session-bound, single-attempt download grant.
- **Revocation and receipts.** Senders can revoke active drops from the dashboard. While visible, the dashboard polls every five seconds through a read-only endpoint. It shows live burn receipts and the latest 15 relevant activity events, including creation, redemption, downloads, and revocation.
- **Appearance.** Light mode is the default. The Light/Dark toggle saves the preference in a cookie.

## Database Schema

`schema.sql` creates `deaddrop_db` with four InnoDB tables using `utf8mb4`.

| Table | Contents and relationships |
| --- | --- |
| `users` | Unique usernames and emails, password hashes, and login failure counters. |
| `notes` | Sender, optional recipient, SHA-256 token hash, title, body, expiration, view count, and burn state. Both user references link to `users`. |
| `attachments` | Original and stored filename, MIME type, and size for a file linked to a note. |
| `access_logs` | Events linked to a note, with a timestamp, details, IP address, and optional actor linked to `users`. |

Deleting a user cascades to their sent and received notes. Deleting a note cascades to its attachment metadata and audit rows. These database cascades affect rows. Physical files are handled by the application.

## Local Setup (XAMPP)

1. Start **Apache** and **MySQL** in the XAMPP Control Panel. The database server used here is MariaDB. PHP needs `mysqli`, `mbstring`, and Fileinfo. Apache must allow the project's `.htaccess` rules and have `mod_rewrite` enabled.
2. Clone the repository from PowerShell.

   ```powershell
   Set-Location C:\xampp\htdocs
   git clone https://github.com/Tufan-Kafle/deaddr0p.git WEB_PROJECT
   Set-Location .\WEB_PROJECT
   ```

3. Create `C:\xampp\deaddrop_private` and copy `db_config.example.php` to **`C:\xampp\deaddrop_private\db_config.php`**, outside `htdocs`. Set `host` to `localhost`, `db` to `deaddrop_db`, and set `user` and `pass` to a dedicated application account name and a strong password. Use a new account such as `deaddrop_app`. Keep real credentials in the private file, outside Git. `app_base_url` defaults to `http://localhost/WEB_PROJECT`.
4. Run the CLI setup from the repository folder. If your local MariaDB root account has a password, set `DEADDROP_SETUP_PASSWORD` in the PowerShell session before running the command.

   ```powershell
   & C:\xampp\php\php.exe .\setup_db.php
   ```

   Setup imports `schema.sql`, creates the dedicated account if needed, grants it `SELECT`, `INSERT`, `UPDATE`, and `DELETE` on `deaddrop_db`, and installs the upload directory guard. The web app connects as the dedicated account. Use a fresh database for this setup. The `CREATE TABLE IF NOT EXISTS` statements leave existing table definitions in place.

5. Give Apache write access to the upload and private session directories. The app creates `C:\xampp\deaddrop_private\sessions` on startup if it is missing. Restrict access to the session folder with Windows permissions. To change its location, set `session_save_path` in the private config to a writable directory outside the webroot. `session_cookie_path` defaults to `/WEB_PROJECT/` and should match the app's URL path.
6. Open [http://localhost/WEB_PROJECT/](http://localhost/WEB_PROJECT/) and register an account.

## File Map

| File | Responsibility |
| --- | --- |
| `README.md` | Explains the app, setup, controls, and manual tests. |
| `.gitignore` | Keeps uploaded files and local artifacts out of Git while retaining the upload guard. |
| `.htaccess` | Blocks sensitive paths, suppresses browser PHP errors, and sets Apache PHP upload and request limits. |
| `uploads/.htaccess` | Denies direct HTTP access to stored uploads. |
| `schema.sql` | Defines the database, tables, and foreign keys. |
| `setup_db.php` | Imports the schema and provisions the app account and upload guard from the CLI. |
| `db_config.example.php` | Lists the keys for the private configuration using placeholder credentials. |
| `config.php` | Loads private settings, initializes isolated sessions, and provides the connection, CSRF, and escaping helpers. |
| `index.php` | Redirects visitors to sign-in or the dashboard according to their session. |
| `register.php` | Validates registration and stores password hashes. |
| `login.php` | Verifies credentials, enforces lockout, and rotates the session and CSRF token. |
| `logout.php` | Handles CSRF-protected sign-out without a database connection. |
| `dashboard.php` | Creates drops and one-time share notices, sweeps expired drops on GET, and renders the dashboard. |
| `dashboard_data.php` | Queries sent drops, received drops, and recent activity for the signed-in user. |
| `attachment_helpers.php` | Validates uploads and paths, retries filesystem cleanup, and writes audit events. |
| `view.php` | Authorizes previews and handles atomic reveal, burn, and download-grant creation. |
| `download.php` | Consumes one session-bound grant, streams the attachment, and attempts file deletion. |
| `api_revoke.php` | Handles sender-only revocation and attachment cleanup after commit. |
| `api_status.php` | Serves authenticated, read-only dashboard metadata for polling. |
| `script.js` | Handles theme persistence, copying links, AJAX revocation, and live dashboard updates. |
| `style.css` | Styles the responsive layout, both themes, and burn receipts. |

## Security Controls

- Prepared `mysqli` statements bind request values. Registration uses `password_hash()` and login uses `password_verify()`. Both validate the bcrypt ceiling of 72 bytes.
- State-changing form submissions and AJAX revocation check CSRF tokens. Successful login rotates the session ID and token. The isolated `DEADDROP_SESSID` cookie uses an app-scoped path, `HttpOnly`, and `SameSite=Lax`, with `Secure` when PHP detects HTTPS.
- Link Drops look up a SHA-256 token hash. Inbox queries check the authenticated recipient, and revocation checks the sender. `SELECT ... FOR UPDATE` arbitrates between burn and revoke so only one can win.
- Upload checks use `finfo_file()` to match the extension against the detected MIME type. Downloads and cleanup validate stored filenames and confirm containment with `realpath()`. `uploads/.htaccess` blocks direct reads. The root `.htaccess` blocks `.git`, `schema.sql`, `.gitignore`, and `db_config.example.php`, and sets a 3 MB PHP file limit and 4 MB request limit. The application still enforces its 2 MB attachment cap.
- PHP escapes dynamic HTML with `e()`. JavaScript creates elements and inserts text with `textContent`. The viewer uses `no-store` and `Referrer-Policy: no-referrer`. Polling releases the session lock with `session_write_close()` before querying and returns metadata without note bodies, token hashes, raw tokens, audit IP addresses, or stored filenames.

## Manual Testing

1. **Link Drop.** Create a drop with the recipient blank. Copy the URL from the Share Box and open it in a signed-out session. The preview shows metadata. Reveal it, then open the same URL again and confirm it is unavailable. Refresh the sender dashboard to confirm the Share Box is gone.
2. **Inbox Drop.** Use two accounts in separate browser sessions. Send to the second username and open the preview from their inbox. Before revealing it, try the same inbox URL as the sender and confirm it is unavailable. Then reveal it as the recipient.
3. **Attachment.** Attach a small valid file, reveal the drop, and download it within four minutes. Repeat the same download request and expect HTTP `410`.
4. **Revocation.** Revoke an active sent drop. Its card should show `revoked`, Recent Activity should show `REVOKED`, and the recipient should see the unavailable page.
5. **Live burn receipt.** Keep the sender's dashboard visible and reveal another drop from the recipient's browser. Look for the burn highlight, timestamp, and `REDEEMED` event on the next poll.

## Known Limitations & Production Hardening Notes

- **Storage and cleanup.** Note bodies and attachment bytes are plaintext. Burn clears `notes.content` at commit. An attachment can remain available through a four-minute, session-bound grant that is consumed on its first accepted download attempt. After streaming, the app attempts to unlink the file. Unclaimed files become eligible for request-triggered cleanup five minutes after burn. Dashboard GET requests retry deletion of eligible files. Physical deletion depends on a successful filesystem `unlink()`. Backups and prior downloads can retain copies.
- **Orphan files.** If an upload has moved and a database failure leaves the commit or rollback outcome uncertain, a file can remain without a committed metadata row. The database-driven sweep cannot find that file.
- **Logs and transport.** Query-string links such as `view.php?token=...` can appear in default Apache access logs. In production, log the URL path with `%U` and omit the query string. Restrict log access. Public deployment requires HTTPS and an HTTPS `app_base_url`. When PHP detects HTTPS, the session cookie gains `Secure` automatically.
- **Time zones.** PHP and MariaDB keep their configured time zones. UTC standardization is deferred until existing local `DATETIME` rows can be migrated.
- **Account enumeration.** Account-specific lockout timing messages make retry feedback clearer and can reveal that an account exists.
