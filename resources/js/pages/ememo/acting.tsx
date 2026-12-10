import Modal from '@/components/ats/modal';
import EMemoLayout from '@/components/ememo/layout';
import OfficePicker from '@/components/ememo/office-picker';
import { AlertTriangle, Check, Plus, UserCheck, X } from '@/components/icons';
import { useConfirm } from '@/hooks/use-confirm';
import { cn } from '@/lib/utils';
import type { Office, Option } from '@/types/ememo';
import { router, usePage } from '@inertiajs/react';
import { useState, type FormEvent } from 'react';

interface Appointment {
    id: number;
    office: string;
    substantive: string | null;
    acting: string | null;
    from: string | null;
    to: string | null;
    reason: string | null;
    appointed_by: string | null;
    state: 'live' | 'scheduled' | 'ended';
    can_end: boolean;
}

interface Delegation {
    id: number;
    principal: string | null;
    delegate: string | null;
    scopes: string[];
    since: string | null;
}

interface Props {
    appointments: Appointment[];
    offices: Option<number>[];
    gaps: { position_id: number; office: string; open: number; supervisor: string | null }[];
    delegations: Delegation[];
    scopes: Option[];
    myActing: { office: string; until: string | null }[];
    isAdministrator: boolean;
}

const STATE: Record<Appointment['state'], { label: string; tone: string }> = {
    live: { label: 'Live', tone: 'em-tag-good' },
    scheduled: { label: 'Scheduled', tone: 'em-tag-info' },
    ended: { label: 'Ended', tone: 'em-tag-grey' },
};

/** E7: who holds each office's inbox today — acting appointments, inbox delegations and coverage gaps. */
export default function Acting({ appointments, offices, gaps, delegations, scopes, myActing, isAdministrator }: Props) {
    const confirm = useConfirm();
    const [appointing, setAppointing] = useState(false);
    const [editing, setEditing] = useState<Delegation | null>(null);
    const viewOnly = Boolean(usePage().props.impersonation);

    return (
        <EMemoLayout title="Acting & delegation" active="ememo-dashboard" folder="delegation">
            <div className="em-page-head">
                <div>
                    <h1>Acting &amp; delegation</h1>
                    <p className="em-sub">Who holds each office’s inbox today.</p>
                </div>
                <div className="em-actions">
                    {offices.length > 0 && !viewOnly && (
                        <button type="button" className="em-btn em-btn-primary" onClick={() => setAppointing(true)}>
                            <Plus aria-hidden="true" /> New acting appointment
                        </button>
                    )}
                    {delegations.length > 0 && !isAdministrator && !viewOnly && (
                        <button type="button" className="em-btn" onClick={() => setEditing(delegations[0])}>
                            <UserCheck aria-hidden="true" /> Delegate my inbox
                        </button>
                    )}
                </div>
            </div>

            {myActing.map((acting) => (
                <div key={acting.office} className="em-note">
                    You are acting <strong>{acting.office}</strong>
                    {acting.until ? ` until ${acting.until}` : ''}. Its memos are in the Acting for folder, and what you do is recorded as “by you,
                    acting {acting.office}”.
                </div>
            ))}

            <section className="em-card em-list" aria-labelledby="em-acting-heading">
                <h3 id="em-acting-heading">Acting appointments</h3>
                {appointments.length === 0 ? (
                    <p className="em-muted">No acting appointments for your offices.</p>
                ) : (
                    <div className="em-table-wrap">
                        <table className="em-table em-folder-table">
                            <thead>
                                <tr>
                                    <th scope="col">Office</th>
                                    <th scope="col">Substantive holder</th>
                                    <th scope="col">Acting officer</th>
                                    <th scope="col">From</th>
                                    <th scope="col">To</th>
                                    <th scope="col">Reason</th>
                                    <th scope="col">Appointed by</th>
                                    <th scope="col">
                                        <span className="em-sr">State and actions</span>
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {appointments.map((appointment) => (
                                    <tr key={appointment.id}>
                                        <td>
                                            <strong>{appointment.office}</strong>
                                        </td>
                                        <td>{appointment.substantive ?? 'Vacant'}</td>
                                        <td>{appointment.acting ?? '—'}</td>
                                        <td>{appointment.from ?? '—'}</td>
                                        <td>{appointment.to ?? '—'}</td>
                                        <td>{appointment.reason ?? '—'}</td>
                                        <td>{appointment.appointed_by ?? '—'}</td>
                                        <td className="em-cell-actions">
                                            <span className={cn('em-tag', STATE[appointment.state].tone)}>{STATE[appointment.state].label}</span>
                                            {appointment.can_end && !viewOnly && (
                                                <button
                                                    type="button"
                                                    className="em-btn em-btn-sm"
                                                    onClick={async () => {
                                                        const scheduled = appointment.state === 'scheduled';
                                                        if (
                                                            await confirm({
                                                                title: scheduled
                                                                    ? 'Cancel this acting appointment?'
                                                                    : 'End this acting appointment now?',
                                                                message: `${appointment.acting} will no longer hold ${appointment.office}.`,
                                                                confirmLabel: scheduled ? 'Cancel appointment' : 'End now',
                                                                variant: 'danger',
                                                            })
                                                        ) {
                                                            router.post(route('ememo.acting.end', appointment.id), {}, { preserveScroll: true });
                                                        }
                                                    }}
                                                >
                                                    {appointment.state === 'scheduled' ? 'Cancel' : 'End now'}
                                                </button>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                {gaps.map((gap) => (
                    <div key={gap.position_id} className="em-note em-note-bad" role="status">
                        <AlertTriangle aria-hidden="true" /> <strong>Coverage gap:</strong> {gap.office} has {gap.open} open memo
                        {gap.open === 1 ? '' : 's'} and no holder or acting officer.
                        {gap.supervisor ? ` Its supervisor, ${gap.supervisor}, can appoint an acting officer.` : ''}
                    </div>
                ))}
            </section>

            <section className="em-card em-list" aria-labelledby="em-delegations-heading">
                <h3 id="em-delegations-heading">Inbox delegations</h3>
                {delegations.length === 0 ? (
                    <p className="em-muted">
                        {isAdministrator
                            ? 'No inbox delegations are active.'
                            : 'Nobody is assigned to record actions for you. An administrator assigns delegates; you then choose what they may do in e-Memo.'}
                    </p>
                ) : (
                    <div className="em-table-wrap">
                        <table className="em-table em-folder-table">
                            <thead>
                                <tr>
                                    <th scope="col">Principal</th>
                                    <th scope="col">Delegate</th>
                                    {scopes.map((scope) => (
                                        <th key={scope.value} scope="col" className="em-center">
                                            {scope.label}
                                        </th>
                                    ))}
                                    <th scope="col">Since</th>
                                    <th scope="col">
                                        <span className="em-sr">Actions</span>
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {delegations.map((delegation) => (
                                    <tr key={delegation.id}>
                                        <td>{delegation.principal}</td>
                                        <td>{delegation.delegate}</td>
                                        {scopes.map((scope) => {
                                            const on = delegation.scopes.includes(scope.value);
                                            return (
                                                <td key={scope.value} className="em-center">
                                                    {on ? <Check aria-label="Yes" className="em-yes" /> : <X aria-label="No" className="em-no" />}
                                                </td>
                                            );
                                        })}
                                        <td>{delegation.since ?? 'Standing'}</td>
                                        <td>
                                            {!viewOnly && (
                                                <button type="button" className="em-btn em-btn-sm" onClick={() => setEditing(delegation)}>
                                                    Edit scopes
                                                </button>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <div className="em-note">
                    Every delegate action shows “by X on behalf of Y”. A delegate can never record a decision (BR-07), and sees confidential memos
                    only with the Confidential scope.
                </div>
            </section>

            {appointing && <AppointDialog offices={offices} onClose={() => setAppointing(false)} />}
            {editing && <ScopesDialog delegation={editing} scopes={scopes} onClose={() => setEditing(null)} />}
        </EMemoLayout>
    );
}

function todayIso(): string {
    const now = new Date();
    return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`;
}

function AppointDialog({ offices, onClose }: { offices: Option<number>[]; onClose: () => void }) {
    const errors = usePage().props.errors as Record<string, string>;
    const [positionId, setPositionId] = useState(String(offices[0]?.value ?? ''));
    const [person, setPerson] = useState<Office[]>([]);
    const [startsOn, setStartsOn] = useState(todayIso());
    const [endsOn, setEndsOn] = useState('');
    const [reason, setReason] = useState('');
    const [processing, setProcessing] = useState(false);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        setProcessing(true);
        router.post(
            route('ememo.acting.store'),
            { position_id: Number(positionId), user_id: person[0]?.id ?? null, starts_on: startsOn, ends_on: endsOn, reason },
            { preserveScroll: true, onSuccess: onClose, onFinish: () => setProcessing(false) },
        );
    };

    return (
        <Modal
            title="New acting appointment"
            description="The acting officer holds the office’s inbox and authority for the period, and every action is labelled “acting”."
            onClose={onClose}
            footer={
                <>
                    <button type="button" className="em-btn" onClick={onClose}>
                        Cancel
                    </button>
                    <button type="submit" form="em-appoint-form" className="em-btn em-btn-primary" disabled={processing}>
                        Appoint
                    </button>
                </>
            }
        >
            <form id="em-appoint-form" className="ememo em-dialog-form em-grid" onSubmit={submit} noValidate>
                <div className="em-field em-span-6">
                    <label htmlFor="em-appoint-office">
                        Office <span className="em-req">*</span>
                    </label>
                    <select id="em-appoint-office" value={positionId} onChange={(event) => setPositionId(event.target.value)}>
                        {offices.map((office) => (
                            <option key={office.value} value={office.value}>
                                {office.label}
                            </option>
                        ))}
                    </select>
                    {errors.position_id && <span className="em-error">{errors.position_id}</span>}
                </div>
                <div className="em-span-6">
                    <OfficePicker
                        id="em-appoint-person"
                        label={
                            <>
                                Acting officer <span className="em-req">*</span>
                            </>
                        }
                        offices={person}
                        placeholder={person.length ? '' : 'Type a name'}
                        disabled={person.length > 0}
                        searchUrl={route('ememo.people.search')}
                        onAdd={(chosen) => setPerson([chosen])}
                        onRemove={() => setPerson([])}
                        error={errors.user_id}
                    />
                </div>
                <div className="em-field em-span-6">
                    <label htmlFor="em-appoint-from">
                        From <span className="em-req">*</span>
                    </label>
                    <input id="em-appoint-from" type="date" min={todayIso()} value={startsOn} onChange={(event) => setStartsOn(event.target.value)} />
                    {errors.starts_on && <span className="em-error">{errors.starts_on}</span>}
                </div>
                <div className="em-field em-span-6">
                    <label htmlFor="em-appoint-to">
                        To <span className="em-req">*</span>
                    </label>
                    <input
                        id="em-appoint-to"
                        type="date"
                        min={startsOn || todayIso()}
                        value={endsOn}
                        onChange={(event) => setEndsOn(event.target.value)}
                    />
                    {errors.ends_on && <span className="em-error">{errors.ends_on}</span>}
                </div>
                <div className="em-field em-span-12">
                    <label htmlFor="em-appoint-reason">
                        Reason <span className="em-req">*</span>
                    </label>
                    <input
                        id="em-appoint-reason"
                        type="text"
                        maxLength={255}
                        placeholder="Annual leave, official travel…"
                        value={reason}
                        onChange={(event) => setReason(event.target.value)}
                    />
                    {errors.reason && <span className="em-error">{errors.reason}</span>}
                </div>
            </form>
        </Modal>
    );
}

function ScopesDialog({ delegation, scopes, onClose }: { delegation: Delegation; scopes: Option[]; onClose: () => void }) {
    const [chosen, setChosen] = useState<string[]>(delegation.scopes);
    const [processing, setProcessing] = useState(false);
    const toggle = (scope: string, on: boolean) => setChosen((current) => (on ? [...current, scope] : current.filter((item) => item !== scope)));

    return (
        <Modal
            title="Delegate my inbox"
            description={`What ${delegation.delegate ?? 'your delegate'} may do in e-Memo while recording actions for ${delegation.principal ?? 'you'}.`}
            onClose={onClose}
            footer={
                <>
                    <button type="button" className="em-btn" onClick={onClose}>
                        Cancel
                    </button>
                    <button type="submit" form="em-scopes-form" className="em-btn em-btn-primary" disabled={processing}>
                        Save delegation
                    </button>
                </>
            }
        >
            <form
                id="em-scopes-form"
                className="ememo em-dialog-form"
                onSubmit={(event) => {
                    event.preventDefault();
                    setProcessing(true);
                    router.put(
                        route('ememo.delegations.scopes', delegation.id),
                        { scopes: chosen },
                        { preserveScroll: true, onSuccess: onClose, onFinish: () => setProcessing(false) },
                    );
                }}
            >
                <fieldset className="em-scope-list">
                    <legend className="em-label">Scope</legend>
                    {scopes.map((scope) => (
                        <label key={scope.value} className="em-switch">
                            <input
                                type="checkbox"
                                role="switch"
                                checked={chosen.includes(scope.value)}
                                onChange={(event) => toggle(scope.value, event.target.checked)}
                            />
                            <span>{scope.label}</span>
                        </label>
                    ))}
                </fieldset>
                <span className="em-hint">View is needed for any other scope. Confidential is off unless you turn it on.</span>
            </form>
        </Modal>
    );
}
