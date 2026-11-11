<?php

declare(strict_types=1);

/**
 * English copy for the import commands. Lang groups MERGE across the
 * project-first cascade, so a project can override one line.
 */
return [
    'run.description'          => 'Import documents, rows or accounts from Firestore, Firebase Auth, Supabase, CSV or JSON.',
    'status.description'       => 'Show which sources are configured and which destinations are bound. Prints no credentials.',
    'arg.source'               => 'firestore | firebase-auth | supabase | supabase-auth | csv | json',
    'unknown_source'           => 'Unknown source ":source". Choose one of: :choices.',
    'need_to'                  => 'Say where to write with --to=documents (DocumentStorePort) or --to=sql (DatabasePort).',
    'need_file'                => 'This source needs --file=<path>.',
    'need_collection'          => 'This source needs --collection=<name>, the destination collection or table.',
    'need_schema_for_sql'      => 'Writing to SQL needs --schema=<file> declaring every table. Tables are never created and columns never guessed.',
    'need_tables'              => 'Name the tables with --tables=a,b. There is no "all tables" mode.',
    'bad_option'               => 'Invalid value ":value" for --:option. Allowed: :choices.',
    'secret_not_argv'          => 'Credentials are read from the environment (see the plugin README), never from arguments: an argument is visible in `ps` and shell history.',
    'dry_run_banner'           => 'DRY RUN: everything is read, named and collision-checked; nothing is written.',
    'running'                  => 'Importing from :source into :destination ...',
    'report.title'             => 'Import report',
    'report.read'              => 'Read',
    'report.written'           => 'Written',
    'report.replaced'          => 'Replaced',
    'report.skipped'           => 'Skipped (already present)',
    'report.missing_parents'   => 'Parent paths with no document (traversed, not written)',
    'report.collisions'        => 'Collisions (refused, nothing merged)',
    'report.refused'           => 'Refused (cannot be represented)',
    'report.failed'            => 'Failed in total',
    'report.unrecognised'      => 'Passwords no scheme recognised (carried verbatim)',
    'report.without_password'  => 'Accounts with no password (social / phone sign-in)',
    'report.balanced'          => 'Every record accounted for',
    'report.yes'               => 'yes',
    'report.no'                => 'NO - the report does not balance; treat the run as untrustworthy',
    'failures.title'           => 'First failures',
    'failures.more'            => ':count more failures are not listed.',
    'aborted'                  => 'The run was ABORTED: :reason',
    'done_ok'                  => 'Import finished with no failures.',
    'done_failed'              => 'Import finished with :count failed record(s). See above.',
    'firebase_secrets'         => 'Firebase password hashes were carried across. The project\'s signer key and salt separator were NOT stored; keep them in your secret store, you need them to verify these hashes at login.',
    'unrecognised_warning'     => ':count password(s) matched no known scheme. They are stored verbatim as "unrecognised" and nobody can log in with them until you decide what they are.',
    'status.firestore'         => 'Firestore source',
    'status.supabase'          => 'Supabase source',
    'status.documents'         => 'Document store bound',
    'status.sql'               => 'Database bound',
    'status.http'              => 'HTTP client bound',
    'status.yes'               => 'yes',
    'status.no'                => 'no',
    'status.configured'        => 'configured',
    'status.not_configured'    => 'not configured',
];
