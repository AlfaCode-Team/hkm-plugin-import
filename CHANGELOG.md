# Changelog

## [0.3.0] — 2026-12-09
### Added

- **`FirestoreInspectionContract` — look at a Firestore database without being
  able to copy it.** `configured()`, `describe()`, `collections()`,
  `documents()` and `countDocuments()`, published alongside `ImportContract`
  and deliberately separate from it.

  The separation is the point. Every method on `ImportContract` ends in a write,
  so a module given it in order to SHOW an operator what is in the old system
  can also move the old system. This contract has no destination anywhere in its
  signatures, so a caller holding it can read and report and nothing else.

  It is still privileged: it returns real records out of a real database using
  the application's credential, so it requires the same `data:import` permission
  an import does, checked before a request leaves. Read-only bounds the damage;
  it is not a reason to skip the gate.

  Two behaviours worth knowing:

  - A document that exists only as a PARENT path is returned with
    `exists: false` rather than hidden — its subtree is real, and a review that
    dropped it would under-report everything beneath it.
  - A value this build cannot decode is returned with a `problem` rather than
    throwing away the document. That document is precisely the one somebody
    needs to see before deciding.

  `countDocuments()` is BOUNDED and says so: Firestore has no cheap count on
  this REST surface, so it stops at a ceiling and reports `truncated`. A number
  that silently meant "at least this many" would be read as a total and put in
  a report.

- `DocumentDecoder`, an application port, so the application layer can decode a
  document without importing the wire format that produced it.
  `FirestoreValueDecoder` implements it.

### Changed

- The Firestore reader and its credential are now built in one place
  (`FirestoreFactory`) rather than inline in `ImportAssembler`. There are two
  callers now, and a credential decided in two places drifts — the symptom
  being an import that authenticates and an inspection that does not, against
  the same project, with no error that says so.

### Fixed

- A `boolean` column declared with an INTEGER default (`->default(0)`) no longer
  fails the migration on PostgreSQL:

      ERROR: column "..." is of type boolean but default expression is of
             type integer

  MySQL stores a boolean as `TINYINT(1)` and SQLite has no column types at all,
  so both accept `0` and the defect is invisible until the first PostgreSQL
  install — at which point the whole migration batch stops. The defaults are now
  `false`/`true`.

## [0.2.0] - 2026-11-11

### Changed

- **Requires kernel `^1.21.0`.** This plugin uses `DocumentStorePort`, which ships in kernel
  1.21.0 and exists in no earlier release. The previous floor let a resolver
  install it onto a kernel where that symbol is absent, which is a fatal at
  autoload rather than a missing feature — the plugin would not degrade, it
  would stop the application from booting.
- No behaviour changes. This release exists to make the declared floor match
  what the code actually needs.

## [0.1.0] - unreleased

First version. Nothing here has been run against a live Firebase, Firestore or Supabase
project; see "Verified / NOT verified" in the README.

### Added

- `data.import` (kernel `^1.20.0`; no `requires[]`, no routes).
- Sources: `firestore`, `firebase-auth`, `supabase`, `supabase-auth`, `csv`, `json`
  (array and NDJSON). Destinations: `DocumentStorePort` and `DatabasePort`.
- `ImportContract` (`import()`, `importAccounts()`), gated by the `data:import` permission,
  checked before anything is read; `import.completed` integration event after a real run.
- CLI: `import:run <source> --to=documents|sql`, `import:status`. Dry run, `--json`,
  `--on-existing=fail|skip|replace`, `--id-policy=strict|rewrite`,
  `--reserved-fields=refuse|rename`, `--max-failures`.
- `import_accounts` staging table (LetMigrate migration with a `down()`), keyed by
  `(source, source_id)`.
- English and French operator copy (`resources/lang/{en,fr}/cli.php`).

### The four failure modes (each guarded, each with a test that fails without the guard)

1. Subcollections are traversed per document (`FirestoreSource::walk`).
2. Field-less documents are never skipped: a real empty document is written as `{}`, a
   parent-only path is traversed and reported as `missing_parents` but not written.
3. Pagination ends only on the server's `nextPageToken` (`TokenPager` has no page-size
   parameter); Supabase is keyset and ends on an empty page. No offset anywhere.
4. No id is rewritten without a collision check: injective composite ids for flattened
   subcollections, an `IdLedger` claimed before every write (collection names and ids),
   per-source-record origins so duplicate CSV ids collide even in a dry run, `create()` not
   `put()` by default.

### Design constraints

- No schema inference: `TableSchema` has no `inferFrom()`; a schema is read from Postgres's
  catalogue, declared, or the values are carried untyped. A CSV refuses to run until told
  which.
- Foreign password hashes are preserved, never reset. Supabase bcrypt, Firebase modified
  scrypt (hash + salt + `mem_cost`/`rounds`) and unrecognised hashes (verbatim) are carried
  for `password.legacy`. Firebase's signer key and salt separator are validated and then
  dropped, never stored.
- Credentials are read from the environment only; no command option carries one;
  `describe()`, `import:status`, `var_dump` and every exception message are credential-free.

### Revert checks

Each guard was broken with a one-line edit, the full suite (unit + integration, with a real
MongoDB 9.0.4 and PostgreSQL 18 reachable) re-run, and the file restored. **39 of 39 were
caught** (after the two additions marked *). Restoration verified with
`grep -rn "if (false)"` and a clean re-run.

| # | Guard broken | Caught by (first) |
|---|---|---|
| R1 | listing ends on a short page (the Appwrite bug) | `TokenPagerTest::test_a_short_page_with_a_token_is_not_the_end` and 18 more |
| R2 | subcollections not traversed per document | `FirestoreSourceTest::test_subcollections_are_traversed_per_document_at_every_depth` |
| R3 / R3b | field-less documents skipped (with and without their subtree) | `FirestoreSourceTest::test_a_path_with_no_document_…` |
| R4 | `showMissing` dropped from the request | `GoogleGatewayTest::test_list_documents_asks_for_missing_documents_and_pages_by_token` |
| R5 | id ledger bypassed | `ImportServiceTest::test_a_rewritten_id_that_lands_on_a_real_id_is_a_collision…` |
| R5b* | collection-level ledger claim removed | `…_two_different_collection_shapes_cannot_share_a_destination_collection_even_with_distinct_ids` |
| R6 / R6b | subcollection ids not composed / not escaped | `DomainTest::test_composite_ids_are_injective…` |
| R7 | ledger accepts a different origin | `DomainTest::test_ledger_accepts_the_same_origin_twice_and_refuses_a_different_one` |
| R8 | CSV origin = path | `ImportServiceTest::test_duplicate_ids_in_a_file_collide_in_the_ledger_and_a_dry_run_finds_them` |
| R9 | `put()` instead of `create()` | `ImportServiceTest::test_an_existing_foreign_document_is_a_collision…`, Mongo and command tests |
| R10 / R11 | SQL existence check removed / batch not rolled back | `SqlDestinationTest::test_an_existing_row_is_a_collision…`, `…_rolls_the_whole_batch_back…` |
| R12 | CSV runs with neither schema nor `--untyped` | `FileSourcesTest::test_csv_refuses_to_run…` |
| R13 | authorization removed | `ImportServiceTest::test_authorization_comes_first…` |
| R14 | keyset listing ends on a short page | `SupabaseSourceTest::test_the_listing_ends_on_an_empty_page_not_a_short_one` |
| R15 | repeated page token not detected | `TokenPagerTest::test_a_repeated_token_is_an_error…` |
| R16 | Firebase password imported without its hash when config is unusable | `FirebaseAuthTest::test_an_unusable_hash_config_stops_the_run…` |
| R17 | unrecognised hash blanked instead of carried | `SupabaseSourceTest::test_a_truncated_or_unknown_hash_is_carried_verbatim…` |
| R18 | url-safe base64 not normalised | `FirebaseAuthTest::test_url_safe_unpadded_base64…` |
| R19 | signer key stored in the material | `FirebaseAuthTest::test_the_project_secrets_are_not_in_the_material…` |
| R20 | missing parents not counted | `ImportServiceTest::…balances` (accounting) |
| R21 | abort does not account for the batch in hand | `ImportServiceTest::test_a_destination_that_dies_fails_the_batch_in_hand…` |
| R22 / R23 | undeclared field dropped / `007` accepted as int | `DomainTest` schema and type tables |
| R24 | reserved field `id` passed through | `ImportServiceTest::test_a_reserved_field_name_is_refused_visibly_by_default` |
| R25 | Supabase identifier not validated | `PostgresSupabaseTest::test_a_hostile_identifier_never_reaches_sql` |
| R26 | service-account `token_uri` may be http | `GoogleGatewayTest::test_a_token_uri_that_is_not_https_is_refused` |
| R27 | account batch transaction removed | `SqlDestinationTest` account tests |
| R28* | 401 retried without a cap | `GoogleGatewayTest::test_an_unauthorised_response_retries_once…` |
| R29 | truncated bcrypt accepted as well-formed | `SupabaseSourceTest` + the parity test against the legacy plugin |
| R30 | store outage reported as per-record refusals | `ImportServiceTest::test_the_store_going_down_is_an_outage…` |
| R31 | parent-only path treated as an existing document | `FirestoreSourceTest::test_a_path_with_no_document…` |
| R32 | strict id policy silently rewrites | `DomainTest` bad-id provider |
| R33 | CLI default `--on-existing` becomes `replace` | `CommandTest::test_a_second_run_reports_collisions_and_exits_non_zero` |
| R34 | collection page token not forwarded | `GoogleGatewayTest::test_a_collection_id_page_token_is_forwarded_in_the_body` |
| R35* | record in preparation not accounted when the run dies | `ImportServiceTest::test_a_full_ledger_stops_the_run_and_the_record_in_preparation_is_accounted_for` |
| R36 | unrecognised passwords not counted | `SqlDestinationTest::test_accounts_land_with_the_foreign_hash…` |

*Two guards were first reported **untested** by this exercise: R5b (a test collided on the
id too, so it could not tell the collection-level guard from the id guard) and R35 (nothing
reached the "record in preparation" accounting). R28 was caught only by a crash (memory
exhaustion in an endless retry) until the test was given a request cap. Tests were added for
all three and the checks re-run. No guard turned out to be dead code.

### Defects found by running it, not by reading it

- `$this->io` is private in `AbstractCommand`; `--json` printed nothing and emitted a
  warning. Found by executing the command, fixed by writing the bare JSON to stdout.
- Two CSV rows with one id have the same path, so the ledger took them for one record seen
  twice; the second was only caught when the destination reported a taken id (with a
  misleading message), and **a dry run would have missed it entirely**. Found by running the
  real CLI on a CSV with a duplicate id. Fixed with a per-source-record `origin`.
- PostgreSQL prints `timestamptz` offsets as `+00`; the datetime reader wanted `+00:00`.
  Found against a real Postgres, not the fake.
- `ground check --strict` refused importing `LegacyCredential` from `password.legacy`'s
  Domain layer. The design now carries plain material and rebuilds the credential in a test.
