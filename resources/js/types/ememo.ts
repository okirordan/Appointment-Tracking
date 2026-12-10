export interface Option<V = string> {
    value: V;
    label: string;
}

export interface Office {
    id: number;
    label: string;
    title?: string;
    unit?: string | null;
    /** Who holds it, briefly: "Moses Atuhereize – PITO". */
    officer?: string;
    /** Rank: a lower number is more senior. */
    level?: number;
    unit_id?: number | null;
}

/** Who must be Thru 1 on a memo going up: the writer's immediate senior, or an officer of these units ranked between them. */
export interface FirstThru {
    office: Office;
    level: number;
    below: number;
    units: number[];
}

export interface ThruStop {
    id: number;
    label: string;
    officer?: string;
    level?: number;
    unit_id?: number | null;
    required: boolean;
    source: 'line' | 'category' | 'submission' | 'manual';
}

export interface ThruSkip {
    position_id: number;
    label: string;
    reason: string;
}

export interface Labelled<V = string> {
    value: V;
    label: string;
}

export type TagValue = 'grey' | 'green' | 'orange' | 'red';

/** A file on a memo or a thread message, with what the in-app previewer needs. */
export interface PreviewableFile {
    id: number;
    name: string;
    size: string;
    extension: string;
    added_at: string | null;
    added_by?: string | null;
    download_url: string;
    preview: { kind: 'pdf' | 'image' | 'document' | 'sheet' | 'none'; url: string | null };
}

export interface MemoAttachmentItem extends PreviewableFile {
    added_by: string | null;
    remove_url: string | null;
}

export interface RouteStop {
    label: string;
    role: string;
    state: string;
    note: string | null;
    mark: string | null;
    rounds: number;
}

export interface MemoDetail {
    uuid: string;
    reference: string | null;
    type: Labelled & { heading: string };
    category: string | null;
    status: Labelled;
    tag: Labelled<TagValue>;
    priority: Labelled;
    action: Labelled;
    confidential: boolean;
    subject: string;
    body_html: string;
    date: string | null;
    due: string | null;
    closed_at: string | null;
    awaiting: string | null;
    /** Under the ministry's name: its postal address and, on internal memos only, the officer's department. */
    letterhead: { address: string | null; department: string | null };
    address: {
        to: string[];
        /** Top line first: the most senior Thru officer, down to Thru 1 just above FROM. */
        thru: ThruLine[];
        cc: string[];
        from: string | null;
        from_parts: { name: string | null; role: string | null };
    };
    version: number;
    revision: { version: number; date: string | null } | null;
    versions: { version: number; subject: string; body_html: string; attachments: string[]; submitted_by: string; submitted_at: string | null }[];
    signature: {
        mode: 'own' | 'for' | null;
        office: string | null;
        signed_by: string | null;
        signed_for: string | null;
        signed_at: string | null;
        image_url: string | null;
        statement: string;
    } | null;
    attachments: MemoAttachmentItem[];
    route: RouteStop[];
    tracker: MemoTracker;
    endorsements: MemoEndorsementItem[];
    /** The offices the memo passed through, in order. */
    flow: string[];
    submitted: { name: string | null; role: string | null; target: string; when: string | null } | null;
    specimen: Specimen;
    return_targets: { previous: string | null; originator: string } | null;
    /** How a closed memo ended, with the final signed minute. */
    outcome: MemoOutcome | null;
    /** The clarification the memo is away for. */
    clarification: { asker: string; asked: string; question: string | null; when: string | null } | null;
    /** Officers who have already acted on the memo, whom the holder may ask. */
    clarify_targets: Option[];
    phrases: string[];
    clocks: { office: string; kind: string; due: string | null; state: string; tag: Labelled<TagValue> }[];
    history: {
        sequence: number;
        event: string;
        actor: string;
        post: string | null;
        version: number | null;
        when: string | null;
        detail: string | null;
    }[];
    parent: { uuid: string; reference: string } | null;
    lock_version: number;
    thread: MemoThread | null;
    personal: { flagged: boolean; bring_up: { on: string; reason: string; note: string | null } | null };
    minute_options: { phrases: Option<number>[]; actions: Option[]; default_due_on: string } | null;
    tasks: { reference: string; title: string; status: string; progress: number; due: string | null; url: string | null }[];
    can: Record<
        | 'edit'
        | 'discard'
        | 'send_for_review'
        | 'return_to_drafter'
        | 'dispatch'
        | 'endorse'
        | 'return'
        | 'forward'
        | 'recall'
        | 'copy'
        | 'print'
        | 'message'
        | 'minute'
        | 'task'
        | 'bring_up'
        | 'flag'
        | 'decide'
        | 'minister_decision'
        | 'gateway'
        | 'acknowledge'
        | 'coverage'
        | 'close'
        | 'reopen'
        | 'receive'
        | 'clarify'
        | 'clarify_reply'
        | 'clarify_withdraw'
        | 'link_file'
        | 'registry_file',
        boolean
    >;
    subject_file: { id: number; code: string; title: string; folio: number | null } | null;
    subject_files: Option<number>[];
    decisions: MemoDecisionItem[];
    decision_outcomes: Option[];
    acknowledgement: { mine_pending: boolean; acknowledged: number; addressed: number; coverage_url: string | null } | null;
    gateway: { unit: string | null; due: string | null; advisers: { office: string; state: string }[] } | null;
    flagged_urgent: boolean;
    close_blockers: string[];
    /** BR-17: closing is allowed, but the memo has no folio yet. */
    unfiled_warning?: string | null;
    /** Scanned in by Records: the reference and date on the paper original. */
    paper?: { reference: string | null; date: string | null } | null;
    disposed_at?: string | null;
}

export interface ThruLine {
    label: string;
    officer: string;
    /** Beside the officer once they have acted. */
    minute: { name: string; comment: string | null; signature_url: string | null; status: string } | null;
}

export interface MemoOutcome {
    decision: string | null;
    tone: 'good' | 'bad' | 'neutral';
    office: string | null;
    name: string | null;
    comment: string | null;
    when: string | null;
    signature_url: string | null;
    returned_to: string | null;
    received: { by: string | null; when: string | null } | null;
    /** The viewer is a Thru officer and gets the outcome for information. */
    copy: boolean;
}

export interface MemoTracker {
    steps: { label: string; role: string; state: string; mark: string | null; rounds: number }[];
    holder: { label: string; since: string | null; for: string | null } | null;
}

/** One signed, dated minute on the memo. Append-only: never edited after it is written. */
export interface MemoEndorsementItem {
    id: number;
    /** A signed minute, one from before minutes were signed, or a Thru officer's comment in the thread. */
    source: 'minute' | 'history' | 'thread';
    sequence: number;
    title: string;
    /** The role as shown beside the name: SITO, C/LEIT. */
    short_title?: string | null;
    name: string;
    role: string;
    action: { value: string; label: string; tone: 'good' | 'bad' | 'warn' | 'neutral'; text: string };
    target: string | null;
    comment: string | null;
    when: string | null;
    version: number;
    signature_url: string | null;
    /** Said in place of a signature. */
    signature_note: string | null;
}

export interface MemoDecisionItem {
    for: string;
    outcome: Labelled;
    note: string | null;
    decided_by: string;
    office: string | null;
    recorded_by: string | null;
    when: string | null;
}

export interface CoverageData {
    addressed: number;
    acknowledged: number;
    pending: number;
    percent: number;
    offices: { office: string; role: string; acknowledged: boolean; by: string | null; when: string | null }[];
}

export interface DraftData {
    uuid: string;
    status: string;
    lock_version: number;
    type: string;
    custom_type: string | null;
    category_id: number | null;
    letterhead_id: number | null;
    template_id: number | null;
    from_position_id: number | null;
    priority: string;
    action_required: string;
    confidential: boolean;
    allow_cc_comment: boolean;
    require_acknowledgement: boolean;
    requested_due_on: string | null;
    subject_file_id: number | null;
    subject: string;
    body_html: string;
    to: Office[];
    thru: Office[];
    cc: Office[];
    thru_skips: ThruSkip[];
    saved_at: string | null;
}

export interface MemoRow {
    uuid: string;
    url: string;
    reference: string | null;
    subject: string;
    from: string | null;
    type: string;
    status: Labelled;
    tag: Labelled<TagValue>;
    priority: Labelled;
    confidential: boolean;
    date: string | null;
    due: string | null;
    with?: string | null;
    attachments?: number;
    unread?: boolean;
    flagged?: boolean;
    paused?: boolean;
    bring_up_on?: string | null;
    days?: number | null;
    waiting_days?: number | null;
    when?: MemoWhen | null;
}

/** When a memo in a list was received, sent, saved or closed, in the ministry's time zone. */
export interface MemoWhen {
    label: 'Received' | 'Returned' | 'Sent' | 'Saved' | 'Closed';
    /** Today, Yesterday, or the full date. */
    day: string;
    date: string;
    time: string;
    iso: string;
    ago: string;
}

export interface RailFolder {
    key: string;
    label: string;
    primary: boolean;
    count: number | null;
    overdue?: boolean;
    url: string;
}

export interface ThreadMessage {
    id: number;
    kind: Labelled;
    author: string;
    office: string | null;
    acting: string | null;
    when: string | null;
    body: string;
    direct_to: string | null;
    quoted: string | null;
    corrects: number | null;
    corrected_by: number[];
    answers: number | null;
    answered: boolean | null;
    attachments: PreviewableFile[];
    minute: { action: string; due: string | null; to: string[]; task: string | null } | null;
}

export interface MemoThread {
    messages: ThreadMessage[];
    locked: boolean;
    can_post: boolean;
    kinds: Option[];
    direct_offices: { id: number; label: string }[];
    open_queries: Option<number>[];
    own_messages: Option<number>[];
}

/** The signed-in officer's specimen signature, as the sign and act dialogs need it. */
export interface Specimen {
    /** Why nothing can be signed from this session (Login As, or no own password yet). */
    blocked?: string | null;
    on_file: boolean;
    required: boolean;
    image_url: string | null;
    upload_url: string;
    store_url: string;
    /** How the one-time signing code reaches them: their masked contacts, their app, or (development only) this page. */
    code?: SigningCodeOptions;
}

export interface SigningCodeOptions {
    /** Their own confirmed contacts, masked, the preferred one first. */
    destinations: { id: string; channel: 'email' | 'phone'; label: string }[];
    app: boolean;
    shown: boolean;
    setup_url: string;
    contacts_url: string;
}

/** The server's answer to a request for a signing code. The code itself is included in development only. */
export interface SigningCodeSent {
    sent_to: string | null;
    minutes: number;
    resend_seconds: number;
    code?: string;
}
