<?php

return [
    'student_portal_url' => env('STUDENT_PORTAL_URL', 'http://localhost:3000'),
    'admin_portal_url' => env('ADMIN_PORTAL_URL', 'http://localhost:3001'),

    // Keyed hash used for searchable encrypted fields such as NIN.
    'hash_key' => env('HASH_KEY', env('APP_KEY')),

    'reference_prefix' => 'BSSB',

    'otp' => [
        'length' => 6,
        'ttl_minutes' => 10,
        'max_attempts' => 5,
        'resend_seconds' => 60,
    ],

    'sms' => [
        'driver' => env('SMS_DRIVER', 'log'),
        'termii' => [
            'api_key' => env('TERMII_API_KEY'),
            'sender_id' => env('TERMII_SENDER_ID', 'BSSB'),
            'base_url' => env('TERMII_BASE_URL', 'https://api.ng.termii.com'),
        ],
    ],

    'face' => [
        'driver' => env('FACE_DRIVER', 'null'),
        'url' => env('FACE_SERVICE_URL', 'http://127.0.0.1:8100'),
        'token' => env('FACE_SERVICE_TOKEN'),
        'pass_threshold' => (float) env('FACE_MATCH_PASS', 0.60),
        'review_threshold' => (float) env('FACE_MATCH_REVIEW', 0.45),
        // Liveness challenge (blink/turn/smile) before the photo. Off: the biometric officer takes a plain webcam
        // photo at screening, with the student in front of them, together with the fingerprints.
        'liveness' => (bool) env('FACE_LIVENESS', false),
        'challenge_actions' => ['blink', 'turn_left', 'turn_right', 'smile'],
        'challenge_length' => 2,
        'session_ttl_minutes' => 5,
        'max_attempts_per_hour' => 5,
    ],

    'fingerprint' => [
        'driver' => env('FINGERPRINT_DRIVER', 'null'),
        'url' => env('FINGERPRINT_SERVICE_URL', 'http://127.0.0.1:8200'),
        'token' => env('FINGERPRINT_SERVICE_TOKEN'),
        'min_quality' => (int) env('FINGERPRINT_MIN_QUALITY', 50),
        'required_fingers' => ['L_THUMB', 'R_THUMB', 'L_INDEX', 'R_INDEX'],
        'match_threshold' => 40, // SourceAFIS recommends 40 for ~0.01% false match rate
    ],

    // Youngest age a tertiary applicant can be (application form, corrections, eligibility). Secondary pupils are not affected.
    'min_applicant_age' => (int) env('BSGUSS_MIN_AGE', 15),

    'import' => [
        'chunk_size' => 1000,
        'max_upload_kb' => 51200,
        'fuzzy_name_threshold' => 0.6,
        'min_age' => (int) env('BSGUSS_MIN_AGE', 15), // younger rows are imported but flagged
        'max_age' => 30,
    ],

    'documents' => [
        'max_kb' => 2048,
        'mimes' => ['pdf', 'jpg', 'jpeg', 'png'],
        'signed_url_minutes' => 5,
    ],

    'appointment_slots' => ['morning', 'afternoon'],

    // System fields the import mapper can target.
    'import_fields' => [
        'surname' => ['label' => 'Surname', 'required' => true],
        'first_name' => ['label' => 'First name', 'required' => true],
        'other_names' => ['label' => 'Other names'],
        'full_name' => ['label' => 'Full name (split automatically)'],
        'date_of_birth' => ['label' => 'Date of birth', 'required' => true],
        'gender' => ['label' => 'Gender'],
        'phone' => ['label' => 'Phone number'],
        'email' => ['label' => 'Email'],
        'nin' => ['label' => 'NIN'],
        'lga' => ['label' => 'LGA of origin', 'required' => true],
        'ward' => ['label' => 'Ward'],
        'community' => ['label' => 'Community'],
        'residential_address' => ['label' => 'Residential address'],
        'school_name' => ['label' => 'Secondary school'],
        'school_graduation_year' => ['label' => 'Year of graduation'],
        'jamb_reg_no' => ['label' => 'JAMB registration number'],
        'jamb_year' => ['label' => 'JAMB year'],
        'jamb_score' => ['label' => 'JAMB score'],
        'ssce_body' => ['label' => 'SSCE body (WAEC/NECO/NABTEB)'],
        'ssce_year' => ['label' => 'SSCE year'],
        'ssce_exam_number' => ['label' => 'SSCE exam number'],
        'institution' => ['label' => 'Institution admitted to'],
        'course' => ['label' => 'Course admitted to'],
        'guardian_name' => ['label' => 'Parent/guardian name'],
        'guardian_phone' => ['label' => 'Parent/guardian phone'],
    ],

    // Columns a secondary school student upload can map to (Secondary → Student uploads).
    'secondary_import_fields' => [
        'surname' => ['label' => 'Surname', 'required' => true],
        'first_name' => ['label' => 'First name', 'required' => true],
        'other_names' => ['label' => 'Other names'],
        'full_name' => ['label' => 'Full name (split automatically)'],
        'gender' => ['label' => 'Gender', 'required' => true],
        'date_of_birth' => ['label' => 'Date of birth'],
        'class_level' => ['label' => 'Class (JSS1 to SS3)', 'required' => true],
        'admission_number' => ['label' => 'Admission number'],
        'school' => ['label' => 'School', 'required' => true],
        'school_lga' => ['label' => "School's LGA"],
        'lga' => ['label' => 'LGA of origin', 'required' => true],
        'ward' => ['label' => 'Ward'],
        'community' => ['label' => 'Community'],
        'address' => ['label' => 'Home address'],
        'guardian_name' => ['label' => 'Parent/guardian name', 'required' => true],
        'guardian_relationship' => ['label' => 'Relationship to the student'],
        'guardian_phone' => ['label' => 'Parent/guardian phone'],
        'guardian_occupation' => ['label' => 'Parent/guardian occupation'],
        'household_size' => ['label' => 'People in the household'],
        'household_income' => ['label' => 'Household income (monthly)'],
        'reasons' => ['label' => 'Why the family needs support'],
        'indigence_note' => ['label' => 'Note'],
        'annual_fee' => ['label' => 'School fees per session'],
        'pay_to' => ['label' => 'Pay to (school, parent or student)'],
    ],

    // Verification checks every application goes through.
    'checks' => [
        'identity' => 'Identity',
        'indigene' => 'Indigene status',
        'jamb' => 'JAMB',
        'ssce' => 'SSCE',
        'admission' => 'Admission',
        'biometrics' => 'Biometrics',
        'bank' => 'Bank account',
    ],

    // Fields that need supervisor approval when changed through a correction request.
    'sensitive_fields' => ['surname', 'first_name', 'date_of_birth', 'lga_id'],
];
