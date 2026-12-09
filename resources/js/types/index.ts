export interface AuthUser {
    id: number;
    username: string;
    full_name: string;
    first_name: string;
    initials: string;
    title: string | null;
    role: string;
    role_label: string;
    permissions: string[];
    department: {
        id: number;
        name: string;
        code: string;
    } | null;
    office_attachment: {
        id: number;
        official_job_title: string;
        supervisor_name: string | null;
        supervisor_title: string | null;
        office_name: string | null;
        delegated_permissions: string[];
    } | null;
    force_password_change: boolean;
    two_factor_enabled: boolean;
    /** Current interface: navigation only, never an access check. */
    work_mode: InterfaceKey;
    can_switch_work_mode: boolean;
    /** Interfaces this user may switch between; empty for single-interface users. */
    interfaces?: InterfaceOption[];
}

export type InterfaceKey = 'administration' | 'officer';

export interface InterfaceOption {
    key: InterfaceKey;
    label: string;
    href: string;
    current: boolean;
}

export interface NavItemData {
    key: string;
    label: string;
    icon: string;
    tone: 'blue' | 'cyan' | 'purple' | 'orange' | 'pink' | 'green' | 'amber' | 'slate';
    href: string;
    active: boolean;
}

export interface NotificationItem {
    id: number;
    type: string;
    category: string | null;
    message: string;
    detail: string | null;
    is_read: boolean;
    time_label: string;
    task_id: number | null;
    mail_id: number | null;
    action_url: string | null;
    sensitive: boolean;
}

export interface SharedData {
    impersonation?: { user_name: string; expires_at: string } | null;
    /** Set while a delegate is acting for a principal. */
    acting?: { principal_id: number; principal_name: string; principal_title: string; delegate_name: string } | null;
    /** Principals the signed-in officer may record actions for. */
    actingPrincipals?: Array<{ id: number; name: string; title: string }>;
    /** e-Memo is switched on: the profile menu links to My signature. */
    ememoEnabled?: boolean;
    /** Basic-mode features available to the signed-in person. */
    basicFeatures?: {
        mail: boolean;
        ememo: boolean;
        /** Home-page Incoming/Outgoing Mail buttons: secretaries, registry and data-entry staff. */
        registryShortcuts?: boolean;
        /** The "Log Incoming" button: only for people allowed to record mail. */
        logIncoming?: boolean;
    } | null;
    /** Page abilities: links, cards and buttons render only when allowed. */
    can?: {
        /** Reports page (everyone: at least their own performance). */
        viewReports: boolean;
        /** Staff performance: Performance Monitor, staff table, drill-down (PS, Commissioners). */
        viewPerformance: boolean;
    } | null;
    /** Ministry branding from Settings, shown as the system name in headers. */
    branding?: {
        ministry_full_name: string;
        system_title: string;
        /** Release from config('app.version'); null while unset. */
        version?: string | null;
        user_guide_url?: string | null;
        helpdesk_url?: string | null;
        /** Settings → Home page image behind the home hero; null keeps the plain hero. */
        hero_image_url?: string | null;
        /** Settings → Dashboard pictures, by dashboard; null keeps the built-in drawing. */
        dashboard_images?: Record<string, string | null> | null;
    };
    name: string;
    auth: {
        user: AuthUser | null;
    };
    nav: NavItemData[];
    notifications: {
        unread_count: number;
        items: NotificationItem[];
    } | null;
    flash: {
        success: string | null;
        error: string | null;
        status: string | null;
        temp_credential: TempCredential | null;
        nonce: string | null;
    };
    [key: string]: unknown;
}

export interface TempCredential {
    name: string;
    username: string;
    password: string;
    context: 'created' | 'reset';
}

export interface TaskRow {
    id: number;
    reference: string;
    title: string;
    assigned_to_name: string;
    department_name: string;
    priority: string;
    priority_class: string;
    status: string;
    status_class: string;
    progress: number;
    progress_class: string;
    due_label: string;
    overdue: boolean;
    days_overdue_label: string;
    updated_at: string | null;
}

export interface TaskHistoryItem {
    id: number;
    action_type: string;
    status: string | null;
    note: string | null;
    origin_title: string | null;
    recipient_title: string | null;
    by: string;
    on_behalf_of: string | null;
    on_behalf_of_title: string | null;
    recorded_by?: string | null;
    when_label: string;
    /** ISO time: orders the merged history timeline. */
    at?: string | null;
}

export interface TaskAnnotation {
    id: number;
    author: string;
    author_role: string | null;
    text: string | null;
    origin_title: string | null;
    recipient_title: string | null;
    recorded_by?: string | null;
    when_label: string;
    at?: string | null;
}

export interface TaskEvidence {
    id: number;
    filename: string;
    source_type: 'file' | 'link';
    mime_type: string;
    size_label: string;
    external_url: string | null;
    preview_kind: 'pdf' | 'image' | 'video' | 'document' | 'link' | 'none';
    preview_url: string | null;
    uploaded_by: string;
    when_label: string;
    download_url: string;
}

export interface TaskDetail extends TaskRow {
    description: string;
    status_value: string;
    assigned_by_name: string;
    assigned_to_user_id: number | null;
    assignment_target_type: 'individual' | 'multiple' | 'office' | 'department';
    assignment_target_label: string;
    department_support: {
        department_name: string;
        current_officer_name: string;
        secretary_name: string;
    } | null;
    viewing_status: 'Not Viewed' | 'Viewed' | 'In Progress' | 'Completed' | 'Returned' | 'Reassigned' | 'Cancelled' | 'Overdue';
    first_viewed_at: string | null;
    first_viewed_by: string | null;
    recipient_views: Array<{
        user_id: number;
        name: string;
        title: string | null;
        first_viewed_at: string;
        latest_viewed_at: string;
        view_count: number;
    }>;
    active_assignees: Array<{
        user_id: number;
        name: string;
        title: string | null;
        assigned_at: string;
    }>;
    ownership: {
        creator: string;
        owner: string;
        current_assignee: string;
        responsible_officer: string;
        current_reviewer: string | null;
        final_approver: string | null;
    };
    execution_status: string;
    review_status: string;
    approval_status: string;
    workflow_route: Array<{
        id: number;
        sequence: number;
        sender_name: string;
        recipient_name: string;
        recipient_inactive: boolean;
        position_name: string | null;
        progress?: number;
        office_name?: string | null;
        department_name?: string | null;
        division_name?: string | null;
        role_name: string | null;
        status: string;
        status_value: string;
        instructions: string | null;
        assigned_at: string;
        due_at: string;
        submitted_at: string;
        reviewed_at: string;
        review_decision: string | null;
        reviewer_comments: string | null;
        is_skipped: boolean;
        is_current: boolean;
        is_direct: boolean;
    }>;
    withdrawal_history: Array<{
        id: number;
        previous_assignee: string;
        withdrawn_by: string;
        withdrawn_at: string;
        reason: string;
        comments: string | null;
        resolution: string | null;
        new_assignee: string | null;
        resolution_note: string | null;
        at?: string | null;
    }>;
    pending_submission: {
        id: number;
        note: string;
        submitted_by: string | null;
        submitted_by_title: string | null;
        submitted_at: string;
    } | null;
    review_history: Array<{
        id: number;
        decision: string;
        comments: string;
        reviewer: string;
        reviewer_title: string | null;
        when_label: string;
        at?: string | null;
    }>;
    initial_instruction: string | null;
    division_name: string | null;
    workstream_name: string | null;
    memo_origin?: { reference: string | null; subject: string; url: string } | null;
    mail_origin: {
        provenance?: import('@/components/ats/mail-provenance').MailProvenanceData;
        movement_timeline?: import('@/components/ats/mail-provenance').MailMovementEvent[];
        register_number: string;
        sender_name: string;
        recipient_name: string;
        correspondence_reference: string | null;
        received_date_label: string;
        details: string | null;
        attachment_count: number;
        attachments: Array<{ id: number; filename: string; size_label: string; download_url: string }>;
        /** Present only when the viewer is authorised to open the original correspondence. */
        mail_url: string | null;
        forwarding_record_number: string | null;
        forwarding_record_url: string | null;
    } | null;
    history: TaskHistoryItem[];
    annotations: TaskAnnotation[];
    evidence: TaskEvidence[];
    can_update_progress: boolean;
    can_annotate: boolean;
    can_delegate: boolean;
    can_submit: boolean;
    can_review: boolean;
    can_reassign: boolean;
    can_unassign: boolean;
    can_direct: boolean;
}

export interface SelectOption {
    value: string;
    label: string;
}

export interface PaginatedData<T> {
    data: T[];
    meta: {
        current_page: number;
        last_page: number;
        total: number;
    };
}
