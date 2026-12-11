<?php

use App\Http\Controllers\Admin\AuditLogController;
use App\Http\Controllers\Admin\DepartmentController;
use App\Http\Controllers\Admin\DivisionController;
use App\Http\Controllers\Admin\HierarchyController;
use App\Http\Controllers\Admin\ImpersonationController;
use App\Http\Controllers\Admin\ImportController;
use App\Http\Controllers\Admin\OrganizationStructureController;
use App\Http\Controllers\Admin\PasswordManagementController;
use App\Http\Controllers\Admin\PositionController;
use App\Http\Controllers\Admin\PrincipalDelegateController;
use App\Http\Controllers\Admin\RecipientAliasController;
use App\Http\Controllers\Admin\RoleController;
use App\Http\Controllers\Admin\SettingsController;
use App\Http\Controllers\Admin\SharedTitleController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\AnnotationTitleController;
use App\Http\Controllers\Auth\ActingForController;
use App\Http\Controllers\Auth\ChangePasswordController;
use App\Http\Controllers\Auth\ContactDetailsController;
use App\Http\Controllers\Auth\SecurityController;
use App\Http\Controllers\Auth\WorkModeController;
use App\Http\Controllers\DashboardImageController;
use App\Http\Controllers\Dashboards\AdminDashboardController;
use App\Http\Controllers\Dashboards\DepartmentDashboardController;
use App\Http\Controllers\Dashboards\ExecutiveDashboardController;
use App\Http\Controllers\Dashboards\OfficerDashboardController;
use App\Http\Controllers\Dashboards\SecretaryOfficeDashboardController;
use App\Http\Controllers\EMemo\ActingController;
use App\Http\Controllers\EMemo\AdminController;
use App\Http\Controllers\EMemo\AttachmentController as MemoAttachmentController;
use App\Http\Controllers\EMemo\CircularController;
use App\Http\Controllers\EMemo\ClarificationController;
use App\Http\Controllers\EMemo\ComposeController;
use App\Http\Controllers\EMemo\DashboardController as EMemoDashboardController;
use App\Http\Controllers\EMemo\DecisionController;
use App\Http\Controllers\EMemo\DisposalController;
use App\Http\Controllers\EMemo\DraftController;
use App\Http\Controllers\EMemo\FolderController;
use App\Http\Controllers\EMemo\GatewayController;
use App\Http\Controllers\EMemo\MemoActionController;
use App\Http\Controllers\EMemo\MemoController;
use App\Http\Controllers\EMemo\MemoWorkController;
use App\Http\Controllers\EMemo\RegistryController;
use App\Http\Controllers\EMemo\ReportController as EMemoReportController;
use App\Http\Controllers\EMemo\RoutingController;
use App\Http\Controllers\EMemo\SignatureController;
use App\Http\Controllers\EMemo\SubjectFileController;
use App\Http\Controllers\HeroImageController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\LoginPhotoController;
use App\Http\Controllers\Mail\CorrespondenceAttachmentController;
use App\Http\Controllers\Mail\CorrespondenceFilingController;
use App\Http\Controllers\Mail\CorrespondenceOfficeController;
use App\Http\Controllers\Mail\CorrespondencePrintController;
use App\Http\Controllers\Mail\CorrespondenceRecipientController;
use App\Http\Controllers\Mail\CorrespondenceUpdateController;
use App\Http\Controllers\Mail\MailAssignmentController;
use App\Http\Controllers\Mail\MailAttachmentController;
use App\Http\Controllers\Mail\MailDuplicateSearchController;
use App\Http\Controllers\Mail\MailModePreferenceController;
use App\Http\Controllers\Mail\MailNamedOfficerController;
use App\Http\Controllers\Mail\MailRecipientSearchController;
use App\Http\Controllers\Mail\MailRecordController;
use App\Http\Controllers\Mail\OutgoingCorrespondenceAssignmentController;
use App\Http\Controllers\Mail\PsDepartmentInteractionController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\Oversight\CorrespondenceController;
use App\Http\Controllers\Oversight\OfficerLookupController;
use App\Http\Controllers\Oversight\OfficerPerformanceController;
use App\Http\Controllers\Oversight\ReportController;
use App\Http\Controllers\PwaManifestController;
use App\Http\Controllers\Tasks\AnnotationController;
use App\Http\Controllers\Tasks\AssigneeSearchController;
use App\Http\Controllers\Tasks\AssignmentWorkflowController;
use App\Http\Controllers\Tasks\EvidenceController;
use App\Http\Controllers\Tasks\ProgressController;
use App\Http\Controllers\Tasks\TaskController;
use App\Http\Controllers\Tasks\WorkstreamController;
use App\Services\DashboardImage;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/home');

// PWA manifest — public and unauthenticated: browsers fetch it without
// credentials when installing the app. Served from config/pwa.php.
Route::get('manifest.webmanifest', PwaManifestController::class)->name('pwa.manifest');
// Public: the sign-in page shows it before anyone is signed in.
Route::get('branding/login-photo', LoginPhotoController::class)->name('branding.login-photo');

Route::middleware('auth')->group(function () {
    Route::post('impersonation/return', [ImpersonationController::class, 'destroy'])->name('impersonation.stop')->block();
    Route::post('admin/users/{user}/impersonate', [ImpersonationController::class, 'store'])->name('admin.users.impersonate')->block();
    Route::get('home', HomeController::class)->name('home');
    Route::get('branding/hero-image', HeroImageController::class)->name('branding.hero-image');
    Route::get('branding/dashboard-image/{dashboard}', DashboardImageController::class)
        ->whereIn('dashboard', array_keys(DashboardImage::DASHBOARDS))
        ->name('branding.dashboard-image');
    // Delegated recording: a delegate switches to acting for a principal.
    Route::post('acting-for/stop', [ActingForController::class, 'destroy'])->name('acting-for.stop')->block();
    Route::post('acting-for/{principal}', [ActingForController::class, 'store'])->name('acting-for.start')->block();
    Route::post('work-mode', WorkModeController::class)->name('work-mode.update');
    Route::get('mode-preferences', [MailModePreferenceController::class, 'show'])->name('mode-preferences.show');
    Route::put('mode-preferences', [MailModePreferenceController::class, 'update'])->name('mode-preferences.update')->block();
    Route::post('mode-preferences/choose', [MailModePreferenceController::class, 'choose'])->name('mode-preferences.choose')->block();
    Route::post('mode-preferences/switch', [MailModePreferenceController::class, 'switch'])->name('mode-preferences.switch')->block();
    Route::post('mode-preferences/tip', [MailModePreferenceController::class, 'claimTip'])->name('mode-preferences.tip')->block();
    // e-Memo (docs/ememo/IMPLEMENTATION_PLAN.md). The three menu links keep
    // their "Coming soon" page while the feature switch is off; every other
    // e-Memo route answers 404 until the switch is on.
    Route::middleware('ememo.rail')->group(function () {
        Route::get('ememo/create', [ComposeController::class, 'create'])->name('ememo.create');
        Route::get('ememo/dashboard', [EMemoDashboardController::class, 'dashboard'])->name('ememo.dashboard');
        Route::get('ememo/inbox', [FolderController::class, 'inbox'])->name('ememo.inbox');
    });
    Route::prefix('ememo')->name('ememo.')->middleware(['ememo.enabled', 'ememo.rail'])->group(function () {
        Route::get('folders/{folder}/export', [FolderController::class, 'export'])->middleware('throttle:10,1')->name('folders.export');
        Route::get('folders/{folder}', [FolderController::class, 'show'])->name('folders.show');
        Route::post('filters', [FolderController::class, 'storeFilter'])->name('filters.store');
        Route::delete('filters/{filter}', [FolderController::class, 'destroyFilter'])->name('filters.destroy');
        Route::get('people/search', [MemoWorkController::class, 'people'])->name('people.search');
        Route::get('offices/search', [RoutingController::class, 'offices'])->name('offices.search');
        Route::get('routing/suggest', [RoutingController::class, 'suggest'])->name('routing.suggest');
        Route::post('drafts', [DraftController::class, 'store'])->name('drafts.store');
        Route::get('drafts/{memo}/edit', [ComposeController::class, 'edit'])->name('drafts.edit');
        Route::put('drafts/{memo}', [DraftController::class, 'update'])->name('drafts.update');
        Route::delete('drafts/{memo}', [DraftController::class, 'destroy'])->name('drafts.destroy');
        Route::post('drafts/{memo}/review', [DraftController::class, 'review'])->name('drafts.review');
        Route::post('drafts/{memo}/return', [DraftController::class, 'returnToDrafter'])->name('drafts.return');
        Route::post('drafts/{memo}/attachments', [MemoAttachmentController::class, 'store'])->name('drafts.attachments.store');
        Route::delete('drafts/{memo}/attachments/{attachment}', [MemoAttachmentController::class, 'destroy'])->name('drafts.attachments.destroy');
        Route::post('memos/{memo}/dispatch', [MemoActionController::class, 'dispatch'])->middleware('throttle:10,1')->name('dispatch');
        Route::post('memos/{memo}/signing-code', [MemoActionController::class, 'code'])->middleware('throttle:10,1')->name('signing-code');
        Route::get('memos/{memo}', [MemoController::class, 'show'])->name('show');
        Route::get('memos/{memo}/print', [MemoController::class, 'print'])->name('print');
        // Where the QR code on a printed memo leads.
        Route::get('memos/{memo}/preview', [MemoController::class, 'preview'])->name('preview');
        Route::get('memos/{memo}/signature', [MemoController::class, 'signature'])->name('signature');
        Route::get('memos/{memo}/endorsements/{endorsement}/signature', [SignatureController::class, 'endorsement'])->name('endorsements.signature');
        Route::get('signature', [SignatureController::class, 'show'])->name('my-signature');
        Route::post('signature', [SignatureController::class, 'store'])->middleware('throttle:10,1')->name('my-signature.store');
        Route::get('signature/image', [SignatureController::class, 'image'])->name('my-signature.image');
        Route::post('memos/{memo}/endorse', [MemoActionController::class, 'endorse'])->name('actions.endorse');
        Route::post('memos/{memo}/return', [MemoActionController::class, 'returnForCorrection'])->name('actions.return');
        Route::post('memos/{memo}/forward', [MemoActionController::class, 'forward'])->name('actions.forward');
        Route::post('memos/{memo}/recall', [MemoActionController::class, 'recall'])->name('actions.recall');
        Route::post('memos/{memo}/copy', [MemoActionController::class, 'copy'])->name('actions.copy');
        Route::get('memos/{memo}/attachments/{attachment}', [MemoAttachmentController::class, 'download'])->name('attachments.download');
        Route::get('memos/{memo}/attachments/{attachment}/preview', [MemoAttachmentController::class, 'preview'])->name('attachments.preview');
        Route::post('memos/{memo}/messages', [MemoWorkController::class, 'message'])->middleware('throttle:30,1')->name('actions.message');
        Route::post('memos/{memo}/minute', [MemoWorkController::class, 'minute'])->name('actions.minute');
        Route::get('memos/{memo}/minute/due', [MemoWorkController::class, 'minuteDue'])->name('minute.due');
        Route::post('memos/{memo}/task', [MemoWorkController::class, 'task'])->name('actions.task');
        Route::post('memos/{memo}/bring-up', [MemoWorkController::class, 'bringUp'])->name('actions.bring-up');
        Route::post('memos/{memo}/subject-file', [MemoWorkController::class, 'linkSubjectFile'])->name('actions.subject-file');
        Route::delete('memos/{memo}/bring-up', [MemoWorkController::class, 'cancelBringUp'])->name('actions.bring-up.cancel');
        Route::post('memos/{memo}/flag', [MemoWorkController::class, 'flag'])->name('actions.flag');
        Route::post('memos/{memo}/decision', [DecisionController::class, 'decide'])->middleware('throttle:10,1')->name('actions.decision');
        Route::post('memos/{memo}/minister-decision', [DecisionController::class, 'ministerDecision'])->middleware('throttle:10,1')->name('actions.minister-decision');
        Route::post('memos/{memo}/acknowledge', [DecisionController::class, 'acknowledge'])->name('actions.acknowledge');
        Route::post('memos/{memo}/close', [DecisionController::class, 'close'])->name('actions.close');
        Route::post('memos/{memo}/receive', [DecisionController::class, 'receive'])->name('actions.receive');
        Route::post('memos/{memo}/reopen', [DecisionController::class, 'reopen'])->name('actions.reopen');
        Route::post('memos/{memo}/clarification', [ClarificationController::class, 'store'])->middleware('throttle:20,1')->name('clarification.store');
        Route::post('memos/{memo}/clarification/reply', [ClarificationController::class, 'reply'])->middleware('throttle:20,1')->name('clarification.reply');
        Route::post('memos/{memo}/clarification/withdraw', [ClarificationController::class, 'withdraw'])->name('clarification.withdraw');
        Route::get('circulars', [CircularController::class, 'index'])->name('circulars.index');
        Route::get('circulars/{memo}/coverage', [DecisionController::class, 'coverage'])->name('circulars.coverage');
        Route::post('circulars/{memo}/remind', [DecisionController::class, 'remind'])->middleware('throttle:10,1')->name('circulars.remind');
        // Records only (MemoPolicy::registry, MemoDisposalListPolicy).
        Route::prefix('registry')->name('registry.')->group(function () {
            Route::get('/', [RegistryController::class, 'index'])->name('index');
            Route::get('register', [RegistryController::class, 'register'])->name('register');
            Route::get('register/export', [RegistryController::class, 'export'])->middleware('throttle:10,1')->name('register.export');
            Route::post('memos/{memo}/file', [RegistryController::class, 'file'])->name('file');
            Route::post('scan', [RegistryController::class, 'scan'])->middleware('throttle:30,1')->name('scan');
            Route::get('files', [SubjectFileController::class, 'index'])->name('files.index');
            Route::post('files', [SubjectFileController::class, 'store'])->name('files.store');
            Route::put('files/{file}', [SubjectFileController::class, 'update'])->name('files.update');
            Route::post('retention', [SubjectFileController::class, 'storeClass'])->name('retention.store');
            Route::put('retention/{class}', [SubjectFileController::class, 'updateClass'])->name('retention.update');
            Route::get('disposal', [DisposalController::class, 'index'])->name('disposal.index');
            Route::post('disposal', [DisposalController::class, 'store'])->name('disposal.store');
            Route::post('disposal/{list}/approve', [DisposalController::class, 'approve'])->name('disposal.approve');
            Route::post('disposal/{list}/carry-out', [DisposalController::class, 'carryOut'])->name('disposal.carry-out');
            Route::post('disposal/{list}/cancel', [DisposalController::class, 'cancel'])->name('disposal.cancel');
        });
        // §12 reports (MemoPolicy::viewReports, exportReports).
        Route::get('reports/{report}/export', [EMemoReportController::class, 'export'])->middleware('throttle:10,1')->name('reports.export');
        Route::get('reports/{report?}', [EMemoReportController::class, 'index'])->name('reports.index');
        // E12 settings, administrators only (MemoPolicy::administer).
        Route::prefix('admin')->name('admin.')->group(function () {
            Route::get('/', [AdminController::class, 'index'])->name('index');
            Route::put('settings', [AdminController::class, 'updateSettings'])->name('settings.update');
            Route::post('holidays', [AdminController::class, 'storeHoliday'])->name('holidays.store');
            Route::put('holidays/{holiday}', [AdminController::class, 'updateHoliday'])->name('holidays.update');
            Route::delete('holidays/{holiday}', [AdminController::class, 'destroyHoliday'])->name('holidays.destroy');
            Route::post('gateways', [AdminController::class, 'storeGateway'])->name('gateways.store');
            Route::put('gateways/{gateway}', [AdminController::class, 'updateGateway'])->name('gateways.update');
            Route::post('categories', [AdminController::class, 'storeCategory'])->name('categories.store');
            Route::put('categories/{category}', [AdminController::class, 'updateCategory'])->name('categories.update');
            Route::post('phrases', [AdminController::class, 'storePhrase'])->name('phrases.store');
            Route::put('phrases/{phrase}', [AdminController::class, 'updatePhrase'])->name('phrases.update');
            Route::post('letterheads', [AdminController::class, 'storeLetterhead'])->name('letterheads.store');
            Route::put('letterheads/{letterhead}', [AdminController::class, 'updateLetterhead'])->name('letterheads.update');
            Route::post('templates', [AdminController::class, 'storeTemplate'])->name('templates.store');
            Route::put('templates/{template}', [AdminController::class, 'updateTemplate'])->name('templates.update');
            Route::post('signature-delegates', [AdminController::class, 'storeSignatureDelegate'])->name('signature-delegates.store');
            Route::post('signature-delegates/{delegate}/end', [AdminController::class, 'endSignatureDelegate'])->name('signature-delegates.end');
        });
        Route::get('acting', [ActingController::class, 'index'])->name('acting.index');
        Route::post('acting', [ActingController::class, 'store'])->middleware('throttle:20,1')->name('acting.store');
        Route::post('acting/{appointment}/end', [ActingController::class, 'end'])->name('acting.end');
        Route::put('delegations/{delegation}/scopes', [ActingController::class, 'scopes'])->name('delegations.scopes');
        Route::post('memos/{memo}/gateway/place', [GatewayController::class, 'place'])->name('gateway.place');
        Route::post('memos/{memo}/gateway/advice', [GatewayController::class, 'advice'])->name('gateway.advice');
        Route::post('memos/{memo}/gateway/return', [GatewayController::class, 'returnToSender'])->name('gateway.return');
        Route::post('memos/{memo}/gateway/flag-urgent', [GatewayController::class, 'flagUrgent'])->name('gateway.flag-urgent');
    });
    Route::get('annotation-titles', [AnnotationTitleController::class, 'index'])->name('annotation-titles.index');
    Route::post('annotation-titles', [AnnotationTitleController::class, 'store'])->name('annotation-titles.store');

    // Self-service password change (also the forced-change landing page).
    Route::get('password/change', [ChangePasswordController::class, 'show'])->name('password.change');
    Route::post('password/change', [ChangePasswordController::class, 'store'])->name('password.change.store');
    Route::get('security', SecurityController::class)
        ->middleware('password.confirm')
        ->name('security.show');
    // Where one-time codes are sent. The password is asked for first: whoever receives the codes can sign.
    Route::prefix('contact-details')->name('contact-details.')->middleware('password.confirm')->group(function () {
        Route::get('/', [ContactDetailsController::class, 'show'])->name('show');
        Route::post('/', [ContactDetailsController::class, 'store'])->middleware('throttle:10,1')->name('store');
        Route::put('preferred', [ContactDetailsController::class, 'prefer'])->name('prefer');
        Route::post('{contact}/code', [ContactDetailsController::class, 'code'])->middleware('throttle:10,1')->name('code');
        Route::post('{contact}/confirm', [ContactDetailsController::class, 'confirm'])->middleware('throttle:10,1')->name('confirm');
        Route::delete('{contact}', [ContactDetailsController::class, 'destroy'])->name('destroy');
    });

    // Notifications
    Route::get('notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::post('notifications/{notification}/read', [NotificationController::class, 'markRead'])->name('notifications.read');
    Route::get('notifications/{notification}/open', [NotificationController::class, 'open'])->whereNumber('notification')->name('notifications.open');
    Route::post('notifications/read-all', [NotificationController::class, 'markAllRead'])->name('notifications.read-all');
    Route::get('notification-settings', [NotificationController::class, 'settings'])->name('notifications.settings');
    Route::put('notification-settings', [NotificationController::class, 'updatePreferences'])->name('notifications.preferences.update');
    Route::post('notification-settings/push-subscriptions', [NotificationController::class, 'subscribe'])->name('notifications.subscriptions.store');
    Route::delete('notification-settings/push-subscriptions', [NotificationController::class, 'unsubscribe'])->name('notifications.subscriptions.destroy');
    Route::post('notification-settings/permission-denied', [NotificationController::class, 'permissionDenied'])->name('notifications.permission-denied');

    // Tasks / assignments — server-side scoped per role.
    Route::middleware('interface:officer')->group(function () {
        Route::get('tasks', [TaskController::class, 'index'])->name('tasks.index');
        Route::post('tasks', [TaskController::class, 'store'])->name('tasks.store');
        Route::post('workstreams', [WorkstreamController::class, 'store'])->name('workstreams.store');
        Route::get('tasks/assignee-search', AssigneeSearchController::class)->name('tasks.assignee-search');
        Route::get('tasks/{task}', [TaskController::class, 'show'])->name('tasks.show');
        Route::post('tasks/{task}/progress', [ProgressController::class, 'store'])->name('tasks.progress.store');
        Route::post('tasks/{task}/annotations', [AnnotationController::class, 'store'])->name('tasks.annotations.store');
        Route::post('tasks/{task}/delegate', [AssignmentWorkflowController::class, 'delegate'])->name('tasks.workflow.delegate');
        Route::post('tasks/{task}/submit', [AssignmentWorkflowController::class, 'submit'])->name('tasks.workflow.submit');
        Route::post('assignment-submissions/{submission}/review', [AssignmentWorkflowController::class, 'review'])->name('tasks.workflow.review');
        Route::post('tasks/{task}/reassign', [AssignmentWorkflowController::class, 'reassign'])->name('tasks.workflow.reassign');
        Route::post('tasks/{task}/unassign', [AssignmentWorkflowController::class, 'unassign'])->name('tasks.workflow.unassign');
        Route::get('evidence/{evidence}/download', [EvidenceController::class, 'download'])->name('evidence.download');
        Route::get('evidence/{evidence}/preview', [EvidenceController::class, 'preview'])->name('evidence.preview');
    });

    // Direct correspondence, attachment, and update routes all enforce the
    // same office/department ownership policy in their controllers/requests.
    Route::middleware('interface:officer')->group(function () {
        Route::get('mail/{mail}', [MailRecordController::class, 'show'])->name('mail.show');
        Route::get('mail/{mail}/print', CorrespondencePrintController::class)->name('mail.print');
        Route::get('mail-attachments/{attachment}/download', [MailAttachmentController::class, 'download'])->name('mail.attachments.download');
        Route::get('mail-attachments/{attachment}/preview', [MailAttachmentController::class, 'preview'])->name('mail.attachments.preview');
        Route::get('correspondence-attachments/{attachment}/download', [CorrespondenceAttachmentController::class, 'download'])->name('correspondence.attachments.download');
        Route::get('correspondence-attachments/{attachment}/preview', [CorrespondenceAttachmentController::class, 'preview'])->name('correspondence.attachments.preview');
        Route::post('mail/{mail}/updates', [CorrespondenceUpdateController::class, 'store'])->name('mail.updates.store');
        Route::get('mail-directory', [CorrespondenceOfficeController::class, 'directory'])->name('mail.directory');
        Route::get('mail/{mail}/correspondence-offices', CorrespondenceOfficeController::class)->name('mail.correspondence-offices.index');
        Route::get('mail/{mail}/department-interactions/recipient-search', [MailRecipientSearchController::class, 'forDepartmentInteraction'])
            ->name('mail.department-interactions.recipient-search');
        Route::post('mail/{mail}/department-interactions', [PsDepartmentInteractionController::class, 'store'])
            ->name('mail.department-interactions.store');
    });

    Route::middleware('capability:mail.view,ps,clerk,commissioner,secretary,officer')->group(function () {
        Route::get('incoming-mail', [MailRecordController::class, 'incoming'])->name('mail.incoming.index');
        Route::get('outgoing-mail', [MailRecordController::class, 'outgoing'])->name('mail.outgoing.index');
        Route::get('filed-mail', [MailRecordController::class, 'filed'])->name('mail.filed.index');
    });

    Route::middleware('capability:mail.manage,ps,clerk,secretary')->group(function () {
        Route::get('correspondence-duplicate-search', MailDuplicateSearchController::class)->name('mail.duplicate-search');
        Route::post('incoming-mail', [MailRecordController::class, 'storeIncoming'])->name('mail.incoming.store');
        Route::get('mail-party-search', [MailRecipientSearchController::class, 'forMailParty'])->name('mail.party-search');
        Route::get('mail-named-officers', [MailNamedOfficerController::class, 'index'])->name('mail.named-officers.index');
        Route::post('mail-named-officers', [MailNamedOfficerController::class, 'store'])->name('mail.named-officers.store');
        Route::put('incoming-mail/{mail}', [MailRecordController::class, 'updateIncoming'])->name('mail.incoming.update');
        Route::post('outgoing-mail', [MailRecordController::class, 'storeOutgoing'])->name('mail.outgoing.store');
        Route::get('outgoing-mail/recipient-search', [MailRecipientSearchController::class, 'forOutgoing'])->name('mail.outgoing.recipient-search');
        Route::put('mail/{mail}', [MailRecordController::class, 'update'])->name('mail.update');
        Route::post('mail/{mail}/status', [MailRecordController::class, 'transition'])->name('mail.transition');
        Route::post('correspondence-attachments/{attachment}/replace', [CorrespondenceAttachmentController::class, 'replace'])->name('correspondence.attachments.replace');
        Route::delete('correspondence-attachments/{attachment}', [CorrespondenceAttachmentController::class, 'destroy'])->name('correspondence.attachments.destroy');
    });
    Route::middleware('capability:mail.assign,ps,clerk,commissioner,secretary')->group(function () {
        Route::get('incoming-mail/{mail}/recipient-search', MailRecipientSearchController::class)->name('mail.recipient-search');
        Route::post('incoming-mail/{mail}/assign', [MailAssignmentController::class, 'store'])->name('mail.assign');
        Route::delete('mail/{mail}/recipients/{recipient}', [CorrespondenceRecipientController::class, 'destroy'])->name('mail.recipients.destroy');
        Route::post('mail/{mail}/assign-outgoing', [OutgoingCorrespondenceAssignmentController::class, 'store'])->name('mail.assign-outgoing');
        Route::post('mail/{mail}/file', [CorrespondenceFilingController::class, 'store'])->name('mail.file');
        Route::post('mail/{mail}/reopen', [CorrespondenceFilingController::class, 'reopen'])->name('mail.reopen');
    });

    Route::middleware(['capability:admin.access,sysadmin', 'interface:administration'])->prefix('admin')->name('admin.')->group(function () {
        Route::get('dashboard', AdminDashboardController::class)->name('dashboard');

        Route::get('users', [UserController::class, 'index'])->name('users.index');
        Route::post('users', [UserController::class, 'store'])->name('users.store');
        Route::get('users/{user}', [UserController::class, 'show'])->name('users.show');
        Route::put('users/{user}', [UserController::class, 'update'])->name('users.update');
        Route::delete('users/{user}', [UserController::class, 'destroy'])->name('users.destroy');
        Route::post('users/{user}/restore', [UserController::class, 'restore'])->name('users.restore');
        Route::post('users/{user}/toggle-active', [UserController::class, 'toggleActive'])->name('users.toggle-active');
        Route::post('users/{user}/reset-password', [PasswordManagementController::class, 'reset'])->name('users.reset-password');
        Route::post('users/{user}/toggle-lock', [PasswordManagementController::class, 'toggleLock'])->name('users.toggle-lock');
        Route::post('users/{user}/force-change', [PasswordManagementController::class, 'forceChange'])->name('users.force-change');
        Route::post('users/{user}/delegates', [PrincipalDelegateController::class, 'store'])->name('users.delegates.store');
        Route::post('principal-delegates/{delegate}/deactivate', [PrincipalDelegateController::class, 'deactivate'])->name('principal-delegates.deactivate');
        Route::post('principal-delegates/{delegate}/reactivate', [PrincipalDelegateController::class, 'reactivate'])->name('principal-delegates.reactivate');

        Route::get('roles', [RoleController::class, 'index'])->name('roles.index');
        Route::post('roles', [RoleController::class, 'store'])->name('roles.store');
        Route::put('roles/{role}', [RoleController::class, 'update'])->name('roles.update');
        Route::post('roles/{role}/toggle', [RoleController::class, 'toggle'])->name('roles.toggle');
        Route::delete('roles/{role}', [RoleController::class, 'destroy'])->name('roles.destroy');

        Route::get('positions', [PositionController::class, 'index'])->name('positions.index');
        Route::post('positions', [PositionController::class, 'store'])->name('positions.store');
        Route::get('positions/search', [PositionController::class, 'search'])->name('positions.search');
        Route::get('positions/officers', [PositionController::class, 'officers'])->name('positions.officers');
        Route::get('positions/{position}', [PositionController::class, 'show'])->whereNumber('position')->name('positions.show');
        Route::put('positions/{position}', [PositionController::class, 'update'])->name('positions.update');
        Route::post('positions/{position}/toggle', [PositionController::class, 'toggle'])->name('positions.toggle');
        Route::post('positions/{position}/merge', [PositionController::class, 'merge'])->name('positions.merge');
        Route::post('positions/{position}/appointments', [PositionController::class, 'assign'])->name('positions.assign');
        Route::put('appointments/{appointment}', [PositionController::class, 'amendAppointment'])->name('appointments.update');
        Route::post('appointments/{appointment}/end', [PositionController::class, 'endAppointment'])->name('appointments.end');
        Route::redirect('recipient-aliases', '/admin/positions?tab=words')->name('recipient-aliases.index');
        Route::post('annotation-titles', [SharedTitleController::class, 'store'])->name('annotation-titles.store');
        Route::put('annotation-titles/{annotationTitle}', [SharedTitleController::class, 'update'])->name('annotation-titles.update');
        Route::post('annotation-titles/{annotationTitle}/match', [SharedTitleController::class, 'match'])->name('annotation-titles.match');
        Route::post('annotation-titles/{annotationTitle}/toggle', [SharedTitleController::class, 'toggle'])->name('annotation-titles.toggle');
        Route::post('recipient-aliases', [RecipientAliasController::class, 'store'])->name('recipient-aliases.store');
        Route::put('recipient-aliases/{recipientAlias}', [RecipientAliasController::class, 'update'])->name('recipient-aliases.update');
        Route::post('recipient-aliases/{recipientAlias}/toggle', [RecipientAliasController::class, 'toggle'])->name('recipient-aliases.toggle');

        Route::get('organization-structure', [OrganizationStructureController::class, 'index'])->name('organization-structure.index');
        Route::redirect('hierarchy', '/admin/organization-structure')->name('hierarchy.index');
        Route::post('hierarchy/delegations', [HierarchyController::class, 'storeDelegation'])->name('hierarchy.delegations.store');
        Route::post('hierarchy/secretary-attachments', [HierarchyController::class, 'assignSecretary'])->name('hierarchy.secretary-attachments.store');
        Route::delete('hierarchy/secretary-attachments/{attachment}', [HierarchyController::class, 'endSecretaryAttachment'])->name('hierarchy.secretary-attachments.destroy');

        Route::post('organization-structure/entities', [OrganizationStructureController::class, 'store'])
            ->name('organization-structure.entities.store');
        Route::put('organization-structure/entities/{entity}', [OrganizationStructureController::class, 'update'])
            ->name('organization-structure.entities.update');
        Route::patch('organization-structure/entities/{entity}/move', [OrganizationStructureController::class, 'move'])
            ->name('organization-structure.entities.move');

        Route::get('departments', [DepartmentController::class, 'index'])->name('departments.index');
        Route::get('divisions', [DivisionController::class, 'index'])->name('divisions.index');

        Route::get('audit-log', AuditLogController::class)->name('audit.index');
        Route::get('imports', [ImportController::class, 'index'])->name('imports.index');
        Route::post('imports', [ImportController::class, 'store'])->name('imports.store');
        Route::get('imports/template', [ImportController::class, 'template'])->name('imports.template');
        Route::get('imports/{batch}', [ImportController::class, 'show'])->name('imports.show');
        Route::post('imports/{batch}/confirm', [ImportController::class, 'confirm'])->name('imports.confirm');

        Route::get('settings', [SettingsController::class, 'index'])->name('settings.index');
        Route::post('settings', [SettingsController::class, 'update'])->name('settings.update');
        Route::put('settings/correspondence-features', [SettingsController::class, 'updateMailFeatures'])
            ->name('settings.mail-features.update');
        Route::post('settings/login-photo', [SettingsController::class, 'updateLoginPhoto'])->name('settings.login-photo.update');
        Route::delete('settings/login-photo', [SettingsController::class, 'destroyLoginPhoto'])->name('settings.login-photo.destroy');
        Route::post('settings/hero-image', [SettingsController::class, 'updateHeroImage'])->name('settings.hero-image.update');
        Route::delete('settings/hero-image', [SettingsController::class, 'destroyHeroImage'])->name('settings.hero-image.destroy');
        Route::post('settings/dashboard-images/{dashboard}', [SettingsController::class, 'updateDashboardImage'])
            ->whereIn('dashboard', array_keys(DashboardImage::DASHBOARDS))
            ->name('settings.dashboard-image.update');
        Route::delete('settings/dashboard-images/{dashboard}', [SettingsController::class, 'destroyDashboardImage'])
            ->whereIn('dashboard', array_keys(DashboardImage::DASHBOARDS))
            ->name('settings.dashboard-image.destroy');
        Route::put('settings/email', [SettingsController::class, 'updateEmail'])->name('settings.email.update');
        Route::post('settings/email/test', [SettingsController::class, 'testEmail'])->name('settings.email.test');
        Route::post('settings/purge-demo-data', [SettingsController::class, 'purgeDemoData'])
            ->middleware('password.confirm')
            ->name('settings.purge');
    });

    Route::middleware('role:ps')->prefix('executive')->name('exec.')->group(function () {
        Route::get('dashboard', ExecutiveDashboardController::class)->name('dashboard');
    });

    Route::middleware('role:commissioner|secretary')->prefix('department')->name('dept.')->group(function () {
        Route::get('dashboard', DepartmentDashboardController::class)->name('dashboard');
    });

    Route::middleware(['role:officer|sysadmin', 'interface:officer'])->prefix('my')->name('officer.')->group(function () {
        Route::get('dashboard', OfficerDashboardController::class)->name('dashboard');
    });

    Route::prefix('secretary-office')->name('secretary.')->group(function () {
        Route::get('dashboard', SecretaryOfficeDashboardController::class)->name('dashboard');
        Route::post('schedule', [SecretaryOfficeDashboardController::class, 'storeSchedule'])->name('schedule.store');
        Route::delete('schedule/{scheduleItem}', [SecretaryOfficeDashboardController::class, 'destroySchedule'])->name('schedule.destroy');
    });

    Route::middleware('role:sysadmin|ps|clerk|commissioner|secretary')->group(function () {
        Route::get('officer-lookup', OfficerLookupController::class)->name('lookup.index');
    });

    // Staff performance: oversight roles only (PerformanceAccess). Anyone
    // else reaching the URL is sent back to their dashboard, not an error.
    Route::middleware('allowed:performance.view-staff')->group(function () {
        Route::get('officer-performance', [OfficerPerformanceController::class, 'index'])->name('performance.index');
        Route::get('officer-performance/{user}', [OfficerPerformanceController::class, 'show'])->name('performance.show');
    });

    // Annotation feed is safe for every authenticated role because the
    // controller derives its task IDs exclusively through TaskScope.
    Route::get('correspondence', CorrespondenceController::class)->middleware('interface:officer')->name('correspondence.index');

    // Reports: everyone sees their own performance; the data inside is
    // scoped per viewer by PerformanceAccess and TaskScope.
    Route::middleware('allowed:reports.view')->group(function () {
        Route::get('reports', [ReportController::class, 'index'])->name('reports.index');
        Route::get('reports/export', [ReportController::class, 'export'])->name('reports.export');
    });
    Route::middleware('allowed:performance.view-staff')->group(function () {
        Route::get('reports/staff-export', [ReportController::class, 'staffExport'])->name('reports.staff-export');
    });
});

require __DIR__.'/auth.php';
