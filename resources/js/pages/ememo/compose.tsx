import Modal from '@/components/ats/modal';
import EMemoLayout from '@/components/ememo/layout';
import OfficePicker from '@/components/ememo/office-picker';
import RichTextEditor from '@/components/ememo/rich-text-editor';
import SignDialog from '@/components/ememo/sign-dialog';
import { ArrowDown, Paperclip, Save, Send, Trash2, UploadCloud } from '@/components/icons';
import { useConfirm } from '@/hooks/use-confirm';
import { csrfHeaders } from '@/lib/csrf';
import { mergeThru, missingSkipReasons, pruneSkips, routePreview, subjectCounter, typeNote } from '@/lib/ememo';
import { pushToast } from '@/lib/toast';
import { cn } from '@/lib/utils';
import type { DraftData, MemoDetail, Office, Option, ThruSkip, ThruStop } from '@/types/ememo';
import { router, usePage } from '@inertiajs/react';
import { useCallback, useEffect, useMemo, useRef, useState, type ChangeEvent } from 'react';

interface Props {
    draft: DraftData | null;
    detail: MemoDetail | null;
    options: {
        types: Option[];
        priorities: (Option & { days: number })[];
        actions: Option[];
        categories: (Option<number> & { default_action: string | null })[];
        letterheads: Option<number>[];
        templates: (Option<number> & { type: string | null; category_id: number | null; body_html: string })[];
        from: (Option<number> & { mine: boolean })[];
        subject_files: Option<number>[];
    };
    limits: { subject: number; attachment_kb: number; attachment_types: string[] };
}

interface FormState {
    type: string;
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

/** The prototype's words on the route preview pills. */
const ROUTE_ROLE: Record<string, string> = { Signs: 'sign', Thru: 'Thru', Gateway: 'gateway', Decides: 'decision', Receives: 'receives' };

/** Today in the browser's calendar, for the due-date picker's minimum. */
function todayIso(): string {
    const now = new Date();
    return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`;
}

export default function Compose({ draft, detail, options, limits }: Props) {
    const confirm = useConfirm();
    const pageErrors = usePage().props.errors as Errors;
    const [form, setForm] = useState<FormState>(() => ({
        type: draft?.type ?? 'internal_memo',
        category_id: draft?.category_id ?? null,
        letterhead_id: draft?.letterhead_id ?? null,
        template_id: draft?.template_id ?? null,
        from_position_id: draft?.from_position_id ?? options.from.find((office) => office.mine)?.value ?? options.from[0]?.value ?? null,
        priority: draft?.priority ?? 'normal',
        action_required: draft?.action_required ?? 'for_information',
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
    const [manualThru, setManualThru] = useState<Office[]>(draft?.thru ?? []);
    const [skips, setSkips] = useState<ThruSkip[]>(draft?.thru_skips ?? []);
    const [suggestion, setSuggestion] = useState<{ thru: ThruStop[]; gateway: string | null; due: string | null }>({
        thru: [],
        gateway: null,
        due: null,
    });
    const [saved, setSaved] = useState<Saved | null>(draft ? { uuid: draft.uuid, lock_version: draft.lock_version, saved_at: draft.saved_at } : null);
    const [saving, setSaving] = useState(false);
    const [errors, setErrors] = useState<Errors>({});
    const [skipping, setSkipping] = useState<ThruStop | null>(null);
    const [signing, setSigning] = useState(false);
    const [processing, setProcessing] = useState(false);
    const fileInput = useRef<HTMLInputElement>(null);
    const initial = useRef(true);
    const savedRef = useRef(saved);
    savedRef.current = saved;

    const allErrors: Errors = { ...pageErrors, ...errors };
    const thru = useMemo(() => mergeThru(suggestion.thru, manualThru, skips), [suggestion.thru, manualThru, skips]);
    const fromOption = options.from.find((office) => office.value === form.from_position_id) ?? null;
    const fromLabel = fromOption ? fromOption.label.replace(/ \((my office|for review and signature)\)$/, '') : null;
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
            thru_skips: skips.map((skip) => ({ position_id: skip.position_id, reason: skip.reason })),
        }),
        [form, thru, skips],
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
                setSkips((current) => pruneSkips(current, data.thru));
            })
            .catch(() => undefined);
        return () => controller.abort();
    }, [form.from_position_id, form.to, form.category_id, form.type, form.priority, form.confidential]);

    const save = useCallback(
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
        const timer = window.setTimeout(() => void save('auto'), 3000);
        return () => window.clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [serialized]);

    const onSaveDraft = async () => {
        if (await save('manual')) pushToast('success', 'Draft saved to your drafts.');
    };

    const checkSkips = () => {
        const missing = missingSkipReasons(skips);
        if (missing.length > 0) {
            setErrors((current) => ({ ...current, thru_skips: `Give a reason for removing ${missing[0].label} (BR-02).` }));
            return false;
        }
        return true;
    };

    const onSendForReview = async () => {
        if (!checkSkips()) return;
        const result = await save('manual');
        if (!result) return;
        setProcessing(true);
        router.post(route('ememo.drafts.review', result.uuid), {}, { onFinish: () => setProcessing(false) });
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
                    if (!errs.credential && !errs.confirm) setSigning(false);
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

    const onTemplate = async (value: string) => {
        const template = options.templates.find((item) => String(item.value) === value) ?? null;
        set('template_id', template?.value ?? null);
        if (!template) return;
        if (
            form.body_html !== '' &&
            !(await confirm({
                title: 'Replace the body?',
                message: `Use the “${template.label}” template in place of the current text?`,
                confirmLabel: 'Use template',
            }))
        )
            return;
        setForm((current) => ({
            ...current,
            body_html: template.body_html,
            category_id: template.category_id ?? current.category_id,
            template_id: template.value,
        }));
    };

    const removeThru = (id: number) => {
        const stop = thru.find((item) => item.id === id);
        if (!stop || stop.required) return;
        if (stop.source === 'manual') setManualThru((current) => current.filter((office) => office.id !== id));
        else setSkipping(stop);
    };

    const canSign = fromOption?.mine ?? false;
    const attachments = detail?.attachments ?? [];
    const preview = routePreview({ from: fromLabel, thru, gateway: suggestion.gateway, to: form.to, action: form.action_required });

    return (
        <EMemoLayout title={draft ? 'Edit draft' : 'New memo'} active="ememo-create">
            <div className="em-page-head">
                <div>
                    <h1>{draft ? 'Edit draft' : 'New memo'}</h1>
                    <p className="em-sub">Address offices by title, not by name.</p>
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
            {detail?.status.value === 'under_review' && (
                <div className="em-note">
                    You are reviewing this draft as the signatory office. Edit it, then sign and send, or return it to the drafter from the memo page.
                </div>
            )}

            <div className="em-compose">
                <form className="em-card em-form" onSubmit={(event) => event.preventDefault()} noValidate>
                    <fieldset>
                        <legend>Basics</legend>
                        <div className="em-grid">
                            <SelectField
                                id="em-type"
                                label="Memo type"
                                required
                                value={form.type}
                                onChange={(value) => set('type', value)}
                                options={options.types}
                                error={allErrors.type}
                            />
                            <SelectField
                                id="em-category"
                                label="Category"
                                value={form.category_id ?? ''}
                                onChange={(value) => {
                                    const category = options.categories.find((item) => String(item.value) === value);
                                    setForm((current) => ({
                                        ...current,
                                        category_id: category?.value ?? null,
                                        action_required: category?.default_action ?? current.action_required,
                                    }));
                                }}
                                options={options.categories}
                                empty="No category"
                            />
                            <SelectField
                                id="em-letterhead"
                                label="Letterhead"
                                value={form.letterhead_id ?? ''}
                                onChange={(value) => set('letterhead_id', value ? Number(value) : null)}
                                options={options.letterheads}
                                empty="Ministry letterhead"
                            />
                            <SelectField
                                id="em-template"
                                label="Template"
                                value={form.template_id ?? ''}
                                onChange={(value) => void onTemplate(value)}
                                options={options.templates}
                                empty="No template"
                            />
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
                        <OfficePicker
                            id="em-thru"
                            label="Thru"
                            offices={thru.map((stop) => ({ id: stop.id, label: stop.label, locked: stop.required, tone: 'thru' as const }))}
                            numbered
                            placeholder="Add a Thru office"
                            searchUrl={route('ememo.offices.search')}
                            exclude={[
                                ...(form.from_position_id ? [form.from_position_id] : []),
                                ...form.to.map((office) => office.id),
                                ...form.cc.map((office) => office.id),
                            ]}
                            onAdd={(office) => {
                                setSkips((current) => current.filter((skip) => skip.position_id !== office.id));
                                setManualThru((current) => [...current, office]);
                            }}
                            onRemove={removeThru}
                            hint="Suggested from your reporting line. Removing a suggested office needs a reason, which that office can see."
                            error={allErrors.thru ?? allErrors.thru_skips}
                        />
                        {skips.length > 0 && (
                            <ul className="em-skips" aria-label="Thru offices removed">
                                {skips.map((skip) => (
                                    <li key={skip.position_id}>
                                        <span>
                                            Removed <b>{skip.label}</b>: {skip.reason || <em>reason needed</em>}
                                        </span>
                                        <button
                                            type="button"
                                            className="em-link"
                                            onClick={() => setSkips((current) => current.filter((item) => item.position_id !== skip.position_id))}
                                        >
                                            Put back
                                        </button>
                                    </li>
                                ))}
                            </ul>
                        )}
                        <div className="em-grid">
                            <div className="em-span-8">
                                <OfficePicker
                                    id="em-cc"
                                    label="Cc"
                                    offices={form.cc}
                                    placeholder={form.confidential ? 'Not available for confidential memos' : 'Add a copied office'}
                                    disabled={form.confidential}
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
                            </div>
                            <div className="em-span-4">
                                <SelectField
                                    id="em-from"
                                    label="From"
                                    required
                                    value={form.from_position_id ?? ''}
                                    onChange={(value) => set('from_position_id', value ? Number(value) : null)}
                                    options={options.from}
                                    error={allErrors.from_position_id}
                                />
                            </div>
                        </div>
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
                                {attachments.map((attachment) => (
                                    <div key={attachment.id} className="em-attachment">
                                        <Paperclip aria-hidden="true" />
                                        <a href={attachment.download_url}>{attachment.name}</a>
                                        <small>{attachment.size}</small>
                                        {attachment.remove_url && (
                                            <button
                                                type="button"
                                                className="em-link"
                                                onClick={() =>
                                                    router.delete(attachment.remove_url!, {
                                                        preserveScroll: true,
                                                        preserveState: true,
                                                        only: ['detail', 'flash', 'errors'],
                                                    })
                                                }
                                            >
                                                Remove
                                            </button>
                                        )}
                                    </div>
                                ))}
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
                            <SelectField
                                id="em-priority"
                                label="Priority"
                                value={form.priority}
                                onChange={(value) => set('priority', value)}
                                options={options.priorities.map((priority) => ({
                                    value: priority.value,
                                    label: `${priority.label} (${priority.days} working day${priority.days === 1 ? '' : 's'})`,
                                }))}
                            />
                            <SelectField
                                id="em-action"
                                label="Action required"
                                value={form.action_required}
                                onChange={(value) => set('action_required', value)}
                                options={options.actions}
                            />
                            <div className="em-field em-span-3">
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
                                          ? `From the priority: ${suggestion.due}, if sent today.`
                                          : 'Leave empty to use the priority’s turnaround.'}
                                </span>
                                {allErrors.requested_due_on && <span className="em-error">{allErrors.requested_due_on}</span>}
                            </div>
                            <div className="em-field em-span-3">
                                <label htmlFor="em-subject-file">Subject file (optional now)</label>
                                <select
                                    id="em-subject-file"
                                    value={form.subject_file_id ?? ''}
                                    onChange={(event) => set('subject_file_id', event.target.value ? Number(event.target.value) : null)}
                                >
                                    <option value="">— Records will link —</option>
                                    {options.subject_files.map((file) => (
                                        <option key={file.value} value={file.value}>
                                            {file.label}
                                        </option>
                                    ))}
                                </select>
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
                                    disabled={form.confidential}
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
                            {canSign ? (
                                <button
                                    type="button"
                                    className="em-btn em-btn-primary"
                                    onClick={() => checkSkips() && setSigning(true)}
                                    disabled={processing}
                                >
                                    <Send aria-hidden="true" /> Sign &amp; send
                                </button>
                            ) : (
                                <button type="button" className="em-btn em-btn-primary" onClick={() => void onSendForReview()} disabled={processing}>
                                    <Send aria-hidden="true" /> Send for review
                                </button>
                            )}
                        </div>
                    </div>
                </form>

                <aside className="em-side">
                    <section className="em-card" aria-labelledby="em-route-heading">
                        <h2 id="em-route-heading">Route preview</h2>
                        <ol className="em-route-pills">
                            {preview.map((step, index) => (
                                <li key={`${step.role}-${index}`} className={cn('em-route-pill', index === 0 && 'em-route-pill-now')}>
                                    {index > 0 && <ArrowDown className="em-route-arrow" aria-hidden="true" />}
                                    <span>
                                        {step.label} · {ROUTE_ROLE[step.role] ?? step.role}
                                    </span>
                                </li>
                            ))}
                        </ol>
                    </section>
                    <section className="em-card">
                        <details>
                            <summary>What happens when I send?</summary>
                            <ul className="em-plain-list">
                                {canSign ? (
                                    <>
                                        <li>You confirm with your password or authenticator code.</li>
                                        <li>The reference number and date are stamped.</li>
                                        <li>Your signature is applied and the text locks.</li>
                                        <li>The first office on the route is notified and its clock starts.</li>
                                    </>
                                ) : (
                                    <>
                                        <li>{fromLabel ?? 'The signatory office'} receives the draft to review.</li>
                                        <li>They can edit it, sign and send it, or return it to you with a note.</li>
                                    </>
                                )}
                            </ul>
                        </details>
                    </section>
                </aside>
            </div>

            {skipping && (
                <SkipDialog
                    stop={skipping}
                    onCancel={() => setSkipping(null)}
                    onConfirm={(reason) => {
                        setSkips((current) => [
                            ...current.filter((skip) => skip.position_id !== skipping.id),
                            { position_id: skipping.id, label: skipping.label, reason },
                        ]);
                        setSkipping(null);
                    }}
                />
            )}
            {signing && (
                <SignDialog
                    office={fromLabel}
                    error={pageErrors.credential}
                    confirmError={pageErrors.confirm}
                    processing={processing}
                    onCancel={() => setSigning(false)}
                    onSign={(credential) => void onSign(credential)}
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
}: {
    id: string;
    label: string;
    value: string | number;
    onChange: (value: string) => void;
    options: Option<string | number>[];
    required?: boolean;
    empty?: string;
    error?: string;
}) {
    return (
        <div className="em-field em-span-3">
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

/** BR-02: removing a suggested Thru office needs a reason, which that office will see. */
export function SkipDialog({ stop, onCancel, onConfirm }: { stop: ThruStop; onCancel: () => void; onConfirm: (reason: string) => void }) {
    const [reason, setReason] = useState('');
    const [touched, setTouched] = useState(false);
    const invalid = reason.trim() === '';

    return (
        <Modal
            title={`Remove ${stop.label} from the Thru chain?`}
            description={`Removing a level breaks the usual chain. Your reason is recorded and visible to ${stop.label}.`}
            onClose={onCancel}
            footer={
                <>
                    <button type="button" className="em-btn" onClick={onCancel}>
                        Keep it
                    </button>
                    <button type="submit" form="em-skip-form" className="em-btn em-btn-primary">
                        Remove level
                    </button>
                </>
            }
        >
            <form
                id="em-skip-form"
                className="ememo em-dialog-form"
                noValidate
                onSubmit={(event) => {
                    event.preventDefault();
                    setTouched(true);
                    if (!invalid) onConfirm(reason.trim());
                }}
            >
                <div className="em-field">
                    <label htmlFor="em-skip-reason">
                        Reason <span className="em-req">*</span>
                    </label>
                    <textarea
                        id="em-skip-reason"
                        rows={3}
                        value={reason}
                        maxLength={1000}
                        autoFocus
                        aria-invalid={touched && invalid ? true : undefined}
                        aria-describedby="em-skip-error"
                        onChange={(event) => setReason(event.target.value)}
                    />
                    <span className="em-error" id="em-skip-error" role={touched && invalid ? 'alert' : undefined}>
                        {touched && invalid ? 'Give a reason for removing this level.' : ''}
                    </span>
                </div>
            </form>
        </Modal>
    );
}
