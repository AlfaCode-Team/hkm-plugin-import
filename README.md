# hkm-plugin-import

Importers for **Firebase / Firestore**, **Supabase**, **CSV** and **JSON**, writing
through the ports the kernel already has: `DocumentStorePort` and `DatabasePort`.

Solves `data.import`. No routes. Two CLI commands and one service method.

```
hkm cli import:status
hkm cli import:run firestore --to=documents --dry-run
hkm cli import:run supabase --tables=orders,customers --to=documents
hkm cli import:run supabase-auth --to=sql
hkm cli import:run csv --to=sql --file=people.csv --collection=people --id-column=id --schema=schema.json
```

It exists because of four ways an importer silently loses data. They were read out of
Appwrite's own `Sources/Firebase.php` and out of measured Firestore behaviour, and each one
has a guard in this plugin **and a test that fails when the guard is removed** (see
[Revert checks](#revert-checks)).

---

## The four failure modes

### 1. Subcollections are traversed per document

`listCollectionIds` on the database root returns the root collections. A sweep of those
finds every top-level document and not one below them, and the importer reports success.

`FirestoreSource::walk()` asks, for **every document it yields**, which collections live
under it, and recurses. Measured on the wire (real cURL, local stand-in server): one
`POST …/documents/items/i01:listCollectionIds` per document.

**The cost is real**: that is N+1 requests. A collection-group query would be cheaper, and
is not what this does; correctness first. Raise `IMPORT_TIMEOUT` and run it where the
latency to Google is low.

### 2. A document with no fields is not skipped

Appwrite does `if (!isset($row['fields'])) continue;`. A Firestore document with no
`fields` key is **one of two different things**:

| What it is | Signal | What this plugin does |
|---|---|---|
| a real document whose map is empty | has `createTime` / `updateTime` | written as `{}` |
| a path with **no document** that exists only because something is nested under it | no `createTime`, no fields, listed only with `showMissing=true` | **traversed**, counted as `missing_parents`, **not written** |

Skipping either loses the subtree beneath it. `--materialize-missing-parents` writes the
second kind as an empty document, if you want the parent to exist.

### 3. Pagination is token-only

`TokenPager` has **no page-size parameter**, so it cannot compare a page's length to
anything. Appwrite ends a listing with `count($documents) < $batchSize`, before it looks at
`nextPageToken`; a server may return a short page and still have more, and every document
after the first short page is silently never read. Here the listing ends when the server
stops handing out a token, and for no other reason. A repeated token, or more pages than
`IMPORT_MAX_PAGES`, is an error rather than a loop.

No request carries an offset, anywhere — Firestore bills a read for every skipped document,
so a page number is priced by how far you scrolled. The Supabase path is **keyset**
(`WHERE key > :after ORDER BY key LIMIT n`) and ends on an *empty* page, not a short one.

### 4. Ids are never rewritten without a collision check

Flattening `users/u1/orders/o1` and `users/u2/orders/o1` into one collection would key
both as `o1` — the second silently replacing the first. So:

- a subcollection document's id is composed from every id on its path, `u1:o1`, with `%`,
  `:` and `/` escaped inside each part — injective by construction;
- **nothing reaches a destination without being claimed in the `IdLedger` first.** A claim by
  a different origin throws; the record fails with both origins named and **nothing is
  merged**. This is checked for collection names too (`users/*/orders` → `users__orders`
  is not injective: a literal root collection of that name collides);
- a CSV row's origin is `people/A1 (row 3)`, not just its path, so two rows sharing an id
  are two records fighting for one key — found by `--dry-run` too, without touching a
  destination;
- the default `--id-policy=strict` **refuses** an id the destination cannot hold
  (`.`, `..`, `__x__`, NUL, > 1500 bytes). `rewrite` encodes it reversibly (`x-<hex>`) and
  the encoded id is still claimed in the ledger;
- the default `--on-existing=fail` treats a destination key this run did not write as a
  **collision**, not something to overwrite. `skip` and `replace` are for resuming a run and
  the operator has to say so.

---

## No schema is ever inferred

Appwrite builds a column list from the first document that mentions each field. A field that
is an integer in row 1 and a string in row 50,000 gets an integer column and row 50,000
fails — in production. `TableSchema` has no `inferFrom()`, and a test pins that it never
grows one. A schema is one of three things, and nothing else:

| Source | Where the types come from |
|---|---|
| **Firestore** | the wire format — every value names its own type (`integerValue`, `mapValue`…) |
| **Supabase** | Postgres's catalogue (`information_schema.columns`), read, not guessed |
| **CSV** | `--schema=<file>` (strict coercion per cell) **or** `--untyped` (every cell is its exact string). Neither is a default: the command refuses to run |
| **JSON** | already typed; `--schema` optional and then strict |
| **SQL destination** | `--schema=<file>`; tables are never created and columns never guessed |

A cell that does not fit its declared type fails **its row**, named — not the import.
`"007"` is not `7`, `"yes"` is not a bool, a float is not a decimal, `"tomorrow"` is not a
date.

```json
{ "tables": { "people": { "primaryKey": "id", "columns": {
    "id": "string", "name": "string",
    "age":  { "type": "int", "nullable": true },
    "meta": { "type": "json", "nullable": true } } } } }
```

Types: `string int float bool json datetime decimal`.

A Postgres column with no faithful mapping (arrays, `inet`, ranges, enums,
`timestamp without time zone` — which has no zone to convert from) is carried **raw** and
listed by `SupabaseSource::rawColumns()`. `bytea` fails its row rather than being corrupted.

---

## Passwords are preserved, never reset

Importing accounts (`firebase-auth`, `supabase-auth`) carries each foreign hash across so
that **`hkm-plugin-legacy-passwords`** (`password.legacy`) can verify it at the user's next
login and upgrade it in the same request — the only moment the plaintext exists.

Nothing here sets a "must reset" flag, mints a reset token, or blanks a hash. The accounts
table (`import_accounts`, migration shipped) has no reset-shaped column, and a test checks.

| Source | Carried as |
|---|---|
| Supabase `encrypted_password` (bcrypt) | `bcrypt` + the hash verbatim |
| Firebase `passwordHash` + `salt` | `firebase-scrypt` + hash, salt (both normalised to standard padded base64) and `mem_cost`, `rounds` |
| a hash no scheme claims, or a truncated / corrupt one | `unrecognised`, **verbatim**, counted in the report |
| an OAuth / phone-only user | no password (`NULL`), counted as `without_password` |

**Firebase's signer key and salt separator are not stored.** They are one secret for the
whole project; putting them in every row would put the key in every backup of the table.
They are validated at import and dropped. At login you rebuild the credential with them from
your own secret store:

```php
$material = new PasswordMaterial($row['password_algorithm'], $row['password_hash'],
                                 $row['password_salt'], json_decode($row['password_parameters'], true));

$credential = LegacyCredential::firebaseScrypt($material->hash,
    FirebaseParameters::fromExport(
        base64Salt:          $material->salt,
        base64SaltSeparator: $secrets['salt_separator'],   // from the Firebase console
        base64SignerKey:     $secrets['signer_key'],
        memoryCost:          $material->parameters['mem_cost'],
        rounds:              $material->parameters['rounds']));

$verdict = $legacy->verify($password, $credential);
if ($verdict->verified) { $users->replacePassword($id, $legacy->upgrade($password)); }
```

A Firebase user **with** a hash when the project's hash configuration is unusable (another
algorithm, an empty signer key) **stops the run** — the account is not imported without its
password. A project with no password users at all (Google-only) does not need the
configuration and is not blocked by it.

### `requires[]` is empty, and why

`password.legacy` *consumes* what this plugin carries but is not called by it, and the type
its `verify()` takes (`LegacyCredential`) is in its Domain layer and not in its `exposes[]`
— so `ground check` refuses any import of it from here. This plugin therefore produces
plain data whose fields are the named constructors' parameters one for one, and
`FirebaseAuthTest` rebuilds real credentials from imported material and verifies a known
password through the legacy plugin's own service. Two parity tests pin the few things
copied from it (prefix detection and the scrypt bounds) against its own detector, so drift
becomes a red test instead of a silent difference.

---

## What this does with `DocumentStorePort`'s divergences

The port's documented gotchas (ordering also filters for field existence; `!=` excludes a
missing field on Firestore; a cursor needs a total order; `increment()` on a non-numeric
field diverges) are all properties of **reading** through `find()` and of `increment()`.
This importer calls neither. It uses only `create()` (false = id taken) and, when told to,
`put()`:

- It never reads *from* a `DocumentStorePort`, so ordering-as-filter cannot silently drop
  documents from a source side. (Firestore as a *source* is read over its own REST listing
  precisely because the port can neither list subcollections nor see a parent-only path.)
- `create()`, not `put()`, is the default write, because `put()` is create-or-**replace**.
- A body containing `id` / `_id` is refused by both stores. `--reserved-fields=refuse`
  (default) reports it; `rename` moves it to `source_id`, refusing if that name is taken.
- No transactions on the port, so each document is its own unit of work and a batch is a
  grouping. A run that dies half-way leaves what it wrote; resume with `--on-existing=skip`.
- Known precision losses, stated rather than discovered: Firestore timestamps carry
  nanoseconds, PHP microseconds, MongoDB milliseconds. `bytesValue` cannot travel as bytes
  and is **refused** unless `--bytes=base64`. A `referenceValue` becomes its path string.

`DatabasePort` writes are one transaction per batch on **one** instance (the database
plugin's port is transient — a transaction only holds on the instance you keep), and a
failed statement rolls the whole batch back and stops the run.

---

## Configuration

Every variable is in `module.json` `config[]`. Credentials come **from the environment
only** — no command accepts one as an argument (visible in `ps`, kept in shell history) — and
`import:status` prints `configured` / `not configured`, never a value.

| Variable | Default | |
|---|---|---|
| `IMPORT_BATCH_SIZE` | `100` | records per write batch / page requested |
| `IMPORT_MAX_PAGES` | `1000000` | a listing past this is an error, not a loop |
| `IMPORT_LEDGER_MAX` | `5000000` | the id ledger fails loud at this size rather than exhaust memory (~100 B / record) |
| `IMPORT_JSON_MAX_BYTES` | `268435456` | array-mode JSON is decoded whole; use NDJSON beyond this |
| `IMPORT_TIMEOUT` | `30` | seconds per HTTP call |
| `IMPORT_FIRESTORE_PROJECT_ID` | — | |
| `IMPORT_FIRESTORE_DATABASE` | `(default)` | |
| `IMPORT_FIRESTORE_CREDENTIALS` | — | service-account JSON, or a path to it. **Secret** |
| `IMPORT_FIRESTORE_ACCESS_TOKEN` | — | e.g. `gcloud auth print-access-token`. **Secret**, expires in 1 h, no private key needed on the machine |
| `IMPORT_FIRESTORE_EMULATOR_HOST` | — | `host:port`; uses the emulator's fixed bearer |
| `IMPORT_FIREBASE_AUTH_BASE_URL` | `https://identitytoolkit.googleapis.com` | emulator / proxy for `firebase-auth` |
| `IMPORT_SUPABASE_DSN` | — | `pgsql:host=db.xxx.supabase.co;port=5432;dbname=postgres` |
| `IMPORT_SUPABASE_USER` / `_PASSWORD` | — | password is a **secret** |
| `IMPORT_SUPABASE_SCHEMA` | `public` | |

Supabase is read **over its Postgres connection**, not its REST API: Auth's admin API does
not return `encrypted_password` at all, and PostgREST would bring its own offset paging.

The Google token exchange is implemented here (≈60 lines of RS256) rather than reusing
`hkm-plugin-firestore`'s `AccessToken`, because that class is Infrastructure inside another
plugin, not something it exposes — it exposes `DocumentStorePort` and nothing else. The
*write* side does reuse that plugin (and `hkm-plugin-mongodb`) through the port, so any
adapter works.

### Wiring

Commands resolve ports from the **core container** (CLI has no request scope). Bind in the
project's `withPorts([...])` whichever the run needs: `DocumentStorePort`, `DatabasePort`,
`HttpClientPort`. A missing one is named in the error at the moment it is wanted.

```php
$import = $c->make(ImportContract::class);          // permission data:import (or *)
$report = $import->import(new ImportPlan(source: $src, destination: $dest,
                                         naming: new DestinationNaming()));
```

The CLI acts as an explicit `cli:operator` identity holding `data:import`: a process able to
run `hkm cli` already holds the project's `.env`.

---

## The report balances, or it says it does not

`read = written + replaced + skipped + missing_parents + failed`, asserted by the tests on
every scenario and printed on every run. A report that does not balance means the service
lost a record. It holds paths, ids and reasons — never field values or password material.

---

## Verified / NOT verified

**Verified — by running it:**

- `phpunit`: unit and integration, including against a **real MongoDB 9.0.4** (through
  `hkm-plugin-mongodb`'s real adapter), a **real PostgreSQL 18** (the PDO reader,
  `information_schema`, keyset paging, `auth.users`) and a **real SQLite** `DatabasePort`
  migrated by LetMigrate. The Mongo and Postgres suites skip with a reason when absent
  (`IMPORT_TEST_MONGODB_URI`, `IMPORT_TEST_PGSQL_DSN`).
- Both commands, executed through php-io-cli's `CLIApplication` on a real terminal IO, with
  the **real cURL `HttpClientPort`** talking over a real socket to a *local stand-in* for the
  Firestore / Identity Toolkit listing endpoints: wire log confirms per-document
  `:listCollectionIds`, `showMissing=true`, token-only paging, no offset, bearer in the
  header only.
- An imported Firebase hash verifies the user's real password — and rejects a wrong one —
  through `password.legacy`'s own service, rebuilt from the stored row plus the project's
  secrets; the signer key is in no column.

**NOT verified:**

- **No live Firebase, Firestore or Supabase project was used.** Nothing here has spoken to
  Google or to Supabase. The REST clients are verified for request *shape* only, against
  fakes and a stand-in that I wrote from the documentation. Whether Google answers those
  requests exactly as documented is unverified, in particular: that `showMissing=true` returns
  parent-only paths with no `createTime`; the exact form of document `name`s (a name that
  does not carry the expected prefix is refused, not guessed); that Firebase's `passwordHash`
  is url-safe base64 (both alphabets are accepted); `createTime` as the existence signal; and
  the Identity Toolkit `downloadAccount` / `hashConfig` response shapes.
- The service-account JWT is verified against a locally generated RSA key, never exchanged
  with Google.
- Supabase's real `auth.users` was **mimicked** in a scratch Postgres from memory of its
  column names; a real project's schema may differ (e.g. no `deleted_at` on an old one).
- MySQL and SQL Server `DatabasePort`s were not exercised: `SqlDestination` relies on
  `upsert()` with an empty update list affecting zero rows on conflict, which SQLite and
  PostgreSQL do and which a MySQL adapter may not.
- No run against a store with millions of documents; the ledger's ~100 B/record figure is
  an estimate, not a measurement.
- The Zig launcher / `hkm cli` dispatch itself was not run: commands were executed through
  `CLIApplication` directly, with the same constructor the Provider's `defer()` uses.
- `import.completed` is dispatched after the run, outside any try block — but is covered by
  reading, not by a test with a real `EventBus`.

---

## Revert checks

39 guards were each broken with a one-line edit, the full suite re-run, and the file
restored: **all 39 are caught** (the table is in `CHANGELOG.md`). Three were first found
untested — a collection-level ledger claim, the accounting for a record caught mid-abort, and
an uncapped 401 retry that only crashed — and now have tests; none turned out to be dead code.

## Tests

```
export PATH="/opt/homebrew/bin:$PATH"
vendor/bin/phpunit                                   # from the kernel checkout
IMPORT_TEST_MONGODB_URI=mongodb://127.0.0.1:27017 \
IMPORT_TEST_PGSQL_DSN='pgsql:host=127.0.0.1;dbname=scratch' IMPORT_TEST_PGSQL_USER=postgres \
  vendor/bin/phpunit                                 # + real MongoDB and PostgreSQL
ground check --strict
```

`IMPORT_TEST_PGSQL_DSN` must name a **throwaway** database: the test creates an `auth`
schema and refuses to run if `auth.users` already exists.
