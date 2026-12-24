# MyQuery

A tiny self-hosted SQL client for MySQL, made for shared hostings: upload a folder,
set a password, and run queries without going through the hosting panel and phpMyAdmin.

- **Left panel**: connections, databases, tables (with their columns), views,
  procedures, functions, triggers and events. With a filter.
- **Right panel**: query tabs, each with its own connection and database. Several
  statements per run, `DELIMITER` included, one result per statement.
- **REST API** with tokens, so other applications and AI agents can run SQL too.

> MyQuery runs whatever you write against the real database. There is no undo.

## Requirements

- A web server with **PHP 8.0+** and the `pdo_mysql` extension.
- The `zip` extension and outgoing HTTPS access, only for the **Update** button.
- Write permission for the web server user on the application folder (to store
  the password, the connections and the tokens).
- A modern browser. No build step: the front end is plain ES modules with
  [Preact](https://preactjs.com/) bundled in `preact.js`.

## Installation

Copy the folder to your hosting (FTP is fine), or:

```bash
git clone https://github.com/AlbinSoft/myquery.git
```

Open it in the browser. **The first password you enter becomes the master
password** (8 characters minimum), so do this right after uploading it.
Then add a connection with the **Connections** button (on a shared hosting the
host is usually `localhost`). The same button lets you edit, duplicate and
delete the ones you already have.

## Using it

| Action | How |
|---|---|
| Run | **Ctrl+Enter** runs the selection, or the whole editor if nothing is selected |
| See the rows of a table or view | Click it in the tree (`SELECT * ... LIMIT 100`) |
| See a definition | Click a procedure, function, trigger or event, or the `</>` icon of a table or view |
| Insert a name in the editor | **Ctrl+click** a table or any object; plain click on a column |
| Columns of a table | The arrow on its left |
| New tab on a database | The tab icon that appears when hovering the database |
| Rename / close a tab | Double click / middle click or the `x` |
| Full value of a cell | Double click it (JSON is shown indented) |
| Sort a result | Click the column header (ascending, descending, off) |
| Export | **CSV** / **JSON** on each result: the statement runs again without row limit |
| Run a file | **Import** button, or drop the `.sql` / `.sql.gz` file anywhere on the page |
| History | **History** button: the last 300 queries, stored in the browser |

Clicking a tree object reuses the current tab if it is empty or was filled by
another click; if you wrote something in it, a new tab is opened instead.

Each result set is cut at the **Limit** of the toolbar (1000 by default) so a
`SELECT *` on a huge table does not take down the browser nor the PHP memory.
The export has no limit.

Routines open as a script ready to edit and run again:

```sql
-- DROP PROCEDURE IF EXISTS `my_proc`;

DELIMITER $$
CREATE DEFINER=... PROCEDURE `my_proc`() ... $$
DELIMITER ;
```

Uncomment the `DROP` to replace it.

### Importing a file

The equivalent of `mysql < backup.sql`. The browser sends the file in pieces of
about 1 MB and each request works for some 10 seconds, so the size of the file
does not matter: neither `upload_max_filesize` nor the time limit of the hosting
applies to the whole. Keep the page open until it finishes.

It stops at the first error and shows its line, or goes on if you tick
**Continue after errors**.

Each request is a new MySQL connection. The current database, `SET` variables,
`@variables`, `LAST_INSERT_ID()` and the delimiter are carried from one to the next,
with these limits for files that need more than one request:

- A transaction is committed at the end of each request and opened again in the next
  one, so an error only undoes the last part.
- Temporary tables and `LOCK TABLES` end with each request.
- A single statement has to fit in the upload limits of the server (compressed) and
  in `max_allowed_packet`.

## REST API

`restapi.php` gives the same power over HTTP with JSON. The full specification
is in [`openapi.yaml`](openapi.yaml) (OpenAPI 3.1), which any AI agent can read.

| Method and path | What it does |
|---|---|
| `GET  /v1` | Version, token in use and endpoint list |
| `GET  /v1/connections` | Connections this token can use (no passwords) |
| `GET  /v1/connections/{conn}/databases` | Databases |
| `GET  /v1/connections/{conn}/databases/{db}/objects` | Tables, views, routines, triggers, events |
| `GET  /v1/connections/{conn}/databases/{db}/tables/{table}/columns` | Columns |
| `GET  /v1/definition?conn=&db=&type=&name=` | `SHOW CREATE` of an object |
| `POST /v1/query` | Runs SQL: `{conn, db?, sql | sql_base64, limit?}` |

With the bundled `.htaccess` the base URL is `https://your-host/myquery/restapi`;
without URL rewriting use `https://your-host/myquery/restapi.php`.

```bash
curl -X POST -H "Authorization: Bearer $TOKEN" \
  -d '{"conn":"c6b2047972e6fd5.21762152","db":"shop","sql":"SELECT COUNT(*) FROM orders"}' \
  https://your-host/myquery/restapi/v1/query
```

### Tokens

Created in the web interface (**API tokens**) or from the command line, as the
user that owns the folder:

```bash
php restapi.php token:create claude read                  # every connection
php restapi.php token:create deployer write c1.23,c4.56   # only these connections
php restapi.php token:list
php restapi.php token:delete claude
php restapi.php conn:list                                 # connection ids
```

The token is shown once; only its hash is stored.

- A **read** token runs only `SELECT`, `SHOW`, `DESCRIBE`, `EXPLAIN`, `WITH`,
  `TABLE`, `VALUES`, `USE` and `HELP`. Everything is checked before running
  anything, and it runs inside a `READ ONLY` transaction, so MySQL itself
  rejects any write that might slip through (`WITH ... UPDATE`, functions with
  side effects...).
- A **write** token runs any SQL.
- A token limited to some connections does not see the others. If a connection
  is deleted it is removed from the tokens; a token left with no connection
  cannot use any.
- Every query is recorded in `restapi.log`: date, token, IP, connection, SQL and result.

## Security

MyQuery gives full access to everything its connections can reach. Treat it as
an admin tool:

- Do not leave it in a guessable path. Better behind HTTP authentication, an IP
  allowlist or a VPN, and always over HTTPS.
- Access requires the master password. After 5 failed attempts the login is
  locked for 30 seconds.
- The session has its own cookie, limited to the MyQuery folder: other PHP
  apps on the same domain do not share it.
- Connection passwords never go back to the browser. When editing a
  connection, leave the password empty to keep the saved one.
- Data files (`connections.data.php`, `auth_config.php`, `restapi_tokens.php`)
  start with `<?php exit; ?>`: requested by URL they return nothing.
- The included `.htaccess` (Apache) disables directory listing and blocks
  `.json`, `.md`, `.log`, `.sh` and `.bat` files. On other web servers, set up
  the same rules.
- SQL travels base64-encoded between the browser and `api.php`, so web
  application firewalls do not block it. This is not encryption.

## Updating

- The **Update** button in the header: downloads the latest `main` from GitHub,
  copies it over the installation and reloads the page.
- `./update.sh` (Linux/macOS) or `update.bat` (Windows) from the folder.
- `git pull`, if you installed it with `git clone`.

Local data files are not in the repository and are never overwritten.

## Files

| File | Purpose |
|---|---|
| `index.html` | Page shell |
| `app.js` | The whole single-page app |
| `style.css` | Styles (dark theme) |
| `api.php` | JSON back end of the app: auth, connections, tree, queries, export, tokens |
| `restapi.php` | REST API and its command line |
| `lib.php` | Functions shared by `api.php` and `restapi.php` (SQL splitter included) |
| `openapi.yaml` | REST API specification |
| `preact.js` | Preact + signals + HTM, standalone bundle |
| `update.sh`, `update.bat` | Update scripts |
