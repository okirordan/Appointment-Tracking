import EmptyState from '@/components/ats/empty-state';
import FormErrorSummary from '@/components/ats/form-error-summary';
import { UserPlus, UsersRound } from '@/components/icons';
import { useConfirm } from '@/hooks/use-confirm';
import { router, useForm } from '@inertiajs/react';

export interface DelegateRow {
    id: number;
    user_id: number | null;
    name: string;
    title: string | null;
    active: boolean;
    starts_on_label: string | null;
    assigned_by: string;
    deactivated_label: string | null;
    deactivated_by: string | null;
    note: string | null;
}

interface Props {
    principalId: number;
    principalName: string;
    canHaveDelegates: boolean;
    delegates: DelegateRow[];
    delegateFor: DelegateRow[];
    userOptions: Array<{ id: number; full_name: string; title: string | null }>;
    today: string;
}

/**
 * Admin control for delegated recording: officers who key in comments,
 * instructions and actions for this principal (e.g. a PA for the PS).
 */
export default function RecordingDelegates({ principalId, principalName, canHaveDelegates, delegates, delegateFor, userOptions, today }: Props) {
    const confirm = useConfirm();
    const form = useForm({ delegate_user_id: '', starts_on: today, note: '' });
    const activeIds = new Set(delegates.filter((row) => row.active).map((row) => row.user_id));

    const deactivate = async (row: DelegateRow) => {
        const ok = await confirm({
            title: `Deactivate ${row.name}?`,
            message: `${row.name} will no longer be able to record actions for ${principalName}. Entries they already recorded keep showing who recorded them.`,
            confirmLabel: 'Deactivate delegate',
            variant: 'danger',
        });
        if (ok) router.post(route('admin.principal-delegates.deactivate', row.id), {}, { preserveScroll: true });
    };

    return (
        <section className="card recording-delegates" style={{ padding: 22 }} aria-labelledby="recording-delegates-heading">
            <div className="section-title" id="recording-delegates-heading">
                <UsersRound aria-hidden="true" /> Recording delegates
            </div>
            <p className="page-subtitle">
                Officers who record comments, instructions and actions for {principalName}. Their entries appear under {principalName}&rsquo;s name
                with a &ldquo;Recorded by&rdquo; line, and the audit log names them as the person who performed the action.
            </p>

            {canHaveDelegates ? (
                <form
                    className="recording-delegates-form"
                    onSubmit={(event) => {
                        event.preventDefault();
                        form.post(route('admin.users.delegates.store', principalId), {
                            preserveScroll: true,
                            onSuccess: () => form.reset('delegate_user_id', 'note'),
                        });
                    }}
                >
                    <FormErrorSummary errors={form.errors} />
                    <div className="field">
                        <label htmlFor="delegate-user">Delegate officer *</label>
                        <select
                            id="delegate-user"
                            value={form.data.delegate_user_id}
                            onChange={(event) => form.setData('delegate_user_id', event.target.value)}
                            required
                        >
                            <option value="">Select an officer…</option>
                            {userOptions
                                .filter((option) => !activeIds.has(option.id))
                                .map((option) => (
                                    <option key={option.id} value={option.id}>
                                        {option.full_name}
                                        {option.title ? ` — ${option.title}` : ''}
                                    </option>
                                ))}
                        </select>
                    </div>
                    <div className="field">
                        <label htmlFor="delegate-start">Start date</label>
                        <input
                            id="delegate-start"
                            type="date"
                            value={form.data.starts_on}
                            onChange={(event) => form.setData('starts_on', event.target.value)}
                        />
                    </div>
                    <div className="field">
                        <label htmlFor="delegate-note">Note</label>
                        <input
                            id="delegate-note"
                            value={form.data.note}
                            maxLength={500}
                            placeholder="e.g. Personal Assistant"
                            onChange={(event) => form.setData('note', event.target.value)}
                        />
                    </div>
                    <button type="submit" className="btn btn-primary" disabled={form.processing || form.data.delegate_user_id === ''}>
                        <UserPlus aria-hidden="true" /> Assign delegate
                    </button>
                </form>
            ) : (
                <p className="page-subtitle">Administrator and deleted accounts cannot have recording delegates.</p>
            )}

            {delegates.length === 0 ? (
                <EmptyState>No recording delegates assigned</EmptyState>
            ) : (
                <div style={{ overflowX: 'auto' }}>
                    <table className="tbl">
                        <thead>
                            <tr>
                                <th>Delegate</th>
                                <th>Status</th>
                                <th>Assigned</th>
                                <th />
                            </tr>
                        </thead>
                        <tbody>
                            {delegates.map((row) => (
                                <tr key={row.id}>
                                    <td>
                                        <strong>{row.name}</strong>
                                        {row.title && <div className="ref">{row.title}</div>}
                                        {row.note && <div className="ref">{row.note}</div>}
                                    </td>
                                    <td>
                                        <span className={`badge ${row.active ? 'st-completed' : 'st-archived'}`}>
                                            {row.active ? 'Active' : 'Deactivated'}
                                        </span>
                                        {!row.active && row.deactivated_label && (
                                            <div className="ref">
                                                {row.deactivated_label}
                                                {row.deactivated_by ? ` by ${row.deactivated_by}` : ''}
                                            </div>
                                        )}
                                    </td>
                                    <td>
                                        From {row.starts_on_label}
                                        <div className="ref">by {row.assigned_by}</div>
                                    </td>
                                    <td style={{ textAlign: 'right' }}>
                                        {row.active ? (
                                            <button type="button" className="btn btn-ghost" onClick={() => deactivate(row)}>
                                                Deactivate
                                            </button>
                                        ) : (
                                            <button
                                                type="button"
                                                className="btn btn-ghost"
                                                onClick={() =>
                                                    router.post(route('admin.principal-delegates.reactivate', row.id), {}, { preserveScroll: true })
                                                }
                                            >
                                                Reactivate
                                            </button>
                                        )}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}

            {delegateFor.length > 0 && (
                <p className="page-subtitle" style={{ marginTop: 14 }}>
                    This officer records for: {delegateFor.map((row) => `${row.name}${row.active ? '' : ' (deactivated)'}`).join(', ')}
                </p>
            )}
        </section>
    );
}
