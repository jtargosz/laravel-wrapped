<?php

/*
 * Column names that hold sensitive personal data, in English and Polish.
 *
 * A pattern is a run of snake_case words; it matches a column whose words
 * contain that run ("diagnosis" matches "patient_diagnosis", not
 * "diagnosisreport"). camelCase columns are split the same way.
 *
 * Categories follow GDPR article 9 (health, genetic, biometric, ethnic
 * origin, political opinions, religion, trade union membership, sex life
 * or orientation), plus national identifiers and payment data, which are
 * not article 9 but are what breach reports count.
 *
 * This is a list of names, not a classification of the data: an inventory
 * to check, not an audit.
 */
return [
    'verified_at' => '2026-12-18',

    'categories' => [
        'health' => [
            'name' => 'Health',
            'patterns' => [
                'diagnosis', 'diagnoses', 'icd10', 'icd_10', 'medication', 'medications', 'prescription', 'prescriptions',
                'allergy', 'allergies', 'blood_type', 'blood_group', 'symptom', 'symptoms', 'disability', 'disabilities',
                'medical_history', 'medical_record', 'medical_notes', 'treatment', 'treatments', 'therapy', 'pregnancy', 'hiv_status',
                'vaccination', 'vaccinations', 'condition_notes', 'mental_health', 'clinical_notes', 'lab_result', 'lab_results',
                'rozpoznanie', 'diagnoza', 'lek', 'leki', 'choroba', 'choroby', 'alergia', 'alergie', 'grupa_krwi', 'objawy',
                'niepelnosprawnosc', 'ciaza', 'szczepienie', 'szczepienia', 'wynik_badania', 'wyniki_badan', 'historia_choroby',
            ],
        ],
        'genetic' => [
            'name' => 'Genetic',
            'patterns' => ['dna', 'genome', 'genotype', 'genetic', 'genetic_test', 'genetyczne', 'badanie_genetyczne'],
        ],
        'biometric' => [
            'name' => 'Biometric',
            'patterns' => ['fingerprint', 'fingerprints', 'faceprint', 'face_template', 'iris_scan', 'retina_scan', 'voiceprint', 'biometric', 'biometrics', 'odcisk_palca', 'biometria'],
        ],
        'ethnic-origin' => [
            'name' => 'Ethnic origin',
            'patterns' => ['race', 'ethnicity', 'ethnic_origin', 'pochodzenie_etniczne', 'rasa'],
        ],
        'political' => [
            'name' => 'Political opinions',
            'patterns' => ['political_opinion', 'political_opinions', 'political_party', 'party_affiliation', 'poglady_polityczne'],
        ],
        'religion' => [
            'name' => 'Religion',
            'patterns' => ['religion', 'religious_belief', 'religious_beliefs', 'faith', 'religia', 'wyznanie'],
        ],
        'trade-union' => [
            'name' => 'Trade union',
            'patterns' => ['trade_union', 'union_membership', 'zwiazek_zawodowy'],
        ],
        'sexual' => [
            'name' => 'Sex life and orientation',
            'patterns' => ['sexual_orientation', 'sex_life', 'sexuality', 'orientacja_seksualna'],
        ],
        'identifier' => [
            'name' => 'National identifiers',
            'patterns' => [
                'pesel', 'ssn', 'social_security_number', 'nhs_number', 'insurance_number', 'passport_number', 'id_card_number',
                'national_id', 'national_insurance_number', 'numer_dowodu', 'nr_dowodu', 'numer_paszportu', 'nr_paszportu',
            ],
        ],
        'financial' => [
            'name' => 'Payment data',
            'patterns' => ['iban', 'card_number', 'credit_card', 'cc_number', 'cvv', 'cvc', 'bank_account', 'account_number', 'routing_number', 'numer_konta', 'nr_konta'],
        ],
    ],

    /*
     * Not sensitive although a pattern matches: counts, links, settings and
     * keys that only point at sensitive data, and fingerprints of devices
     * or keys.
     */
    'exclude' => [
        'allergy_policy_url', 'diagnosis_count', 'device_fingerprint', 'browser_fingerprint', 'key_fingerprint',
        'ssh_fingerprint', 'certificate_fingerprint', 'race_track', 'race_result', 'race_results', 'race_time',
    ],

    /*
     * Not sensitive in a table whose name has one of these words: a
     * "fingerprint" column of user_devices (Pixelfed) identifies a browser.
     */
    'exclude_in_tables' => [
        'fingerprint' => ['device', 'devices', 'browser', 'browsers', 'session', 'sessions', 'login', 'logins', 'key', 'keys', 'certificate', 'certificates', 'token', 'tokens', 'webauthn', 'passkey', 'passkeys', 'push', 'subscriptions'],
        'fingerprints' => ['device', 'devices', 'browser', 'browsers', 'session', 'sessions', 'key', 'keys', 'certificate', 'certificates'],
    ],
    /* A column ending in one of these words describes data, it is not the data. */
    'exclude_last_words' => ['count', 'total', 'url', 'id', 'ids', 'uuid', 'enabled', 'required', 'template', 'policy', 'label', 'at'],

    /*
     * Packages and code that show how the app handles personal data. The
     * health standards list has FHIR and HL7 libraries; no DICOM library
     * for PHP has more than a few thousand installs (Packagist, 15.12.2026).
     */
    'signals' => [
        'audit-log' => [
            'name' => 'Audit log',
            'packages' => ['owen-it/laravel-auditing', 'spatie/laravel-activitylog'],
            'code' => ['/implements\s+[\\\\\w,\s]*\bAuditable\b/', '/use\s+[\\\\\w]*\bLogsActivity\b/'],
        ],
        'retention' => [
            'name' => 'Data retention',
            'code' => ['/use\s+[\\\\\w]*\b(?:Mass)?Prunable\b/', '/model:prune|PruneCommand/'],
        ],
        'account-deletion' => [
            'name' => 'Account deletion',
            'code' => ['/\bDeletesUsers\b/', '/[\'"]profile\.destroy[\'"]/', '/\bclass\s+DeleteUser\b/'],
        ],
        'data-export' => [
            'name' => 'Personal data export',
            'packages' => ['spatie/laravel-personal-data-export'],
            'code' => ['/\bExportsPersonalData\b/'],
        ],
        'backup-encryption' => [
            'name' => 'Encrypted backups',
            'code' => ['/[\'"]password[\'"]\s*=>\s*env\(\s*[\'"]BACKUP_ARCHIVE_PASSWORD[\'"]/'],
        ],
        'telescope-hiding' => [
            'name' => 'Telescope hides request data',
            'code' => ['/Telescope::hide(?:Request|Response)(?:Parameters|Headers)\s*\(/'],
        ],
        'sentry-no-pii' => [
            'name' => 'Sentry without personal data',
            'code' => ['/[\'"]send_default_pii[\'"]\s*=>\s*(?:env\(\s*[\'"]SENTRY_SEND_DEFAULT_PII[\'"]\s*,\s*)?false/'],
        ],
        'backup-tool' => [
            'name' => 'Backups made by the app',
            'packages' => ['spatie/laravel-backup'],
        ],
        'health-standards' => [
            'name' => 'Health data standards (FHIR, HL7)',
            'packages' => ['dcarbone/php-fhir-generated', 'dcarbone/php-fhir', 'luscii/php-fhir-model', 'aranyasen/hl7'],
        ],
    ],
];
