<?php

use App\Http\Controllers\Api\Admin;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\FileController;
use App\Http\Controllers\Api\LookupController;
use App\Http\Controllers\Api\Student;
use Illuminate\Support\Facades\Route;

/*
| BSGUSS API v1 (prefix /api/v1). Bearer tokens from Laravel Sanctum.
| Student routes: /student/*  ·  Officer routes: /admin/*  ·  Signed file links: /files/*
*/

Route::middleware('throttle:api')->group(function () {
    // ---------- Public lookups ----------
    Route::get('programme', [LookupController::class, 'programme']);
    Route::get('lgas', [LookupController::class, 'lgas']);
    Route::get('institutions', [LookupController::class, 'institutions']);
    Route::get('institutions/{institution}/courses', [LookupController::class, 'courses']);
    Route::get('centres', [LookupController::class, 'centres']);
    Route::get('centres/{centre}/slots', [LookupController::class, 'slots']);

    // ---------- Student auth ----------
    Route::prefix('auth')->group(function () {
        Route::post('register/start', [AuthController::class, 'registerStart'])->middleware('throttle:sensitive');
        Route::post('register', [AuthController::class, 'register'])->middleware('throttle:login');
        Route::post('login', [AuthController::class, 'login'])->middleware('throttle:login');
        Route::post('password/forgot', [AuthController::class, 'forgotPassword'])->middleware('throttle:sensitive');
        Route::post('password/reset', [AuthController::class, 'resetPassword'])->middleware('throttle:login');
        Route::middleware('auth:sanctum')->group(function () {
            Route::get('me', [AuthController::class, 'me']);
            Route::post('logout', [AuthController::class, 'logout']);
        });
    });

    // ---------- Claim a record on the legacy register ----------
    Route::prefix('claim')->middleware('throttle:sensitive')->group(function () {
        Route::post('lookup', [Student\ClaimController::class, 'lookup']);
        Route::post('verify', [Student\ClaimController::class, 'verify']);
        Route::post('complete', [Student\ClaimController::class, 'complete']);
    });

    // ---------- Student portal ----------
    Route::prefix('student')->middleware(['auth:sanctum', 'student'])->group(function () {
        Route::get('application', [Student\ApplicationController::class, 'show']);
        Route::put('application/personal', [Student\ApplicationController::class, 'savePersonal']);
        Route::put('application/academic', [Student\ApplicationController::class, 'saveAcademic']);
        Route::put('application/admission', [Student\ApplicationController::class, 'saveAdmission']);
        Route::post('application/consent', [Student\ApplicationController::class, 'consentStart'])->middleware('throttle:sensitive');
        Route::post('application/consent/verify', [Student\ApplicationController::class, 'consentVerify']);
        Route::post('application/submit', [Student\ApplicationController::class, 'submit']);
        Route::get('slip', [Student\ApplicationController::class, 'slip']);

        Route::get('documents', [Student\DocumentController::class, 'index']);
        Route::post('documents', [Student\DocumentController::class, 'store']);
        Route::delete('documents/{id}', [Student\DocumentController::class, 'destroy']);

        Route::post('face/session', [Student\FaceController::class, 'session']);
        Route::post('face/capture', [Student\FaceController::class, 'capture']);

        Route::post('appointments', [Student\AppointmentController::class, 'book']);
        Route::post('appointments/cancel', [Student\AppointmentController::class, 'cancel']);

        Route::get('corrections', [Student\CorrectionController::class, 'index']);
        Route::post('corrections', [Student\CorrectionController::class, 'store']);
        Route::post('appeals', [Student\CorrectionController::class, 'appeal']);
    });

    // ---------- Admin portal ----------
    Route::prefix('admin')->group(function () {
        Route::post('auth/login', [Admin\AuthController::class, 'login'])->middleware('throttle:login');

        Route::middleware(['auth:sanctum', 'staff'])->group(function () {
            Route::get('auth/me', [Admin\AuthController::class, 'me']);
            Route::post('auth/logout', [Admin\AuthController::class, 'logout']);
            Route::get('dashboard', [Admin\DashboardController::class, 'stats']);

            // Legacy register import
            Route::middleware('role:import_officer|supervisor|super_admin')->group(function () {
                Route::get('imports/fields', [Admin\ImportController::class, 'fields']);
                Route::get('imports', [Admin\ImportController::class, 'index']);
                Route::post('imports', [Admin\ImportController::class, 'store']);
                Route::get('imports/{batch}', [Admin\ImportController::class, 'show']);
                Route::put('imports/{batch}/mapping', [Admin\ImportController::class, 'map']);
                Route::get('imports/{batch}/rows', [Admin\ImportController::class, 'rows']);
                Route::patch('imports/{batch}/rows/{row}', [Admin\ImportController::class, 'fixRow']);
                Route::post('imports/{batch}/rows/{row}/state', [Admin\ImportController::class, 'setRowState']);
                Route::get('imports/{batch}/report', [Admin\ImportController::class, 'report']);
                Route::post('imports/{batch}/commit', [Admin\ImportController::class, 'requestCommit']);
                Route::post('imports/{batch}/photos', [Admin\ImportController::class, 'photos']);
                Route::post('imports/{batch}/notify', [Admin\ImportController::class, 'notify']);
                Route::middleware('role:supervisor|super_admin')->group(function () {
                    Route::post('imports/{batch}/approve', [Admin\ImportController::class, 'approveCommit']);
                    Route::post('imports/{batch}/rollback', [Admin\ImportController::class, 'rollback']);
                });
            });

            // Register, cases, corrections
            Route::middleware('role:verification_officer|indigene_officer|biometric_officer|supervisor|super_admin|import_officer')->group(function () {
                Route::get('register', [Admin\RegisterController::class, 'index']);
                Route::get('register/summary', [Admin\RegisterController::class, 'summary']);
                Route::get('register/export', [Admin\RegisterController::class, 'export']);
                Route::post('register/remind', [Admin\RegisterController::class, 'remind']);
                Route::get('register/{student}', [Admin\RegisterController::class, 'show']);
                Route::post('register/{student}/assisted-claim', [Admin\RegisterController::class, 'assistedClaim']);
            });

            Route::middleware('role:verification_officer|indigene_officer|supervisor|super_admin')->group(function () {
                Route::get('cases', [Admin\CaseController::class, 'index']);
                Route::get('cases/officers', [Admin\CaseController::class, 'officers']);
                Route::get('cases/{application}', [Admin\CaseController::class, 'show']);
                Route::put('cases/{application}/checks/{type}', [Admin\CaseController::class, 'setCheck']);
                Route::put('documents/{document}/review', [Admin\CaseController::class, 'reviewDocument']);
                Route::put('faces/{capture}/review', [Admin\CaseController::class, 'reviewFace']);
                Route::get('corrections', [Admin\CorrectionController::class, 'index']);
                Route::put('corrections/{correction}', [Admin\CorrectionController::class, 'decide']);
                Route::get('students/{student}/corrections', [Admin\CorrectionController::class, 'forStudent']);
                Route::post('students/{student}/corrections', [Admin\CorrectionController::class, 'store']);
                Route::get('duplicates', [Admin\DuplicateController::class, 'index']);
                Route::middleware('role:supervisor|super_admin')->group(function () {
                    Route::put('cases/{application}/assign', [Admin\CaseController::class, 'assign']);
                    Route::post('cases/{application}/accept', [Admin\CaseController::class, 'accept']);
                    Route::post('cases/{application}/reject', [Admin\CaseController::class, 'reject']);
                    Route::post('cases/{application}/appeal', [Admin\CaseController::class, 'decideAppeal']);
                    Route::put('duplicates/{flag}', [Admin\DuplicateController::class, 'resolve']);
                });
            });

            // All registered applicants
            Route::middleware('role:verification_officer|indigene_officer|biometric_officer|supervisor|super_admin|import_officer|executive')->group(function () {
                Route::get('applicants', [Admin\ApplicantController::class, 'index']);
                Route::get('applicants/summary', [Admin\ApplicantController::class, 'summary']);
                Route::get('applicants/export', [Admin\ApplicantController::class, 'export']);
            });

            // Assisted application: an officer fills the form for a student present at a centre
            Route::prefix('assisted/{student}')->whereNumber('student')
                ->middleware('role:verification_officer|biometric_officer|supervisor|super_admin')->group(function () {
                    Route::get('/', [Admin\Assisted\ApplicationController::class, 'show']);
                    Route::put('personal', [Admin\Assisted\ApplicationController::class, 'savePersonal']);
                    Route::put('academic', [Admin\Assisted\ApplicationController::class, 'saveAcademic']);
                    Route::put('admission', [Admin\Assisted\ApplicationController::class, 'saveAdmission']);
                    Route::post('consent', [Admin\Assisted\ApplicationController::class, 'consentStart'])->middleware('throttle:sensitive');
                    Route::post('consent/verify', [Admin\Assisted\ApplicationController::class, 'consentVerify']);
                    Route::post('consent/attest', [Admin\Assisted\ApplicationController::class, 'consentAttest']);
                    Route::post('submit', [Admin\Assisted\ApplicationController::class, 'submit']);
                    Route::get('slip', [Admin\Assisted\ApplicationController::class, 'slip']);
                    Route::get('documents', [Admin\Assisted\DocumentController::class, 'index']);
                    Route::post('documents', [Admin\Assisted\DocumentController::class, 'store']);
                    Route::delete('documents/{id}', [Admin\Assisted\DocumentController::class, 'destroy'])->whereNumber('id');
                    Route::post('face/session', [Admin\Assisted\FaceController::class, 'session']);
                    Route::post('face/capture', [Admin\Assisted\FaceController::class, 'capture']);
                });

            // Verification centre desk
            Route::prefix('centre')->middleware('role:biometric_officer|supervisor|super_admin')->group(function () {
                Route::get('appointments', [Admin\CentreDeskController::class, 'appointments']);
                Route::post('check-in', [Admin\CentreDeskController::class, 'checkIn']);
                Route::get('search', [Admin\CentreDeskController::class, 'search']);
                Route::get('students/{student}', [Admin\CentreDeskController::class, 'student']);
                Route::post('students/{student}/face/session', [Admin\CentreDeskController::class, 'faceSession']);
                Route::post('students/{student}/face/capture', [Admin\CentreDeskController::class, 'faceCapture']);
                Route::post('students/{student}/fingerprints', [Admin\CentreDeskController::class, 'enrol']);
                Route::post('students/{student}/verify', [Admin\CentreDeskController::class, 'verify']);
                Route::post('exceptions/{exception}/approve', [Admin\CentreDeskController::class, 'approveException'])->middleware('role:supervisor|super_admin');
                Route::post('students/{student}/exceptions/approve-all', [Admin\CentreDeskController::class, 'approveAllExceptions'])->middleware('role:supervisor|super_admin');
            });

            // Settings
            // Selection of award winners
            Route::get('selection', [Admin\SelectionController::class, 'show'])->middleware('role:supervisor|super_admin|executive');
            Route::get('selection/rules', [Admin\SelectionController::class, 'rules'])->middleware('role:super_admin');
            Route::put('selection/rules', [Admin\SelectionController::class, 'saveRules'])->middleware('role:super_admin');
            Route::post('selection/confirm', [Admin\SelectionController::class, 'confirm'])->middleware('role:supervisor|super_admin');
            Route::post('selection/approve', [Admin\SelectionController::class, 'approve'])->middleware('role:executive|super_admin');

            // Finance: payment rounds and bank schedules
            Route::prefix('finance')->middleware('role:finance_officer|supervisor|super_admin|executive')->group(function () {
                Route::get('rounds', [Admin\FinanceController::class, 'rounds']);
                Route::get('rounds/{round}', [Admin\FinanceController::class, 'round']);
                Route::get('banks', [Admin\FinanceController::class, 'banks']);
                Route::get('schedules/{schedule}/download', [Admin\FinanceController::class, 'download']);
                Route::post('schedules/{schedule}/approve', [Admin\FinanceController::class, 'approveSchedule'])->middleware('role:supervisor|super_admin|executive');
                Route::middleware('role:finance_officer|super_admin')->group(function () {
                    Route::post('rounds', [Admin\FinanceController::class, 'createRound']);
                    Route::put('rounds/{round}', [Admin\FinanceController::class, 'updateRound']);
                    Route::post('rounds/{round}/add-students', [Admin\FinanceController::class, 'addStudents']);
                    Route::post('rounds/{round}/schedule', [Admin\FinanceController::class, 'prepareSchedule']);
                    Route::put('payments/{payment}/amount', [Admin\FinanceController::class, 'setAmount']);
                    Route::put('payments/{payment}/hold', [Admin\FinanceController::class, 'hold']);
                    Route::post('schedules/{schedule}/paid', [Admin\FinanceController::class, 'markPaid']);
                    Route::post('schedules/{schedule}/cancel', [Admin\FinanceController::class, 'cancelSchedule']);
                });
            });

            // Disbursement desk
            Route::prefix('disbursement')->middleware('role:finance_officer|biometric_officer|supervisor|super_admin')->group(function () {
                Route::post('identify', [Admin\DisbursementController::class, 'identify']);
                Route::get('search', [Admin\DisbursementController::class, 'search']);
                Route::get('students/{student}', [Admin\DisbursementController::class, 'show']);
                Route::put('students/{student}/bank', [Admin\DisbursementController::class, 'saveBank']);
                Route::post('payments/{payment}/verify', [Admin\DisbursementController::class, 'verify']);
            });

            Route::get('rankings', [Admin\RankingController::class, 'index'])->middleware('role:executive|super_admin|supervisor');

            Route::prefix('settings')->group(function () {
                Route::get('signatories', [Admin\SettingsController::class, 'signatories']);
                Route::get('centres', [Admin\SettingsController::class, 'centres']);
                Route::get('document-types', [Admin\SettingsController::class, 'documentTypes']);
                Route::get('institutions', [Admin\SettingsController::class, 'institutions']);
                Route::get('institution-categories', [Admin\SettingsController::class, 'institutionCategories']);
                Route::get('institutions/{institution}/courses', [Admin\SettingsController::class, 'courses']);
                Route::get('programmes', [Admin\SettingsController::class, 'programmes']);
                Route::middleware('role:super_admin|supervisor')->group(function () {
                    Route::post('signatories', [Admin\SettingsController::class, 'saveSignatory']);
                    Route::post('signatories/{signatory}', [Admin\SettingsController::class, 'saveSignatory']);
                    Route::post('centres', [Admin\SettingsController::class, 'saveCentre']);
                    Route::put('centres/{centre}', [Admin\SettingsController::class, 'saveCentre']);
                });
                Route::middleware('role:super_admin')->group(function () {
                    Route::post('document-types', [Admin\SettingsController::class, 'saveDocumentType']);
                    Route::put('document-types/{type}', [Admin\SettingsController::class, 'saveDocumentType']);
                    Route::put('institution-categories', [Admin\SettingsController::class, 'saveInstitutionCategories']);
                    Route::post('institutions', [Admin\SettingsController::class, 'saveInstitution']);
                    Route::put('institutions/{institution}', [Admin\SettingsController::class, 'saveInstitution']);
                    Route::post('institutions/{institution}/courses', [Admin\SettingsController::class, 'saveCourse']);
                    Route::put('institutions/{institution}/courses/{course}', [Admin\SettingsController::class, 'saveCourse']);
                    Route::post('programmes', [Admin\SettingsController::class, 'saveProgramme']);
                    Route::put('programmes/{programme}', [Admin\SettingsController::class, 'saveProgramme']);
                    Route::get('users', [Admin\SettingsController::class, 'users']);
                    Route::get('roles', [Admin\SettingsController::class, 'roles']);
                    Route::post('users', [Admin\SettingsController::class, 'saveUser']);
                    Route::put('users/{user}', [Admin\SettingsController::class, 'saveUser']);
                    Route::get('audit', [Admin\DashboardController::class, 'audit']);
                });
            });
        });
    });
});

// ---------- Signed, short-lived file links (no token needed; the signature is the permission) ----------
Route::prefix('files')->middleware(['signed', 'throttle:api'])->group(function () {
    Route::get('documents/{document}', [FileController::class, 'document'])->name('files.document');
    Route::get('faces/{capture}', [FileController::class, 'face'])->name('files.face');
    Route::get('legacy/{student}', [FileController::class, 'legacyPhoto'])->name('files.legacy');
    Route::get('passport/{student}', [FileController::class, 'passport'])->name('files.passport');
    Route::get('signatories/{signatory}/{kind}', [FileController::class, 'signatory'])->name('files.signatory')->whereIn('kind', ['signature', 'stamp']);
});
