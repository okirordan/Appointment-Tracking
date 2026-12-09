import AppShell from '@/components/ats/app-shell';
import { OverdueTag, PriorityBadge, StatusBadge } from '@/components/ats/badges';
import EmptyState from '@/components/ats/empty-state';
import FormErrorSummary from '@/components/ats/form-error-summary';
import MailProvenance from '@/components/ats/mail-provenance';
import Modal from '@/components/ats/modal';
import Pagination from '@/components/ats/pagination';
import ProgressBar from '@/components/ats/progress-bar';
import RecordedBy from '@/components/ats/recorded-by';

import Slideover from '@/components/ats/slideover';
import StaffOfficerPicker, { type StaffOfficer } from '@/components/ats/staff-officer-picker';
import {
    Archive,
    ArrowRight,
    CalendarDays,
    Check,
    Download,
    ExternalLink,
    Eye,
    FileText,
    Forward,
    Image as ImageIcon,
    Link2,
    Mail,
    MessageSquarePlus,
    Network,
    Paperclip,
    Plus,
    ShieldCheck,
    Trash2,
    UserCheck,
    UserMinus,
    UserRound,
    Video,
} from '@/components/icons';
import { useConfirm } from '@/hooks/use-confirm';
import { cn } from '@/lib/utils';
import type { PaginatedData, SelectOption, SharedData, TaskDetail, TaskEvidence, TaskRow } from '@/types';
import { Link, router, useForm, usePage } from '@inertiajs/react';
import type { FormEvent, ReactNode } from 'react';
import { useEffect, useState } from 'react';

interface Filters {
    q: string;
    status: string;
    priority: string;
    department: string;
}

interface UpdateStatusOption extends SelectOption {
    suggested_progress: number;
}

interface Props {
    pageTitle: string;
    newTaskLabel: string;
    canCreate: boolean;
    filters: Filters;
    showDeptFilter: boolean;
    scopedTotal: number;
    tasks: PaginatedData<TaskRow>;
    statusOptions: SelectOption[];
    priorityOptions: SelectOption[];
    departmentOptions: { id: number; name: string }[];
    updateStatusOptions: UpdateStatusOption[];
    selectedTask: TaskDetail | null;
}

export default function TasksIndex(props: Props) {
    const { pageTitle, newTaskLabel, canCreate, filters, scopedTotal, tasks, selectedTask } = props;
    const [showNewTask, setShowNewTask] = useState(false);

    const applyFilters = (changes: Partial<Filters>) => {
        router.get(route('tasks.index'), { ...filters, ...changes }, { preserveState: true, preserveScroll: true });
    };

    const openTask = (id: number) => {
        router.get(route('tasks.show', id), {}, { preserveState: true, preserveScroll: true });
    };

    const closeTask = () => {
        router.get(route('tasks.index'), {}, { preserveState: true, preserveScroll: true });
    };

    return (
        <AppShell title={pageTitle} appearance="flat">
            <div className="government-flat task-flat-page">
                <div className="page-hd">
                    <div>
                        <h1>{pageTitle}</h1>
                        <div className="page-sub">
                            {tasks.meta.total} of {scopedTotal} shown
                        </div>
                    </div>
                    {canCreate && (
                        <button type="button" className="btn btn-primary" onClick={() => setShowNewTask(true)}>
                            <Plus aria-hidden="true" />
                            New {newTaskLabel}
                        </button>
                    )}
                </div>

                <FiltersBar {...props} onApply={applyFilters} />

                <div className="card">
                    <div style={{ overflowX: 'auto' }}>
                        <table className="tbl">
                            <thead>
                                <tr>
                                    <th>Reference</th>
                                    <th>Title</th>
                                    <th>Assigned To</th>
                                    <th>Priority</th>
                                    <th>Due Date</th>
                                    <th>Status</th>
                                    <th>Progress</th>
                                </tr>
                            </thead>
                            <tbody>
                                {tasks.data.map((task) => (
                                    <tr
                                        key={task.id}
                                        className="row"
                                        tabIndex={0}
                                        onClick={() => openTask(task.id)}
                                        onKeyDown={(event) => {
                                            if (event.key === 'Enter') {
                                                openTask(task.id);
                                            }
                                        }}
                                    >
                                        <td className="ref">{task.reference}</td>
                                        <td>{task.title}</td>
                                        <td>{task.assigned_to_name}</td>
                                        <td>
                                            <PriorityBadge label={task.priority} badgeClass={task.priority_class} />
                                        </td>
                                        <td>
                                            <span className="due">{task.due_label}</span>
                                            {task.overdue && <OverdueTag> · overdue</OverdueTag>}
                                        </td>
                                        <td>
                                            <StatusBadge label={task.status} badgeClass={task.status_class} />
                                        </td>
                                        <td style={{ minWidth: 90 }}>
                                            <ProgressBar percent={task.progress} variant={task.progress_class} />
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                    {tasks.data.length === 0 && <EmptyState>No tasks match your filters</EmptyState>}
                    <Pagination meta={tasks.meta} />
                </div>

                {selectedTask !== null && <TaskSlideover task={selectedTask} updateStatusOptions={props.updateStatusOptions} onClose={closeTask} />}

                {showNewTask && <NewTaskModal label={newTaskLabel} priorityOptions={props.priorityOptions} onClose={() => setShowNewTask(false)} />}
            </div>
        </AppShell>
    );
}

function FiltersBar(props: Props & { onApply: (changes: Partial<Filters>) => void }) {
    const { filters, statusOptions, priorityOptions, departmentOptions, showDeptFilter, onApply } = props;
    const [q, setQ] = useState(filters.q);

    useEffect(() => setQ(filters.q), [filters.q]);

    return (
        <div className="filters-bar">
            <input
                className="input"
                style={{ width: 260 }}
                type="text"
                placeholder="Search title, subject, reference…"
                aria-label="Search tasks by title, subject, reference or assignee"
                value={q}
                onChange={(event) => setQ(event.target.value)}
                onBlur={() => q !== filters.q && onApply({ q })}
                onKeyDown={(event) => event.key === 'Enter' && onApply({ q })}
            />
            <select
                className="select"
                aria-label="Status filter"
                value={filters.status}
                onChange={(event) => onApply({ status: event.target.value })}
            >
                <option value="">All statuses</option>
                {statusOptions.map((option) => (
                    <option key={option.value} value={option.value}>
                        {option.label}
                    </option>
                ))}
                <option value="overdue">Overdue</option>
            </select>
            <select
                className="select"
                aria-label="Priority filter"
                value={filters.priority}
                onChange={(event) => onApply({ priority: event.target.value })}
            >
                <option value="">All priorities</option>
                {priorityOptions.map((option) => (
                    <option key={option.value} value={option.value}>
                        {option.label}
                    </option>
                ))}
            </select>
            {showDeptFilter && (
                <select
                    className="select"
                    aria-label="Department filter"
                    value={filters.department}
                    onChange={(event) => onApply({ department: event.target.value })}
                >
                    <option value="">All departments</option>
                    {departmentOptions.map((department) => (
                        <option key={department.id} value={String(department.id)}>
                            {department.name}
                        </option>
                    ))}
                </select>
            )}
            <button type="button" className="btn btn-ghost" onClick={() => onApply({ q: '', status: '', priority: '', department: '' })}>
                Clear
            </button>
        </div>
    );
}

type DrawerAction = 'progress' | 'delegate' | 'submit' | 'review' | 'reassign' | 'unassign';

/**
 * Assignment drawer, read top to bottom in one pass:
 *   header (what it is and where it stands) → your next step → what is
 *   required → people → how it has moved → evidence → history.
 * Every fact appears once; empty sections are left out.
 */
export function TaskSlideover({
    task,
    updateStatusOptions,
    onClose,
}: {
    task: TaskDetail;
    updateStatusOptions: UpdateStatusOption[];
    onClose: () => void;
}) {
    const [preview, setPreview] = useState<TaskEvidence | null>(null);
    const [action, setAction] = useState<DrawerAction | null>(null);
    const closeAction = () => setAction(null);

    return (
        <Slideover
            size="wide"
            className="assignment-detail-drawer task-drawer government-flat"
            dialogLabel={`Assignment ${task.reference}`}
            onClose={onClose}
            header={<TaskDrawerHeader task={task} />}
        >
            <TaskNextStep task={task} action={action} onAction={setAction} updateStatusOptions={updateStatusOptions} />
            <TaskBrief task={task} />
            <TaskPeople task={task} />
            <TaskRoute task={task} />
            <TaskEvidenceList task={task} onPreview={setPreview} />
            <TaskHistory task={task} />

            {preview !== null && <EvidenceViewer evidence={preview} onClose={() => setPreview(null)} />}
            {action === 'delegate' && <DelegateModal task={task} onClose={closeAction} />}
            {action === 'submit' && <SubmitModal task={task} onClose={closeAction} />}
            {action === 'review' && task.pending_submission && (
                <ReviewModal task={task} submissionId={task.pending_submission.id} onClose={closeAction} />
            )}
            {action === 'reassign' && <ReassignModal task={task} onClose={closeAction} />}
            {action === 'unassign' && <UnassignModal task={task} onClose={closeAction} />}
        </Slideover>
    );
}

function TaskDrawerHeader({ task }: { task: TaskDetail }) {
    return (
        <div className="task-drawer-head">
            <span className="task-drawer-ref">{task.reference}</span>
            <h2>{task.title}</h2>
            <div className="task-drawer-status">
                <StatusBadge label={task.status} badgeClass={task.status_class} />
                <PriorityBadge label={task.priority} badgeClass={task.priority_class} />
                <span className={cn('task-drawer-due', task.overdue && 'is-overdue')}>
                    <CalendarDays aria-hidden="true" />
                    Due {task.due_label}
                    {task.overdue && ` · ${task.days_overdue_label} overdue`}
                </span>
            </div>
            <div className="task-drawer-progress">
                <ProgressBar percent={task.progress} variant={task.progress_class} />
                <span>{task.progress}% complete</span>
            </div>
        </div>
    );
}

function DrawerSection({
    id,
    title,
    count,
    children,
    className,
}: {
    id: string;
    title: string;
    count?: number;
    children: ReactNode;
    className?: string;
}) {
    return (
        <section className={cn('task-drawer-section', className)} aria-labelledby={id}>
            <h3 id={id}>
                {title}
                {count !== undefined && <span className="task-drawer-count">{count}</span>}
            </h3>
            {children}
        </section>
    );
}

/** What the viewer can do now. Hidden when there is nothing to do. */
function TaskNextStep({
    task,
    action,
    onAction,
    updateStatusOptions,
}: {
    task: TaskDetail;
    action: DrawerAction | null;
    onAction: (action: DrawerAction | null) => void;
    updateStatusOptions: UpdateStatusOption[];
}) {
    const canReview = task.can_review && task.pending_submission !== null;
    const actions: { key: DrawerAction; label: string; icon: ReactNode; show: boolean; danger?: boolean }[] = [
        { key: 'review', label: 'Review submission', icon: <UserCheck />, show: canReview },
        { key: 'progress', label: 'Record progress', icon: <Check />, show: task.can_update_progress },
        { key: 'submit', label: 'Submit work upward', icon: <Forward />, show: task.can_submit },
        { key: 'delegate', label: 'Delegate onward', icon: <Network />, show: task.can_delegate },
        { key: 'reassign', label: 'Reassign', icon: <UserRound />, show: task.can_reassign },
        { key: 'unassign', label: 'Unassign', icon: <UserMinus />, show: task.can_unassign, danger: true },
    ];
    const available = actions.filter((item) => item.show);

    if (available.length === 0 && task.pending_submission === null) {
        return null;
    }

    return (
        <DrawerSection id="task-next" title="Your next step" className="task-next">
            {task.department_support && (
                <p className="task-next-note">
                    <ShieldCheck aria-hidden="true" />
                    You are supporting {task.department_support.department_name} for {task.department_support.current_officer_name}. Actions are
                    recorded under your name.
                </p>
            )}
            {task.pending_submission && (
                <div className="task-next-pending">
                    <strong>Waiting for review</strong>
                    <span>
                        Submitted by {task.pending_submission.submitted_by}
                        {task.pending_submission.submitted_by_title ? `, ${task.pending_submission.submitted_by_title}` : ''} on{' '}
                        {task.pending_submission.submitted_at}
                    </span>
                </div>
            )}
            {available.length > 0 && (
                <div className="task-next-actions">
                    {available.map((item, index) => (
                        <button
                            key={item.key}
                            type="button"
                            aria-expanded={item.key === 'progress' ? action === 'progress' : undefined}
                            className={cn('btn', index === 0 ? 'btn-primary p' : 'btn-ghost', item.danger && 'danger-button')}
                            onClick={() => onAction(item.key === 'progress' && action === 'progress' ? null : item.key)}
                        >
                            <span aria-hidden="true">{item.icon}</span>
                            {item.label}
                        </button>
                    ))}
                </div>
            )}
            {action === 'progress' && task.can_update_progress && <ProgressForm task={task} updateStatusOptions={updateStatusOptions} />}
        </DrawerSection>
    );
}

/** The brief, the opening instruction and the letter it came from. */
function TaskBrief({ task }: { task: TaskDetail }) {
    const instruction = task.initial_instruction?.trim();
    const mail = task.mail_origin;
    // A description that only repeats the title (or is the placeholder) adds nothing.
    const description = task.description.trim();
    const showDescription = description !== '' && description !== task.title.trim() && description !== 'No description provided.';

    return (
        <DrawerSection id="task-brief" title="What is required">
            {showDescription && <p className="task-brief-text">{description}</p>}
            {instruction && instruction !== description && (
                <div className="task-brief-instruction">
                    <span>Instruction</span>
                    <p>{instruction}</p>
                </div>
            )}
            {task.memo_origin && (
                <div className="task-source">
                    <div className="task-source-head">
                        <FileText aria-hidden="true" />
                        <span>
                            Created from memo{' '}
                            <Link href={task.memo_origin.url}>
                                <strong>{task.memo_origin.reference ?? 'e-Memo'}</strong>
                            </Link>
                            {' · '}
                            {task.memo_origin.subject}
                        </span>
                    </div>
                    <p className="task-brief-text">Progress you record here is posted to the memo’s thread as Feedback.</p>
                </div>
            )}
            {mail && (
                <div className="task-source">
                    <div className="task-source-head">
                        <Mail aria-hidden="true" />
                        <span>
                            Source letter <strong>{mail.register_number}</strong> · received {mail.received_date_label}
                        </span>
                    </div>
                    <dl className="task-facts">
                        <TaskFact label="From" value={mail.sender_name} />
                        <TaskFact label="To" value={mail.recipient_name} />
                        {mail.correspondence_reference && <TaskFact label="Their reference" value={mail.correspondence_reference} />}
                    </dl>
                    {mail.attachments.length > 0 && (
                        <ul className="task-file-list" aria-label="Original documents">
                            {mail.attachments.map((attachment) => (
                                <li key={attachment.id}>
                                    <a href={attachment.download_url}>
                                        <Paperclip aria-hidden="true" />
                                        <span>{attachment.filename}</span>
                                        <small>{attachment.size_label}</small>
                                        <Download aria-hidden="true" />
                                    </a>
                                </li>
                            ))}
                        </ul>
                    )}
                    {(mail.mail_url || mail.forwarding_record_url) && (
                        <div className="task-source-links">
                            {mail.mail_url && (
                                <a href={mail.mail_url}>
                                    Open the letter <ExternalLink aria-hidden="true" />
                                </a>
                            )}
                            {mail.forwarding_record_url && (
                                <a href={mail.forwarding_record_url}>
                                    Routing record {mail.forwarding_record_number} <ExternalLink aria-hidden="true" />
                                </a>
                            )}
                        </div>
                    )}
                    {(mail.provenance || (mail.movement_timeline?.length ?? 0) > 0) && (
                        <details className="task-source-movement">
                            <summary>How the letter moved</summary>
                            <MailProvenance provenance={mail.provenance} events={mail.movement_timeline} />
                        </details>
                    )}
                </div>
            )}
        </DrawerSection>
    );
}

function TaskFact({ label, value, emphasized = false }: { label: string; value: ReactNode; emphasized?: boolean }) {
    return (
        <div className={cn('task-fact', emphasized && 'is-emphasized')}>
            <dt>{label}</dt>
            <dd>{value}</dd>
        </div>
    );
}

/** Who gave it, who holds it now, and where it sits. Names are not repeated. */
function TaskPeople({ task }: { task: TaskDetail }) {
    const holders = task.active_assignees.map((assignee) => assignee.name);
    const nowWith = holders.length > 0 ? holders.join(', ') : task.ownership.current_assignee;
    const assignedTo =
        task.assignment_target_type === 'office' || task.assignment_target_type === 'department'
            ? `${task.assignment_target_label} (${task.assignment_target_type})`
            : task.assigned_to_name;
    const shown = new Set([task.assigned_by_name, assignedTo, nowWith]);
    const reviewer = task.ownership.current_reviewer;
    const approver = task.ownership.final_approver;
    const responsible = task.ownership.responsible_officer;
    const opened =
        task.first_viewed_at !== null
            ? `${task.first_viewed_by ?? 'Recipient'} · ${task.first_viewed_at}`
            : task.viewing_status === 'Not Viewed'
              ? 'Not opened yet'
              : null;

    return (
        <DrawerSection id="task-people" title="People">
            <dl className="task-facts">
                <TaskFact label="Assigned by" value={task.assigned_by_name} />
                <TaskFact label="Assigned to" value={assignedTo} />
                {nowWith !== assignedTo && <TaskFact label="Now with" value={nowWith} emphasized />}
                {!shown.has(responsible) && <TaskFact label="Responsible officer" value={responsible} />}
                {reviewer && <TaskFact label="Reviewer" value={reviewer} />}
                {approver && approver !== task.assigned_by_name && approver !== reviewer && <TaskFact label="Final approver" value={approver} />}
                <TaskFact label="Department" value={task.department_name} />
                {task.division_name && <TaskFact label="Division" value={task.division_name} />}
                {task.workstream_name && <TaskFact label="Project or subject" value={task.workstream_name} />}
                {opened && <TaskFact label="First opened" value={opened} emphasized={task.viewing_status === 'Not Viewed'} />}
            </dl>
        </DrawerSection>
    );
}

/** The delegation route as numbered steps, oldest first. */
function TaskRoute({ task }: { task: TaskDetail }) {
    if (task.workflow_route.length === 0) {
        return null;
    }

    // Execution and review mirror the main status and the steps below;
    // approval is shown only once it has moved past Pending.
    const stages = task.approval_status !== 'Pending' ? [`Approval: ${task.approval_status}`] : [];
    const instruction = task.initial_instruction?.trim();

    return (
        <DrawerSection id="task-route" title="How it has moved" count={task.workflow_route.length}>
            {stages.length > 0 && (
                <p className="task-route-stages">
                    {stages.map((stage) => (
                        <span key={stage}>{stage}</span>
                    ))}
                </p>
            )}
            <ol className="task-route">
                {task.workflow_route.map((step) => {
                    const role = [step.position_name ?? step.role_name, step.office_name].filter(Boolean).join(' · ');
                    return (
                        <li
                            key={step.id}
                            className={cn(
                                'task-route-step',
                                step.is_current && 'is-current',
                                step.status_value === 'returned' && 'is-returned',
                                step.status_value === 'approved' && 'is-done',
                                step.is_skipped && 'is-skipped',
                            )}
                            aria-current={step.is_current ? 'step' : undefined}
                        >
                            <span className="task-route-num" aria-hidden="true">
                                {step.sequence}
                            </span>
                            <div className="task-route-body">
                                <div className="task-route-line">
                                    <span>
                                        {step.sender_name} <ArrowRight aria-label="to" /> <strong>{step.recipient_name}</strong>
                                    </span>
                                    <span
                                        className={cn(
                                            'badge',
                                            step.is_current ? 'st-inprogress' : step.status_value === 'approved' ? 'st-completed' : 'muted',
                                        )}
                                    >
                                        {step.is_current ? 'Current' : step.status}
                                        {step.is_current && step.progress !== undefined ? ` · ${step.progress}%` : ''}
                                    </span>
                                </div>
                                <div className="task-route-meta">
                                    {role && <span>{role}</span>}
                                    <span>Assigned {step.assigned_at}</span>
                                    <span>Due {step.due_at.replace(/ 00:00$/, '')}</span>
                                    {step.is_direct && <span>Direct route</span>}
                                    {step.recipient_inactive && <span className="is-warn">Former / inactive officer</span>}
                                </div>
                                {step.instructions && !(step.sequence === 1 && step.instructions.trim() === instruction) && (
                                    <p className="task-route-note">{step.instructions}</p>
                                )}
                                {step.review_decision && (
                                    <p className="task-route-review">
                                        <strong>{step.review_decision}</strong>
                                        {step.reviewer_comments ? `: ${step.reviewer_comments}` : ''}
                                    </p>
                                )}
                            </div>
                        </li>
                    );
                })}
            </ol>
        </DrawerSection>
    );
}

function EvidenceIcon({ kind }: { kind: TaskEvidence['preview_kind'] }) {
    if (kind === 'image') return <ImageIcon aria-hidden="true" />;
    if (kind === 'video') return <Video aria-hidden="true" />;
    if (kind === 'link') return <Link2 aria-hidden="true" />;

    return <FileText aria-hidden="true" />;
}

function TaskEvidenceList({ task, onPreview }: { task: TaskDetail; onPreview: (evidence: TaskEvidence) => void }) {
    return (
        <DrawerSection id="task-evidence" title="Evidence" count={task.evidence.length}>
            {task.evidence.length === 0 ? (
                <p className="task-drawer-empty">No evidence attached yet.</p>
            ) : (
                <ul className="task-evidence-list">
                    {task.evidence.map((item) => (
                        <li key={item.id}>
                            <span className={`task-evidence-kind kind-${item.preview_kind}`}>
                                <EvidenceIcon kind={item.preview_kind} />
                            </span>
                            <span className="task-evidence-name">
                                <strong>{item.filename}</strong>
                                <small>
                                    {item.size_label} · {item.uploaded_by} · {item.when_label}
                                </small>
                            </span>
                            <span className="task-evidence-buttons">
                                {item.preview_url !== null && (
                                    <button type="button" className="btn btn-ghost" onClick={() => onPreview(item)}>
                                        <Eye aria-hidden="true" />
                                        Preview
                                    </button>
                                )}
                                <a
                                    className="btn btn-ghost"
                                    href={item.download_url}
                                    target={item.source_type === 'link' ? '_blank' : undefined}
                                    rel={item.source_type === 'link' ? 'noreferrer' : undefined}
                                >
                                    {item.source_type === 'link' ? <ExternalLink aria-hidden="true" /> : <Download aria-hidden="true" />}
                                    {item.source_type === 'link' ? 'Open link' : 'Download'}
                                </a>
                            </span>
                        </li>
                    ))}
                </ul>
            )}
        </DrawerSection>
    );
}

interface HistoryEntry {
    key: string;
    at: string | null;
    order: number;
    kind: 'Update' | 'Note' | 'Withdrawn';
    title: string;
    who: string;
    when: string;
    text: string | null;
    from: string | null;
    to: string | null;
    recordedBy?: string | null;
}

/**
 * One timeline, newest first: progress updates, reviews, reassignments,
 * notes and withdrawals. Delegations are left to "How it has moved", views
 * to "People", and the opening instruction to "What is required".
 */
export function taskHistoryEntries(task: TaskDetail): HistoryEntry[] {
    const instruction = task.initial_instruction?.trim();
    const withdrawals = task.withdrawal_history.length > 0;
    let order = 0;

    const entries: HistoryEntry[] = [
        ...task.history
            .filter((entry) => !['Delegated', 'Direct Assignment', 'Viewed'].includes(entry.action_type))
            .filter((entry) => !(withdrawals && entry.action_type === 'Unassigned'))
            .map((entry) => ({
                key: `h-${entry.id}`,
                at: entry.at ?? null,
                order: order++,
                kind: 'Update' as const,
                title: entry.action_type === 'Progress Updated' && entry.status ? `Progress update · ${entry.status}` : entry.action_type,
                who: entry.on_behalf_of
                    ? `${entry.by}, on behalf of ${entry.on_behalf_of}${entry.on_behalf_of_title ? ` (${entry.on_behalf_of_title})` : ''}`
                    : entry.by,
                when: entry.when_label,
                // The opening instruction is already under "What is required".
                text: instruction && entry.note?.trim() === instruction ? null : entry.note,
                from: entry.origin_title,
                to: entry.recipient_title,
                recordedBy: entry.recorded_by,
            })),
        ...task.annotations
            .filter((annotation) => !(instruction && annotation.text?.trim() === instruction))
            .map((annotation) => ({
                key: `a-${annotation.id}`,
                at: annotation.at ?? null,
                order: order++,
                kind: 'Note' as const,
                title: 'Note',
                who: annotation.author_role ? `${annotation.author}, ${annotation.author_role}` : annotation.author,
                when: annotation.when_label,
                text: annotation.text,
                from: annotation.origin_title,
                to: annotation.recipient_title,
                recordedBy: annotation.recorded_by,
            })),
        ...task.withdrawal_history.map((record) => ({
            key: `w-${record.id}`,
            at: record.at ?? null,
            order: order++,
            kind: 'Withdrawn' as const,
            title: `Withdrawn from ${record.previous_assignee}${record.resolution ? ` · ${record.resolution}` : ''}`,
            who: record.withdrawn_by,
            when: record.withdrawn_at,
            text: [record.reason, record.new_assignee ? `Now responsible: ${record.new_assignee}.` : null, record.resolution_note, record.comments]
                .filter(Boolean)
                .join(' '),
            from: null,
            to: null,
        })),
    ];

    return entries.sort((a, b) => {
        if (a.at && b.at && a.at !== b.at) return a.at < b.at ? 1 : -1;
        return b.order - a.order;
    });
}

function TaskHistory({ task }: { task: TaskDetail }) {
    const entries = taskHistoryEntries(task);
    const [composing, setComposing] = useState(false);

    return (
        <DrawerSection id="task-history" title="History" count={entries.length} className="task-history">
            {task.can_annotate &&
                (composing ? (
                    <NoteComposer task={task} onDone={() => setComposing(false)} />
                ) : (
                    <button type="button" className="btn btn-ghost task-history-add" onClick={() => setComposing(true)}>
                        <MessageSquarePlus aria-hidden="true" />
                        Add a note or instruction
                    </button>
                ))}
            {entries.length === 0 ? (
                <p className="task-drawer-empty">Nothing recorded yet.</p>
            ) : (
                <ol className="task-history-list" aria-label="History, newest first">
                    {entries.map((entry) => (
                        <li key={entry.key} className={`task-history-item kind-${entry.kind.toLowerCase()}`}>
                            <div className="task-history-top">
                                <strong>{entry.title}</strong>
                                <time>{entry.when}</time>
                            </div>
                            <span className="task-history-who">{entry.who}</span>
                            {entry.text && <p>{entry.text}</p>}
                            {(entry.from || entry.to) && (
                                <span className="task-history-route">
                                    {entry.from ?? 'Unspecified'} <ArrowRight aria-label="to" /> {entry.to ?? 'Unspecified'}
                                </span>
                            )}
                            <RecordedBy label={entry.recordedBy} />
                        </li>
                    ))}
                </ol>
            )}
        </DrawerSection>
    );
}

function NoteComposer({ task, onDone }: { task: TaskDetail; onDone: () => void }) {
    const [originOfficer, setOriginOfficer] = useState<StaffOfficer | null>(null);
    const [recipientOfficers, setRecipientOfficers] = useState<StaffOfficer[]>([]);
    const { data, setData, post, processing, errors } = useForm({
        text: '',
        origin_user_id: '' as number | '',
        recipient_user_ids: [] as number[],
    });

    const submit = () => {
        post(route('tasks.annotations.store', task.id), { preserveScroll: true, onSuccess: onDone });
    };

    return (
        <div className="task-note-composer">
            <label htmlFor="task-note-text">Note or instruction</label>
            <textarea
                id="task-note-text"
                aria-label="Add an annotation"
                placeholder="Write the note or instruction…"
                value={data.text}
                onChange={(event) => setData('text', event.target.value)}
            />
            {errors.text && <div className="field-error">{errors.text}</div>}
            <details className="task-note-routing">
                <summary>Address it to named officers (optional)</summary>
                <div className="annotation-title-grid">
                    <StaffOfficerPicker
                        label="From — Officer Name"
                        value={originOfficer}
                        searchRoute={route('tasks.assignee-search', { task_id: task.id })}
                        purpose="origin"
                        onSelect={(officer) => {
                            setOriginOfficer(officer);
                            setData('origin_user_id', officer?.id ?? '');
                        }}
                        hint="The officer issuing the instruction."
                        error={errors.origin_user_id}
                    />
                    <StaffOfficerPicker
                        label="To — Officer Name"
                        value={null}
                        onSelect={() => undefined}
                        selectedOfficers={recipientOfficers}
                        searchRoute={route('tasks.assignee-search', { task_id: task.id })}
                        onSelectionChange={(officers) => {
                            setRecipientOfficers(officers);
                            setData(
                                'recipient_user_ids',
                                officers.map((officer) => officer.id),
                            );
                        }}
                        hint="Each officer who should receive it."
                        error={errors.recipient_user_ids}
                    />
                </div>
            </details>
            <div className="task-note-actions">
                <button type="button" className="btn btn-primary p" disabled={processing || data.text.trim() === ''} onClick={submit}>
                    <MessageSquarePlus aria-hidden="true" />
                    {processing ? 'Saving…' : 'Add note'}
                </button>
                <button type="button" className="btn btn-ghost" onClick={onDone}>
                    Cancel
                </button>
            </div>
        </div>
    );
}

function EvidenceViewer({ evidence, onClose }: { evidence: TaskEvidence; onClose: () => void }) {
    return (
        <Modal
            size="wide"
            title={evidence.filename}
            onClose={onClose}
            footer={
                <>
                    <button type="button" className="btn btn-ghost" onClick={onClose}>
                        Close
                    </button>
                    <a className="btn btn-primary" href={evidence.download_url}>
                        <Download aria-hidden="true" />
                        Download
                    </a>
                </>
            }
        >
            <div className={`evidence-preview evidence-preview-${evidence.preview_kind}`}>
                {evidence.preview_kind === 'image' && evidence.preview_url && <img src={evidence.preview_url} alt={evidence.filename} />}
                {evidence.preview_kind === 'video' && evidence.preview_url && (
                    <video controls preload="metadata">
                        <source src={evidence.preview_url} type={evidence.mime_type} />
                        Your browser cannot play this video.
                    </video>
                )}
                {(evidence.preview_kind === 'pdf' || evidence.preview_kind === 'document') && evidence.preview_url && (
                    <iframe src={evidence.preview_url} title={`Preview of ${evidence.filename}`} />
                )}
            </div>
        </Modal>
    );
}

function ProgressForm({ task, updateStatusOptions }: { task: TaskDetail; updateStatusOptions: UpdateStatusOption[] }) {
    const confirm = useConfirm();
    const { data, setData, transform, post, processing, errors } = useForm<{
        status: string;
        progress: number;
        note: string;
        evidence: File[];
        evidence_links: string[];
    }>({
        status: task.status_value,
        progress: task.progress,
        note: '',
        evidence: [],
        evidence_links: [''],
    });

    const submit = async (event: FormEvent) => {
        event.preventDefault();

        // Marking Completed is a significant status change — confirm intent.
        if (data.status === 'completed') {
            const ok = await confirm({
                title: `Mark ${task.reference} as completed?`,
                message: 'This submits the task as complete with the attached files or links and notifies the assigning supervisor.',
                confirmLabel: 'Mark completed',
            });
            if (!ok) {
                return;
            }
        }

        transform((current) => ({
            ...current,
            evidence_links: current.evidence_links.map((link) => link.trim()).filter((link) => link !== ''),
        }));
        post(route('tasks.progress.store', task.id), { forceFormData: true, preserveScroll: true });
    };

    const onStatusChange = (value: string) => {
        const option = updateStatusOptions.find((item) => item.value === value);
        setData((current) => ({
            ...current,
            status: value,
            progress: option !== undefined ? option.suggested_progress : current.progress,
        }));
    };

    const updateLink = (index: number, value: string) => {
        setData(
            'evidence_links',
            data.evidence_links.map((link, linkIndex) => (linkIndex === index ? value : link)),
        );
    };

    const removeLink = (index: number) => {
        const next = data.evidence_links.filter((_, linkIndex) => linkIndex !== index);
        setData('evidence_links', next.length === 0 ? [''] : next);
    };

    return (
        <form className="card task-progress-form" onSubmit={submit}>
            <div className="task-form-heading">
                <div>
                    <span className="result-eyebrow">{task.department_support ? 'Department support update' : 'Officer update'}</span>
                    <h3>Record progress</h3>
                </div>
                <span>
                    {task.department_support
                        ? `Recorded by ${task.department_support.secretary_name} on behalf of ${task.department_support.current_officer_name}.`
                        : 'Files and links are kept with this assignment.'}
                </span>
            </div>
            <div className="two-col">
                <div className="field">
                    <label htmlFor="progress-status">Status</label>
                    <select id="progress-status" value={data.status} onChange={(event) => onStatusChange(event.target.value)}>
                        {updateStatusOptions.map((option) => (
                            <option key={option.value} value={option.value}>
                                {option.label}
                            </option>
                        ))}
                    </select>
                    {errors.status && <div className="field-error">{errors.status}</div>}
                </div>
                <div className="field">
                    <label htmlFor="progress-percent">Progress %</label>
                    <input
                        id="progress-percent"
                        type="number"
                        min={0}
                        max={100}
                        value={data.progress}
                        onChange={(event) => setData('progress', Math.max(0, Math.min(100, Number(event.target.value) || 0)))}
                    />
                    {errors.progress && <div className="field-error">{errors.progress}</div>}
                </div>
            </div>
            <div className="field task-form-field">
                <label htmlFor="progress-note">Progress Note (required)</label>
                <textarea
                    id="progress-note"
                    placeholder="Describe what changed…"
                    value={data.note}
                    onChange={(event) => setData('note', event.target.value)}
                />
                {errors.note && <div className="field-error">{errors.note}</div>}
            </div>
            <div className="task-evidence-inputs">
                <div className="field task-upload-field">
                    <label htmlFor="progress-evidence">Upload files</label>
                    <input
                        id="progress-evidence"
                        type="file"
                        multiple
                        accept=".pdf,.docx,.xlsx,.pptx,.jpg,.jpeg,.png,.gif,.webp,.mp4,.webm,.mov,.m4v,image/*,video/mp4,video/webm,video/quicktime"
                        onChange={(event) => setData('evidence', Array.from(event.target.files ?? []))}
                    />
                    <span className="field-help">Documents, images or video. Evidence is required when completing an assignment.</span>
                    {(errors.evidence ?? (errors as Record<string, string>)['evidence.0']) && (
                        <div className="field-error">{errors.evidence ?? (errors as Record<string, string>)['evidence.0']}</div>
                    )}
                </div>
                <div className="field task-link-field">
                    <div className="task-link-label">
                        <label htmlFor="progress-evidence-link-0">Evidence links</label>
                        {data.evidence_links.length < 5 && (
                            <button type="button" onClick={() => setData('evidence_links', [...data.evidence_links, ''])}>
                                <Plus aria-hidden="true" /> Add link
                            </button>
                        )}
                    </div>
                    {data.evidence_links.map((link, index) => (
                        <div className="task-link-input" key={index}>
                            <Link2 aria-hidden="true" />
                            <input
                                id={`progress-evidence-link-${index}`}
                                type="url"
                                placeholder="https://example.org/evidence"
                                value={link}
                                onChange={(event) => updateLink(index, event.target.value)}
                            />
                            {(data.evidence_links.length > 1 || link !== '') && (
                                <button type="button" onClick={() => removeLink(index)} aria-label={`Remove evidence link ${index + 1}`}>
                                    <Trash2 aria-hidden="true" />
                                </button>
                            )}
                        </div>
                    ))}
                    {(errors.evidence_links ?? (errors as Record<string, string>)['evidence_links.0']) && (
                        <div className="field-error">{errors.evidence_links ?? (errors as Record<string, string>)['evidence_links.0']}</div>
                    )}
                </div>
            </div>
            <button type="submit" className="btn btn-primary task-submit-update" disabled={processing}>
                <Check aria-hidden="true" />
                Submit Update
            </button>
        </form>
    );
}

function DelegateModal({ task, onClose }: { task: TaskDetail; onClose: () => void }) {
    const [officers, setOfficers] = useState<StaffOfficer[]>([]);
    const form = useForm({ recipient_user_ids: [] as number[], instructions: '', due_at: '', is_direct: false as boolean });
    return (
        <Modal
            title={`Delegate ${task.reference}`}
            onClose={onClose}
            footer={
                <>
                    <button type="button" className="btn btn-ghost" onClick={onClose}>
                        Cancel
                    </button>
                    <button
                        type="button"
                        className="btn btn-primary"
                        disabled={form.processing}
                        onClick={() => form.post(route('tasks.workflow.delegate', task.id), { preserveScroll: true, onSuccess: onClose })}
                    >
                        <Network aria-hidden="true" /> Delegate
                    </button>
                </>
            }
        >
            <FormErrorSummary errors={form.errors} />
            <StaffOfficerPicker
                value={null}
                onSelect={() => undefined}
                selectedOfficers={officers}
                onSelectionChange={(selected) => {
                    setOfficers(selected);
                    form.setData(
                        'recipient_user_ids',
                        selected.map((officer) => officer.id),
                    );
                }}
                label="To — Officer Name"
                hint="Search by name, position or shorthand and select each officer."
                searchRoute={route('tasks.assignee-search', { department_only: task.department_support !== null ? 1 : 0 })}
                error={form.errors.recipient_user_ids}
            />
            {task.department_support && (
                <span className="field-help">Only active Commissioners or Officers in {task.department_support.department_name} are shown.</span>
            )}
            <div className="field">
                <label htmlFor="delegate-instructions">Instructions *</label>
                <textarea id="delegate-instructions" value={form.data.instructions} onChange={(e) => form.setData('instructions', e.target.value)} />
                {form.errors.instructions && <div className="field-error">{form.errors.instructions}</div>}
            </div>
            <div className="field">
                <label htmlFor="delegate-due">Due date</label>
                <input id="delegate-due" type="date" value={form.data.due_at} onChange={(e) => form.setData('due_at', e.target.value)} />
            </div>
            {task.can_direct && (
                <label className="workflow-direct-option">
                    <input type="checkbox" checked={form.data.is_direct} onChange={(e) => form.setData('is_direct', e.target.checked)} />
                    <span>
                        <strong>Direct assignment / skip levels</strong>
                        <small>The recipient will report directly to you unless they delegate onward.</small>
                    </span>
                </label>
            )}
        </Modal>
    );
}

function SubmitModal({ task, onClose }: { task: TaskDetail; onClose: () => void }) {
    const form = useForm({ note: '' });
    return (
        <Modal
            title={`Submit ${task.reference} upward`}
            onClose={onClose}
            footer={
                <>
                    <button type="button" className="btn btn-ghost" onClick={onClose}>
                        Cancel
                    </button>
                    <button
                        type="button"
                        className="btn btn-primary"
                        disabled={form.processing || !form.data.note.trim()}
                        onClick={() => form.post(route('tasks.workflow.submit', task.id), { preserveScroll: true, onSuccess: onClose })}
                    >
                        <Check aria-hidden="true" /> Submit for review
                    </button>
                </>
            }
        >
            <p style={{ color: 'var(--muted)', marginBottom: 14 }}>
                This will go to the person who delegated the current workflow step—not to skipped hierarchy levels.
            </p>
            <FormErrorSummary errors={form.errors} />
            <div className="field">
                <label htmlFor="submission-note">Submission note *</label>
                <textarea id="submission-note" value={form.data.note} onChange={(e) => form.setData('note', e.target.value)} />
            </div>
        </Modal>
    );
}

function ReviewModal({ task, submissionId, onClose }: { task: TaskDetail; submissionId: number; onClose: () => void }) {
    const form = useForm({ decision: 'approve', comments: '', revised_due_at: '' });
    return (
        <Modal
            title={`Review ${task.reference}`}
            onClose={onClose}
            footer={
                <>
                    <button type="button" className="btn btn-ghost" onClick={onClose}>
                        Cancel
                    </button>
                    <button
                        type="button"
                        className="btn btn-primary"
                        disabled={form.processing || !form.data.comments.trim()}
                        onClick={() => form.post(route('tasks.workflow.review', submissionId), { preserveScroll: true, onSuccess: onClose })}
                    >
                        <UserCheck aria-hidden="true" /> Record decision
                    </button>
                </>
            }
        >
            <FormErrorSummary errors={form.errors} />
            {task.pending_submission && (
                <div className="task-next-pending">
                    <strong>What was submitted</strong>
                    <span>
                        {task.pending_submission.submitted_by} · {task.pending_submission.submitted_at}
                    </span>
                    {task.pending_submission.note && <p>{task.pending_submission.note}</p>}
                </div>
            )}
            <div className="field">
                <label htmlFor="review-decision">Decision *</label>
                <select id="review-decision" value={form.data.decision} onChange={(e) => form.setData('decision', e.target.value)}>
                    <option value="approve">Approve and forward upward</option>
                    <option value="return">Return for correction</option>
                    <option value="request_information">Request more information</option>
                    <option value="reject">Reject</option>
                </select>
            </div>
            <div className="field">
                <label htmlFor="review-comments">Comments / reason *</label>
                <textarea id="review-comments" value={form.data.comments} onChange={(e) => form.setData('comments', e.target.value)} />
            </div>
            {form.data.decision === 'return' && (
                <div className="field">
                    <label htmlFor="review-due">Revised deadline</label>
                    <input
                        id="review-due"
                        type="date"
                        value={form.data.revised_due_at}
                        onChange={(e) => form.setData('revised_due_at', e.target.value)}
                    />
                </div>
            )}
        </Modal>
    );
}

function ReassignModal({ task, onClose }: { task: TaskDetail; onClose: () => void }) {
    const [officers, setOfficers] = useState<StaffOfficer[]>([]);
    const form = useForm({
        replacement_user_ids: [] as number[],
        from_user_id: task.active_assignees.length === 1 ? task.active_assignees[0].user_id : ('' as string | number),
        reason: '',
    });
    return (
        <Modal
            title={`Reassign ${task.reference}`}
            onClose={onClose}
            footer={
                <>
                    <button type="button" className="btn btn-ghost" onClick={onClose}>
                        Cancel
                    </button>
                    <button
                        type="button"
                        className="btn btn-primary"
                        disabled={form.processing || !form.data.reason.trim()}
                        onClick={() => form.post(route('tasks.workflow.reassign', task.id), { preserveScroll: true, onSuccess: onClose })}
                    >
                        <UserRound aria-hidden="true" /> Reassign
                    </button>
                </>
            }
        >
            <FormErrorSummary errors={form.errors} />
            <div className="field">
                <label htmlFor="reassign-from">Current responsible officer *</label>
                <select id="reassign-from" value={form.data.from_user_id} onChange={(event) => form.setData('from_user_id', event.target.value)}>
                    <option value="">Select whose responsibility to reassign</option>
                    {task.active_assignees.map((officer) => (
                        <option key={officer.user_id} value={officer.user_id}>
                            {officer.name}
                        </option>
                    ))}
                </select>
                {form.errors.from_user_id && <div className="field-error">{form.errors.from_user_id}</div>}
            </div>
            <StaffOfficerPicker
                value={null}
                onSelect={() => undefined}
                selectedOfficers={officers}
                onSelectionChange={(selected) => {
                    setOfficers(selected);
                    form.setData(
                        'replacement_user_ids',
                        selected.map((officer) => officer.id),
                    );
                }}
                label="Replacement — Officer Name"
                hint="Search by name, position or shorthand and select each replacement."
                searchRoute={route('tasks.assignee-search', { department_only: task.department_support !== null ? 1 : 0 })}
                error={form.errors.replacement_user_ids}
            />
            <div className="field">
                <label htmlFor="reassign-reason">Reason *</label>
                <textarea id="reassign-reason" value={form.data.reason} onChange={(e) => form.setData('reason', e.target.value)} />
            </div>
        </Modal>
    );
}

function UnassignModal({ task, onClose }: { task: TaskDetail; onClose: () => void }) {
    const [replacementOfficers, setReplacementOfficers] = useState<StaffOfficer[]>([]);
    const form = useForm({
        user_ids: task.active_assignees.map((assignee) => assignee.user_id),
        reason: '',
        comments: '',
        resolution: 'reassign' as 'reassign' | 'file',
        replacement_user_id: '' as string | number,
        replacement_user_ids: [] as number[],
        resolution_note: '',
        filing_category: '',
        confirmed: false as boolean,
    });

    const toggleUser = (userId: number, checked: boolean) => {
        form.setData('user_ids', checked ? [...new Set([...form.data.user_ids, userId])] : form.data.user_ids.filter((id) => id !== userId));
    };

    return (
        <Modal
            title={`Withdraw and resolve ${task.reference}`}
            onClose={onClose}
            footer={
                <>
                    <button type="button" className="btn btn-ghost" onClick={onClose}>
                        Cancel
                    </button>
                    <button
                        type="button"
                        className="btn btn-primary"
                        disabled={
                            form.processing ||
                            form.data.user_ids.length === 0 ||
                            !form.data.reason.trim() ||
                            (form.data.resolution === 'reassign' && !form.data.replacement_user_id) ||
                            !form.data.confirmed
                        }
                        onClick={() =>
                            form.post(route('tasks.workflow.unassign', task.id), {
                                preserveScroll: true,
                                onSuccess: onClose,
                            })
                        }
                    >
                        {form.data.resolution === 'reassign' ? <Forward aria-hidden="true" /> : <Archive aria-hidden="true" />}
                        {form.data.resolution === 'reassign' ? 'Withdraw and reassign' : 'Withdraw and file'}
                    </button>
                </>
            }
        >
            <div className="unassignment-warning" role="status">
                <UserMinus aria-hidden="true" />
                <div>
                    <strong>Choose what happens immediately after withdrawal.</strong>
                    <span>
                        The previous officer, withdrawal reason, next destination, remarks, and time are retained in the permanent assignment and mail
                        history.
                    </span>
                </div>
            </div>
            <FormErrorSummary errors={form.errors} />
            <fieldset className="unassignment-user-list">
                <legend>Users to unassign *</legend>
                {task.active_assignees.map((assignee) => (
                    <label key={assignee.user_id} className="unassignment-option">
                        <input
                            type="checkbox"
                            checked={form.data.user_ids.includes(assignee.user_id)}
                            onChange={(event) => toggleUser(assignee.user_id, event.target.checked)}
                        />
                        <span>
                            <strong>{assignee.name}</strong>
                            <small>
                                {assignee.title || 'Officer'} · assigned {assignee.assigned_at}
                            </small>
                        </span>
                    </label>
                ))}
            </fieldset>
            <div className="field">
                <label htmlFor="unassign-reason">Reason for unassignment *</label>
                <textarea
                    id="unassign-reason"
                    required
                    value={form.data.reason}
                    onChange={(event) => form.setData('reason', event.target.value)}
                    placeholder="State why this assignment is being withdrawn from the selected user(s)."
                />
                {form.errors.reason && <div className="field-error">{form.errors.reason}</div>}
            </div>
            <div className="field">
                <label htmlFor="unassign-comments">Additional comments</label>
                <textarea
                    id="unassign-comments"
                    value={form.data.comments}
                    onChange={(event) => form.setData('comments', event.target.value)}
                    placeholder="Optional context for the audit trail and notification."
                />
            </div>
            <fieldset className="withdrawal-resolution-options">
                <legend>Next step *</legend>
                <label className={form.data.resolution === 'reassign' ? 'selected' : ''}>
                    <input
                        type="radio"
                        name="withdrawal-resolution"
                        value="reassign"
                        checked={form.data.resolution === 'reassign'}
                        onChange={() => form.setData('resolution', 'reassign')}
                    />
                    <span className="withdrawal-resolution-icon">
                        <Forward aria-hidden="true" />
                    </span>
                    <span>
                        <strong>Reassign for action</strong>
                        <small>Transfer responsibility to another eligible officer and continue tracking this assignment.</small>
                    </span>
                </label>
                <label className={form.data.resolution === 'file' ? 'selected' : ''}>
                    <input
                        type="radio"
                        name="withdrawal-resolution"
                        value="file"
                        checked={form.data.resolution === 'file'}
                        onChange={() => {
                            form.setData('resolution', 'file');
                            form.setData(
                                'user_ids',
                                task.active_assignees.map((assignee) => assignee.user_id),
                            );
                        }}
                    />
                    <span className="withdrawal-resolution-icon">
                        <Archive aria-hidden="true" />
                    </span>
                    <span>
                        <strong>Send for filing</strong>
                        <small>Close active action and move the linked correspondence to the filed register.</small>
                    </span>
                </label>
            </fieldset>
            {form.data.resolution === 'reassign' ? (
                <div className="withdrawal-resolution-fields">
                    <StaffOfficerPicker
                        label="Replacement — Officer Name"
                        hint="Select each officer who will take over this work."
                        value={null}
                        onSelect={() => undefined}
                        selectedOfficers={replacementOfficers}
                        onSelectionChange={(selected) => {
                            setReplacementOfficers(selected);
                            form.setData(
                                'replacement_user_ids',
                                selected.map((officer) => officer.id),
                            );
                            form.setData('replacement_user_id', selected[0]?.id ?? '');
                        }}
                        searchRoute={route('tasks.assignee-search', { department_only: task.department_support !== null ? 1 : 0 })}
                        error={form.errors.replacement_user_ids ?? form.errors.replacement_user_id}
                    />
                    <div className="field">
                        <label htmlFor="withdrawal-resolution-note">Reassignment instruction</label>
                        <textarea
                            id="withdrawal-resolution-note"
                            value={form.data.resolution_note}
                            onChange={(event) => form.setData('resolution_note', event.target.value)}
                            placeholder="Optional instruction or context for the new responsible officer."
                        />
                    </div>
                </div>
            ) : (
                <div className="withdrawal-resolution-fields">
                    <div className="field">
                        <label htmlFor="withdrawal-filing-category">Filing category</label>
                        <input
                            id="withdrawal-filing-category"
                            value={form.data.filing_category}
                            onChange={(event) => form.setData('filing_category', event.target.value)}
                            placeholder="e.g. Completed action, Information only"
                        />
                    </div>
                    <div className="field">
                        <label htmlFor="withdrawal-filing-note">Filing remarks</label>
                        <textarea
                            id="withdrawal-filing-note"
                            value={form.data.resolution_note}
                            onChange={(event) => form.setData('resolution_note', event.target.value)}
                            placeholder="Optional remarks explaining why no further action is required."
                        />
                    </div>
                </div>
            )}
            {form.errors.resolution && <div className="field-error">{form.errors.resolution}</div>}
            <label className="unassignment-confirmation">
                <input type="checkbox" checked={form.data.confirmed} onChange={(event) => form.setData('confirmed', event.target.checked)} />
                <span>I confirm that the selected user(s) should no longer hold or act on this task.</span>
            </label>
        </Modal>
    );
}

function NewTaskModal({ label, priorityOptions, onClose }: { label: string; priorityOptions: SelectOption[]; onClose: () => void }) {
    const { auth } = usePage<SharedData>().props;
    const [selectedAssignees, setSelectedAssignees] = useState<StaffOfficer[]>([]);
    const [issuingOfficer, setIssuingOfficer] = useState<StaffOfficer | null>(
        auth.user ? { id: auth.user.id, full_name: auth.user.full_name, title: auth.user.title } : null,
    );
    const { data, setData, post, processing, errors } = useForm({
        title: '',
        description: '',
        staff_routing: true,
        origin_user_id: auth.user?.id ?? ('' as number | ''),
        target_type: 'individual' as 'individual' | 'multiple',
        assigned_to_user_ids: [] as number[],
        priority: 'medium',
        due_date: '',
        instructions: '',
        attachments: [] as File[],
    });
    const submit = () => {
        post(route('tasks.store'), { forceFormData: true, onSuccess: onClose });
    };

    const updateAssignees = (next: StaffOfficer[]) => {
        setSelectedAssignees(next);
        setData((current) => ({
            ...current,
            target_type: next.length > 1 ? 'multiple' : 'individual',
            assigned_to_user_ids: next.map((officer) => officer.id),
        }));
    };

    return (
        <Modal
            title={`New ${label}`}
            className="government-flat task-flat-modal"
            onClose={onClose}
            footer={
                <>
                    <button type="button" className="btn btn-ghost" onClick={onClose}>
                        Cancel
                    </button>
                    <button type="button" className="btn btn-primary" disabled={processing} onClick={submit}>
                        <Check aria-hidden="true" />
                        Create
                    </button>
                </>
            }
        >
            <FormErrorSummary errors={errors} />
            <div className="field">
                <label htmlFor="nt-title">Title *</label>
                <input id="nt-title" type="text" value={data.title} onChange={(event) => setData('title', event.target.value)} />
                {errors.title && <div className="field-error">{errors.title}</div>}
            </div>
            <StaffOfficerPicker
                label="From — Officer Name"
                hint="Search by name, position or shorthand and select the officer issuing the instruction."
                purpose="origin"
                value={issuingOfficer}
                onSelect={(officer) => {
                    setIssuingOfficer(officer);
                    setData('origin_user_id', officer?.id ?? '');
                }}
                error={errors.origin_user_id}
            />
            <StaffOfficerPicker
                label="To — Officer Name"
                hint="Search by name, position or shorthand and select each officer receiving the instruction."
                value={null}
                onSelect={() => {}}
                selectedOfficers={selectedAssignees}
                onSelectionChange={updateAssignees}
                error={errors.assigned_to_user_ids || (errors as Record<string, string>).assigned_to_user_id}
            />
            <div className="two-col">
                <div className="field">
                    <label htmlFor="nt-priority">Priority</label>
                    <select id="nt-priority" value={data.priority} onChange={(event) => setData('priority', event.target.value)}>
                        {priorityOptions.map((option) => (
                            <option key={option.value} value={option.value}>
                                {option.label}
                            </option>
                        ))}
                    </select>
                </div>
                <div className="field">
                    <label htmlFor="nt-due">Due Date</label>
                    <input id="nt-due" type="date" value={data.due_date} onChange={(event) => setData('due_date', event.target.value)} />
                    {errors.due_date && <div className="field-error">{errors.due_date}</div>}
                </div>
            </div>
            <div className="field">
                <label htmlFor="nt-instructions">Instructions</label>
                <textarea
                    id="nt-instructions"
                    placeholder="Initial instructions or annotation…"
                    value={data.instructions}
                    onChange={(event) => setData('instructions', event.target.value)}
                />
            </div>
            <div className="field">
                <label htmlFor="nt-description">Detailed Description</label>
                <textarea id="nt-description" value={data.description} onChange={(event) => setData('description', event.target.value)} />
                {errors.description && <div className="field-error">{errors.description}</div>}
            </div>
            <div className="field">
                <label htmlFor="nt-attachments">Attachments</label>
                <input
                    id="nt-attachments"
                    type="file"
                    multiple
                    accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.jpg,.jpeg,.png,.webp,.txt,.csv"
                    onChange={(event) => setData('attachments', Array.from(event.target.files ?? []))}
                />
                <span className="field-help">Up to 10 files, 20 MB each. Files remain in the permanent task history.</span>
                {errors.attachments && <div className="field-error">{errors.attachments}</div>}
            </div>
        </Modal>
    );
}
