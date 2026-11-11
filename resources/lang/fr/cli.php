<?php

declare(strict_types=1);

/**
 * Textes français des commandes d'import. Les groupes de langue FUSIONNENT dans
 * la cascade projet d'abord : un projet peut surcharger une seule ligne.
 */
return [
    'run.description'          => 'Importer des documents, des lignes ou des comptes depuis Firestore, Firebase Auth, Supabase, CSV ou JSON.',
    'status.description'       => 'Indique quelles sources sont configurées et quelles destinations sont liées. N\'affiche aucun identifiant.',
    'arg.source'               => 'firestore | firebase-auth | supabase | supabase-auth | csv | json',
    'unknown_source'           => 'Source inconnue « :source ». Choisissez parmi : :choices.',
    'need_to'                  => 'Indiquez où écrire avec --to=documents (DocumentStorePort) ou --to=sql (DatabasePort).',
    'need_file'                => 'Cette source nécessite --file=<chemin>.',
    'need_collection'          => 'Cette source nécessite --collection=<nom>, la collection ou table de destination.',
    'need_schema_for_sql'      => 'Écrire vers SQL nécessite --schema=<fichier> déclarant chaque table. Les tables ne sont jamais créées et les colonnes jamais devinées.',
    'need_tables'              => 'Nommez les tables avec --tables=a,b. Il n\'existe pas de mode « toutes les tables ».',
    'bad_option'               => 'Valeur « :value » invalide pour --:option. Valeurs permises : :choices.',
    'secret_not_argv'          => 'Les identifiants sont lus depuis l\'environnement (voir le README du plugin), jamais depuis les arguments : un argument est visible dans `ps` et dans l\'historique du shell.',
    'dry_run_banner'           => 'SIMULATION : tout est lu, nommé et vérifié contre les collisions ; rien n\'est écrit.',
    'running'                  => 'Import depuis :source vers :destination ...',
    'report.title'             => 'Rapport d\'import',
    'report.read'              => 'Lus',
    'report.written'           => 'Écrits',
    'report.replaced'          => 'Remplacés',
    'report.skipped'           => 'Ignorés (déjà présents)',
    'report.missing_parents'   => 'Chemins parents sans document (parcourus, non écrits)',
    'report.collisions'        => 'Collisions (refusées, rien de fusionné)',
    'report.refused'           => 'Refusés (non représentables)',
    'report.failed'            => 'Échecs au total',
    'report.unrecognised'      => 'Mots de passe qu\'aucun schéma ne reconnaît (conservés tels quels)',
    'report.without_password'  => 'Comptes sans mot de passe (connexion sociale / téléphone)',
    'report.balanced'          => 'Chaque enregistrement est comptabilisé',
    'report.yes'               => 'oui',
    'report.no'                => 'NON - le rapport ne s\'équilibre pas ; ne faites pas confiance à cette exécution',
    'failures.title'           => 'Premiers échecs',
    'failures.more'            => ':count autres échecs ne sont pas listés.',
    'aborted'                  => 'L\'exécution a été INTERROMPUE : :reason',
    'done_ok'                  => 'Import terminé sans échec.',
    'done_failed'              => 'Import terminé avec :count enregistrement(s) en échec. Voir ci-dessus.',
    'firebase_secrets'         => 'Les empreintes de mot de passe Firebase ont été transférées. La clé de signature et le séparateur de sel du projet n\'ont PAS été stockés ; gardez-les dans votre coffre à secrets, ils sont nécessaires pour vérifier ces empreintes à la connexion.',
    'unrecognised_warning'     => ':count mot(s) de passe ne correspondent à aucun schéma connu. Ils sont stockés tels quels sous « unrecognised » et personne ne peut se connecter avec tant que vous n\'avez pas décidé de ce qu\'ils sont.',
    'status.firestore'         => 'Source Firestore',
    'status.supabase'          => 'Source Supabase',
    'status.documents'         => 'Magasin de documents lié',
    'status.sql'               => 'Base de données liée',
    'status.http'              => 'Client HTTP lié',
    'status.yes'               => 'oui',
    'status.no'                => 'non',
    'status.configured'        => 'configurée',
    'status.not_configured'    => 'non configurée',
];
