import { AttachmentCards } from '@/components/ememo/attachment-viewer';
import EMemoLayout from '@/components/ememo/layout';
import OfficePicker from '@/components/ememo/office-picker';
import RichTextEditor from '@/components/ememo/rich-text-editor';
import SignDialog from '@/components/ememo/sign-dialog';
import ThruRows, { thruRow, type ThruRow } from '@/components/ememo/thru-rows';
import { Save, Send, Trash2, UploadCloud } from '@/components/icons';
import { useConfirm } from '@/hooks/use-confirm';
import { csrfHeaders } from '@/lib/csrf';
import { canBeFirst, chainThru, lineToAdd, routeLine, subjectCounter, typeNote } from '@/lib/ememo';
import { pushToast } from '@/lib/toast';
import { cn } from '@/lib/utils';
import type { DraftData, FirstThru, MemoDetail, Office, Option, Specimen, ThruStop } from '@/types/ememo';
import { router, usePage } from '@inertiajs/react';
import { useCallback, useEffect, useMemo, useRef, useState, type ChangeEvent } from 'react';

interface Props {
    specimen: Specimen;
    draft: DraftData | null;
    detail: MemoDetail | null;
    options: {
        types: Option[];
        priorities: (Option & { days: number })[];
        actions: Option[];
        categories: (Option<number> & { default_action: string | null })[];
        letterheads: Option<number>[];
        templates: (Option<number> & { type: string | null; category_id: number | null; body_html: string })[];
        from: (Option<number> & { mine: boolean; holder: string | null })[];
        subject_files: Option<number>[];
    };
    limits: { subject: number; attachment_kb: number; attachment_types: string[] };
    author: { name: string; role: string | null };
}

interface FormState {
    type: string;
    custom_type: string;
    category_id: number | null;
    letterhead_id: number | null;
    template_id: number | null;
    from_position_id: number | null;
    priority: string;
    action_required: string;
    confidential: boolean;
    allow_cc_comment: boolean;
    require_acknowledgement: boolean;
    requested_due_on: string;
    subject_file_id: number | null;
    subject: string;
    body_html: string;
    to: Office[];
    cc: Office[];
}

interface Saved {
    uuid: string;
    lock_version: number;
    saved_at: string | null;
}

type Errors = Record<string, string>;

/** Today in the browser's calendar, for the due-date picker's minimum. */
// Errors shown beside a form field; anything else from a submission is shown in the sign dialog.
const FORM_FIELDS = [
    'type',
    'custom_type',
    'category_id',
    'from_position_id',
    'to',
    'thru',
    'cc',
    'subject',
    'body_html',
    'requested_due_on',
    'subject_file_id',
    'file',
];
const SIGN_FIELDS = ['credential', 'confirm', 'signature'];

function todayIso(): string {
    const now = new Date();
    return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`;
}

export default function Compose({ draft, detail, options, limits, author, specimen }: Props) {
    const confirm = useConfirm();
    const pageErrors = usePage().props.errors as Errors;
    const [form, setForm] = useState<FormState>(() => ({
        type: draft?.type ?? 'internal_memo',
        custom_type: draft?.custom_type ?? '',
        category_id: draft?.category_id ?? null,
        letterhead_id: draft?.letterhead_id ?? null,
        template_id: draft?.template_id ?? null,
        from_position_id: draft?.from_position_id ?? options.from.find((office) => office.mine)?.value ?? options.from[0]?.value ?? null,
        priority: draft?.priority ?? 'normal',
        action_required: draft?.action_required ?? 'for_action',
        confidential: draft?.confidential ?? false,
        allow_cc_comment: draft?.allow_cc_comment ?? false,
        require_acknowledgement: draft?.require_acknowledgement ?? true,
        requested_due_on: draft?.requested_due_on ?? '',
        subject_file_id: draft?.subject_file_id ?? null,
        subject: draft?.subject ?? '',
        body_html: draft?.body_html ?? '',
        to: draft?.to ?? [],
        cc: draft?.cc ?? [],
    }));
    // One Thru row by default; each row holds one officer.
    const [thruRows, setThruRows] = useState<ThruRow[]>(() =>
        draft?.thru && draft.thru.length > 0 ? draft.thru.map((office) => thruRow(office)) : [thruRow()],
    );
    const manualThru = useMemo(() => thruRows.map((row) => row.office).filter((office): office is Office => office !== null), [thruRows]);
    const [suggestion, setSuggestion] = useState<{ thru: ThruStop[]; first?: FirstThru | null; gateway: string | null; due: string | null }>({
        thru: [],
        gateway: null,
        due: null,
    });
    const [saved, setSaved] = useState<Saved | null>(draft ? { uuid: draft.uuid, lock_version: draft.lock_version, saved_at: draft.saved_at } : null);
    const [saving, setSaving] = useState(false);
    const [errors, setErrors] = useState<Errors>({});
    const [signing, setSigning] = useState(false);
    const [processing, setProcessing] = useState(false);
    const fileInput = useRef<HTMLInputElement>(null);
    const initial = useRef(true);
    const savedRef = useRef(saved);
    savedRef.current = saved;

    const allErrors: Errors = { ...pageErrors, ...errors };
    // The officers the originator chose, in climbing order: their immediate senior first, the highest rank last.
    const first = suggestion.first ?? null;
    const thru = useMemo(() => chainThru(suggestion.thru, manualThru, first), [suggestion.thru, manualThru, first]);
    const seniorMissing = first !== null && thru.some((stop) => !stop.required) && !thru.some((stop) => canBeFirst(stop, first));
    const lineSuggestion = useMemo(() => lineToAdd(suggestion.thru, thru), [suggestion.thru, thru]);
    const route_ = routeLine(thru, form.to);
    // A returned memo is revised before resubmission: its route stays as submitted.
    const revising = detail?.status.value === 'returned';
    const fromOption = options.from.find((office) => office.value === form.from_position_id) ?? null;
    const fromLabel = fromOption?.label ?? null;
    // FROM is always the writer: their own office (substantive post first), never chosen from a list of others.
    useEffect(() => {
        if (options.from.some((office) => office.value === form.from_position_id)) return;
        // Someone who holds no office writes as themselves, so there is no office to send.
        const own = options.from[0]?.value ?? null;
        if (own !== form.from_position_id) set('from_position_id', own);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [form.from_position_id]);
    const counter = subjectCounter(form.subject, limits.subject);
    const note = typeNote(form.type);
    const set = <K extends keyof FormState>(key: K, value: FormState[K]) => setForm((current) => ({ ...current, [key]: value }));

    const payload = useMemo(
        () => ({
            ...form,
            requested_due_on: form.requested_due_on || null,
            to: form.to.map((office) => office.id),
            cc: form.confidential ? [] : form.cc.map((office) => office.id),
            thru: thru.map((stop) => stop.id),
        }),
        [form, thru],
    );

    // Thru suggestion, gateway and due date follow the address block (FR-3.2).
    useEffect(() => {
        const params = new URLSearchParams();
        if (form.from_position_id) params.set('from', String(form.from_position_id));
        form.to.forEach((office) => params.append('to[]', String(office.id)));
        if (form.category_id) params.set('category', String(form.category_id));
        params.set('type', form.type);
        params.set('priority', form.priority);
        params.set('confidential', form.confidential ? '1' : '0');
        const controller = new AbortController();
        fetch(`${route('ememo.routing.suggest')}?${params}`, {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
            signal: controller.signal,
        })
            .then((response) => (response.ok ? response.json() : null))
            .then((data) => {
                if (!data) return;
                setSuggestion(data);
            })
            .catch(() => undefined);
        return () => controller.abort();
    }, [form.from_position_id, form.to, form.category_id, form.type, form.priority, form.confidential]);

    // Thru 1 starts as the writer's immediate senior, until they change the Thru officers themselves.
    const ownThru = useRef(draft !== null);
    const seniorId = first?.office.id ?? null;
    useEffect(() => {
        if (ownThru.current) return;
        setThruRows([thruRow(first?.office ?? null)]);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [seniorId]);
    const changeThru: typeof setThruRows = (next) => {
        ownThru.current = true;
        setThruRows(next);
    };

    // Saves run one at a time: an autosave still in flight when the person
    // presses Save or Sign would otherwise race it and fail on the version check.
    const inFlight = useRef<Promise<Saved | null> | null>(null);
    const autosaveTimer = useRef<number | null>(null);
    const save = useCallback(
        (mode: 'auto' | 'manual'): Promise<Saved | null> => {
            if (mode === 'manual' && autosaveTimer.current !== null) {
                window.clearTimeout(autosaveTimer.current);
                autosaveTimer.current = null;
            }
            const previous = inFlight.current;
            const run = (async () => {
                if (previous) await previous.catch(() => null);
                return saveNow(mode);
            })();
            inFlight.current = run;
            return run;
        },
        // eslint-disable-next-line react-hooks/exhaustive-deps
        [payload],
    );
    const saveNow = useCallback(
        async (mode: 'auto' | 'manual'): Promise<Saved | null> => {
            const current = savedRef.current;
            setSaving(true);
            try {
                const response = await fetch(current ? route('ememo.drafts.update', current.uuid) : route('ememo.drafts.store'), {
                    method: current ? 'PUT' : 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        ...csrfHeaders(),
                    },
                    credentials: 'same-origin',
                    body: JSON.stringify({ ...payload, lock_version: current?.lock_version }),
                });
                const data = await response.json().catch(() => ({}));
                if (response.status === 422) {
                    const next: Errors = {};
                    Object.entries((data.errors ?? {}) as Record<string, string[]>).forEach(
                        ([key, messages]) => (next[key.split('.')[0]] = messages[0]),
                    );
                    setErrors(next);
                    if (mode === 'manual') pushToast('error', 'Please check the highlighted fields.');
                    return null;
                }
                if (response.status === 409) {
                    setErrors({ memo: data.message });
                    pushToast('error', data.message);
                    return null;
                }
                if (!response.ok) {
                    if (mode === 'manual') pushToast('error', 'The draft could not be saved. Please try again.');
                    return null;
                }
                const next = { uuid: data.uuid, lock_version: data.lock_version, saved_at: data.saved_at };
                setErrors({});
                setSaved(next);
                savedRef.current = next;
                if (!current) window.history.replaceState(window.history.state, '', data.edit_url);
                return next;
            } catch {
                if (mode === 'manual') pushToast('error', 'A network error occurred. Your changes are still on this page.');
                return null;
            } finally {
                setSaving(false);
            }
        },
        [payload],
    );

    // FR-1.6: autosave a few seconds after the last change.
    const meaningful = form.subject.trim() !== '' || form.body_html !== '' || form.to.length > 0;
    const serialized = JSON.stringify(payload);
    useEffect(() => {
        if (initial.current) {
            initial.current = false;
            return;
        }
        if (!meaningful) return;
        const timer = window.setTimeout(() => {
            autosaveTimer.current = null;
            void save('auto');
        }, 3000);
        autosaveTimer.current = timer;
        return () => window.clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [serialized]);

    const onSaveDraft = async () => {
        if (await save('manual')) pushToast('success', 'Draft saved to your drafts.');
    };

    const onSign = async (credential: string) => {
        const result = await save('manual');
        if (!result) {
            setSigning(false);
            return;
        }
        setProcessing(true);
        router.post(
            route('ememo.dispatch', result.uuid),
            { credential, confirm: true, lock_version: result.lock_version },
            {
                preserveScroll: true,
                onError: (errs) => {
                    // Signing problems stay in the dialog; a field problem closes it so the field can be fixed.
                    const fields = Object.keys(errs).filter((key) => FORM_FIELDS.includes(key));
                    if (fields.length > 0) {
                        setSigning(false);
                        pushToast('error', 'Please check the highlighted fields.');
                    } else if (Object.keys(errs).some((key) => !SIGN_FIELDS.includes(key))) {
                        pushToast('error', 'The memo was not submitted. See the message in the dialog.');
                    }
                },
                onFinish: () => setProcessing(false),
            },
        );
    };

    const onDiscard = async () => {
        if (!saved) {
            router.visit(route('ememo.dashboard'));
            return;
        }
        const ok = await confirm({
            title: 'Discard this draft?',
            message: 'The draft and its attachments are removed. Nothing has been sent.',
            confirmLabel: 'Discard draft',
            variant: 'danger',
        });
        if (ok) router.delete(route('ememo.drafts.destroy', saved.uuid));
    };

    const [dragging, setDragging] = useState(false);
    const onAttach = (event: ChangeEvent<HTMLInputElement>) => {
        const files = Array.from(event.target.files ?? []);
        event.target.value = '';
        void attachFiles(files);
    };
    const attachFiles = async (files: File[]) => {
        for (const file of files) await attachFile(file);
    };
    const attachFile = async (file: File) => {
        if (file.size > limits.attachment_kb * 1024) {
            pushToast('error', `Each attachment can be up to ${Math.round(limits.attachment_kb / 1024)} MB.`);
            return;
        }
        const target = savedRef.current ?? (await save('manual'));
        if (!target) return;
        router.post(
            route('ememo.drafts.attachments.store', target.uuid),
            { file },
            { forceFormData: true, preserveScroll: true, preserveState: true, only: ['detail', 'flash', 'errors'] },
        );
    };

    // Stops a rule requires are shown in their place and cannot be removed; the rows are the officers chosen.
    const requiredIds = new Set(thru.filter((stop) => stop.required).map((stop) => stop.id));
    const editableRows = thruRows.filter((row) => row.office === null || !requiredIds.has(row.office.id));
    const addLine = (offices: Office[]) =>
        changeThru((current) => [...current.filter((row) => row.office !== null), ...offices.map((office) => thruRow(office))]);

    const attachments = detail?.attachments ?? [];

    return (
        <EMemoLayout title={draft ? 'Edit draft' : 'New memo'} active="ememo-create">
            <div className="em-page-head">
                <div>
                    <h1>{draft ? 'Edit draft' : 'New memo'}</h1>
                    <p className="em-sub">Find an office by its title. The officer who holds it is shown.</p>
                </div>
                <span className="em-pill" role="status" aria-live="polite">
                    {saving ? 'Saving…' : saved?.saved_at ? `Saved ${saved.saved_at}` : 'Not saved yet'}
                </span>
            </div>

            {allErrors.memo && (
                <div className="em-note em-note-bad" role="alert">
                    {allErrors.memo}
                </div>
            )}
            {revising && (
                <div className="em-note">
                    This memo was returned to you for revision. Revise the text and resubmit it: it keeps its date and reference ({detail?.reference}
                    ), becomes version {(detail?.version ?? 1) + 1}, and goes on along the same route.
                </div>
            )}

            <div className="em-compose">
                <form className="em-card em-form" onSubmit={(event) => event.preventDefault()} noValidate>
                    <fieldset>
                        <legend>Basics</legend>
                        <div className="em-grid">
                            <SelectField
                                id="em-type"
                                span={6}
                                label="Memo type"
                                required
                                value={form.type}
                                onChange={(value) => set('type', value)}
                                options={options.types}
                                error={allErrors.type}
                            />
                            {form.type === 'custom' && (
                                <div className="em-field em-span-6">
                                    <label htmlFor="em-custom-type">
                                        Your memo type <span className="em-req">*</span>
                                    </label>
                                    <input
                                        id="em-custom-type"
                                        type="text"
                                        maxLength={60}
                                        required
                                        value={form.custom_type}
                                        disabled={revising}
                                        placeholder="e.g. Travel request"
                                        aria-invalid={allErrors.custom_type ? true : undefined}
                                        aria-describedby={allErrors.custom_type ? 'em-custom-type-error' : undefined}
                                        onChange={(event) => set('custom_type', event.target.value)}
                                    />
                                    {allErrors.custom_type && (
                                        <span className="em-error" id="em-custom-type-error">
                                            {allErrors.custom_type}
                                        </span>
                                    )}
                                </div>
                            )}
                            <div className="em-field em-span-6">
                                <span className="em-label" id="em-author-label">
                                    From
                                </span>
                                <p className="em-static" aria-labelledby="em-author-label" aria-describedby="em-author-hint">
                                    <strong>{[author.name, author.role].filter(Boolean).join(' – ')}</strong>
                                </p>
                                <span className="em-hint" id="em-author-hint">
                                    {route_
                                        ? `Route: ${route_}. Each officer in the chain endorses it or returns it to you.`
                                        : 'This memo goes from you, through the officers you select below, to the addressee. Each officer in the chain endorses it or returns it to you.'}
                                </span>
                                {allErrors.from_position_id && <span className="em-error">{allErrors.from_position_id}</span>}
                            </div>
                        </div>
                    </fieldset>

                    <fieldset>
                        <legend>Recipients</legend>
                        <OfficePicker
                            id="em-to"
                            label={
                                <>
                                    To <span className="em-req">*</span>
                                </>
                            }
                            offices={form.to}
                            numbered
                            placeholder="Type an office title, e.g. C/HRM"
                            disabled={revising}
                            searchUrl={route('ememo.offices.search')}
                            exclude={[
                                ...(form.from_position_id ? [form.from_position_id] : []),
                                ...thru.map((stop) => stop.id),
                                ...form.cc.map((office) => office.id),
                            ]}
                            onAdd={(office) => set('to', [...form.to, office])}
                            onRemove={(id) =>
                                set(
                                    'to',
                                    form.to.filter((office) => office.id !== id),
                                )
                            }
                            error={allErrors.to}
                        />
                        <ThruRows
                            rows={editableRows}
                            onChange={changeThru}
                            locked={thru.filter((stop) => stop.required)}
                            first={first}
                            disabled={revising}
                            searchUrl={route('ememo.offices.search')}
                            exclude={[
                                ...(form.from_position_id ? [form.from_position_id] : []),
                                ...form.to.map((office) => office.id),
                                ...form.cc.map((office) => office.id),
                                ...requiredIds,
                            ]}
                            error={allErrors.thru}
                        />
                        {seniorMissing && !revising && (
                            <p className="em-note em-note-warn" role="status">
                                Thru 1 must be your immediate senior, {first.office.officer ?? first.office.label}.{' '}
                                <button type="button" className="em-link" onClick={() => addLine([first.office])}>
                                    Add them
                                </button>
                            </p>
                        )}
                        {lineSuggestion.length > 0 && !revising && (
                            <p className="em-hint em-line-add">
                                Your reporting line: {lineSuggestion.map((stop) => stop.label).join(' → ')}.{' '}
                                <button type="button" className="em-link" onClick={() => addLine(lineSuggestion)}>
                                    Add {lineSuggestion.length === 1 ? 'it' : 'them'} to the chain
                                </button>
                            </p>
                        )}
                        <OfficePicker
                            id="em-cc"
                            label="Cc"
                            offices={form.cc}
                            placeholder={form.confidential ? 'Not available for confidential memos' : 'Add a copied office'}
                            disabled={form.confidential || revising}
                            searchUrl={route('ememo.offices.search')}
                            exclude={[
                                ...(form.from_position_id ? [form.from_position_id] : []),
                                ...form.to.map((office) => office.id),
                                ...thru.map((stop) => stop.id),
                            ]}
                            onAdd={(office) => set('cc', [...form.cc, office])}
                            onRemove={(id) =>
                                set(
                                    'cc',
                                    form.cc.filter((office) => office.id !== id),
                                )
                            }
                            hint={form.confidential ? 'Confidential memos cannot be copied to other offices.' : undefined}
                            error={allErrors.cc}
                        />
                    </fieldset>

                    <fieldset>
                        <legend>Content</legend>
                        <div className="em-field">
                            <label htmlFor="em-subject">
                                Subject <span className="em-req">*</span>
                            </label>
                            <input
                                id="em-subject"
                                type="text"
                                value={form.subject}
                                maxLength={limits.subject}
                                aria-describedby="em-subject-count em-subject-error"
                                aria-invalid={allErrors.subject || counter.over ? true : undefined}
                                onChange={(event) => set('subject', event.target.value)}
                            />
                            <span className={cn('em-hint', counter.remaining <= 20 && 'em-hint-warn')} id="em-subject-count" aria-live="polite">
                                {counter.label}
                            </span>
                            <span className="em-error" id="em-subject-error">
                                {allErrors.subject}
                            </span>
                        </div>
                        <div className="em-field">
                            <span className="em-label" id="em-body-label">
                                Body <span className="em-req">*</span>
                            </span>
                            <RichTextEditor
                                id="em-body"
                                labelledBy="em-body-label"
                                describedBy="em-body-error"
                                value={form.body_html}
                                onChange={(html) => set('body_html', html)}
                                invalid={Boolean(allErrors.body_html)}
                            />
                            <span className="em-error" id="em-body-error">
                                {allErrors.body_html}
                            </span>
                        </div>
                        <div className="em-field">
                            <span className="em-label">Attachments</span>
                            <div className="em-attachments">
                                <AttachmentCards
                                    files={attachments}
                                    onRemove={(attachment) =>
                                        attachment.remove_url &&
                                        router.delete(attachment.remove_url, {
                                            preserveScroll: true,
                                            preserveState: true,
                                            only: ['detail', 'flash', 'errors'],
                                        })
                                    }
                                />
                                <div
                                    className={cn('em-drop', dragging && 'em-drop-active')}
                                    onDragOver={(event) => {
                                        event.preventDefault();
                                        setDragging(true);
                                    }}
                                    onDragLeave={() => setDragging(false)}
                                    onDrop={(event) => {
                                        event.preventDefault();
                                        setDragging(false);
                                        void attachFiles(Array.from(event.dataTransfer.files));
                                    }}
                                >
                                    <UploadCloud aria-hidden="true" />
                                    <span>
                                        Drag files here or{' '}
                                        <button type="button" className="em-link" onClick={() => fileInput.current?.click()}>
                                            browse
                                        </button>{' '}
                                        · up to {Math.round(limits.attachment_kb / 1024)} MB each
                                    </span>
                                </div>
                                <input
                                    ref={fileInput}
                                    type="file"
                                    multiple
                                    hidden
                                    accept={limits.attachment_types.map((type) => `.${type}`).join(',')}
                                    onChange={onAttach}
                                />
                                <span className="em-hint">PDF, Word, Excel, JPG or PNG.</span>
                                {allErrors.file && <span className="em-error">{allErrors.file}</span>}
                            </div>
                        </div>
                    </fieldset>

                    <fieldset>
                        <legend>Handling</legend>
                        <div className="em-grid">
                            <div className="em-field em-span-6">
                                <label htmlFor="em-due">Due date</label>
                                <input
                                    id="em-due"
                                    type="date"
                                    min={todayIso()}
                                    value={form.requested_due_on}
                                    onChange={(event) => set('requested_due_on', event.target.value)}
                                    aria-describedby="em-due-hint"
                                    aria-invalid={allErrors.requested_due_on ? true : undefined}
                                />
                                <span className="em-hint" id="em-due-hint">
                                    {form.requested_due_on
                                        ? 'The addressee’s clock runs to the close of business that day.'
                                        : suggestion.due
                                          ? `Standard turnaround: ${suggestion.due}, if sent today.`
                                          : 'Leave empty to use the standard turnaround.'}
                                </span>
                                {allErrors.requested_due_on && <span className="em-error">{allErrors.requested_due_on}</span>}
                            </div>
                        </div>
                        <div className="em-toggles">
                            <label className="em-switch">
                                <input
                                    type="checkbox"
                                    role="switch"
                                    checked={form.confidential}
                                    onChange={(event) => set('confidential', event.target.checked)}
                                />
                                <span>Confidential</span>
                            </label>
                            <label className="em-switch">
                                <input
                                    type="checkbox"
                                    role="switch"
                                    checked={form.allow_cc_comment}
                                    disabled={form.confidential || revising}
                                    onChange={(event) => set('allow_cc_comment', event.target.checked)}
                                />
                                <span>Allow Cc offices to comment</span>
                            </label>
                            {form.type === 'circular' && (
                                <label className="em-switch">
                                    <input
                                        type="checkbox"
                                        role="switch"
                                        checked={form.require_acknowledgement}
                                        onChange={(event) => set('require_acknowledgement', event.target.checked)}
                                    />
                                    <span>Require acknowledgement from each office</span>
                                </label>
                            )}
                        </div>
                        {note && <div className="em-note">{note}</div>}
                        {form.confidential && (
                            <div className="em-note">
                                Confidential memos skip the Office of the PS and are visible only to the offices named on them.
                            </div>
                        )}
                    </fieldset>

                    <div className="em-form-actions">
                        <button type="button" className="em-btn em-btn-danger" onClick={() => void onDiscard()}>
                            <Trash2 aria-hidden="true" /> Discard
                        </button>
                        <div className="em-actions">
                            <button type="button" className="em-btn" onClick={() => void onSaveDraft()} disabled={saving}>
                                <Save aria-hidden="true" /> Save draft
                            </button>
                            <button type="button" className="em-btn em-btn-primary" onClick={() => setSigning(true)} disabled={processing}>
                                <Send aria-hidden="true" /> {revising ? 'Resubmit' : 'Submit memo'}
                            </button>
                        </div>
                    </div>
                </form>
            </div>

            {signing && (
                <SignDialog
                    office={fromLabel}
                    error={pageErrors.credential}
                    confirmError={pageErrors.confirm}
                    specimen={specimen}
                    reload={['specimen']}
                    signatureError={pageErrors.signature}
                    problems={Object.entries(pageErrors)
                        .filter(([key]) => !FORM_FIELDS.includes(key) && !SIGN_FIELDS.includes(key))
                        .map(([, message]) => message)}
                    processing={processing}
                    onCancel={() => setSigning(false)}
                    onSign={(credential) => void onSign(credential)}
                    memoForCode={async () => (await save('manual'))?.uuid ?? null}
                    onNotReady={(errs) => {
                        // A field to fix: back to the form, with the field highlighted.
                        if (!Object.keys(errs).some((key) => FORM_FIELDS.includes(key))) return false;
                        setErrors(errs);
                        setSigning(false);
                        pushToast('error', 'Please check the highlighted fields.');
                        return true;
                    }}
                />
            )}
        </EMemoLayout>
    );
}

function SelectField({
    id,
    label,
    value,
    onChange,
    options,
    required,
    empty,
    error,
    span = 3,
}: {
    id: string;
    label: string;
    value: string | number;
    onChange: (value: string) => void;
    options: Option<string | number>[];
    required?: boolean;
    empty?: string;
    error?: string;
    span?: 3 | 6;
}) {
    return (
        <div className={cn('em-field', span === 6 ? 'em-span-6' : 'em-span-3')}>
            <label htmlFor={id}>
                {label} {required && <span className="em-req">*</span>}
            </label>
            <select
                id={id}
                value={value}
                onChange={(event) => onChange(event.target.value)}
                aria-invalid={error ? true : undefined}
                aria-describedby={error ? `${id}-error` : undefined}
            >
                {empty !== undefined && <option value="">{empty}</option>}
                {options.map((option) => (
                    <option key={option.value} value={option.value}>
                        {option.label}
                    </option>
                ))}
            </select>
            {error && (
                <span className="em-error" id={`${id}-error`}>
                    {error}
                </span>
            )}
        </div>
    );
}
