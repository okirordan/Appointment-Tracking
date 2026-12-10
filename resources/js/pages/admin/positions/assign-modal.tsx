import Modal from '@/components/ats/modal';
import { Check } from '@/components/icons';
import { useForm } from '@inertiajs/react';
import { useState } from 'react';
import LookupField from './lookup-field';
import SaveNotice, { messageOf } from './save-notice';
import type { Option } from './types';

interface Props {
    /** The side that is already known is fixed; the other is searched for. */
    position: Option | null;
    officer: Option | null;
    suggestions?: (Option & { vacant?: boolean })[];
    today: string;
    onClose: () => void;
}

/** Appoint or transfer an officer, from the post or from the list of staff without one. */
export default function AssignModal({ position: fixedPosition, officer: fixedOfficer, suggestions = [], today, onClose }: Props) {
    const [position, setPosition] = useState<Option | null>(fixedPosition);
    const [officer, setOfficer] = useState<Option | null>(fixedOfficer);
    const form = useForm({ user_id: fixedOfficer?.id ?? null, effective_date: today, reason: '' });
    const needsConfirming = messageOf(form.errors, 'confirm') !== undefined;
    const [missing, setMissing] = useState(false);

    const choosePosition = (option: Option | null) => {
        setPosition(option);
        setMissing(false);
        form.clearErrors();
    };
    const save = () => {
        if (position === null) {
            setMissing(true);
            return;
        }
        form.transform((data) => ({ ...data, confirmed: needsConfirming }));
        form.post(route('admin.positions.assign', position.id), { preserveScroll: true, onSuccess: onClose });
    };

    return (
        <Modal
            title={fixedPosition ? `Assign ${fixedPosition.label}` : `Assign ${fixedOfficer?.label ?? 'officer'}`}
            description="If the officer holds another post, they leave it on the same date. Their title, office and system access follow the new post."
            className="government-flat admin-flat-modal"
            onClose={onClose}
            footer={
                <>
                    <button type="button" className="btn btn-ghost" onClick={onClose}>
                        Cancel
                    </button>
                    <button type="button" className="btn btn-primary" disabled={form.processing} onClick={save}>
                        <Check aria-hidden="true" /> {form.processing ? 'Saving…' : needsConfirming ? 'Assign anyway' : 'Assign'}
                    </button>
                </>
            }
        >
            <SaveNotice errors={form.errors} />
            {!fixedOfficer && (
                <LookupField
                    label="Officer *"
                    endpoint={route('admin.positions.officers')}
                    value={officer}
                    onChange={(option) => {
                        setOfficer(option);
                        form.setData('user_id', option?.id ?? null);
                        form.clearErrors();
                    }}
                    placeholder="Search by name, username or staff ID"
                />
            )}
            {!fixedPosition && (
                <>
                    {position === null && suggestions.length > 0 && (
                        <div className="field">
                            <span className="text-xs font-semibold text-[var(--label)]">Suggested</span>
                            {suggestions.map((option) => (
                                <button
                                    key={option.id}
                                    type="button"
                                    className="btn btn-ghost justify-start text-left"
                                    onClick={() => choosePosition(option)}
                                >
                                    {option.label} · {option.detail}
                                    {option.vacant && ' · vacant'}
                                </button>
                            ))}
                        </div>
                    )}
                    <LookupField
                        label="Position *"
                        endpoint={route('admin.positions.search')}
                        value={position}
                        onChange={choosePosition}
                        placeholder="Search by position, abbreviation or holder"
                        error={missing ? 'Choose the position.' : undefined}
                    />
                </>
            )}
            <div className="field">
                <label htmlFor="assign-date">Starts on *</label>
                <input
                    id="assign-date"
                    type="date"
                    value={form.data.effective_date}
                    onChange={(event) => {
                        form.setData('effective_date', event.target.value);
                        form.clearErrors();
                    }}
                />
                <div className="field-help">With a later date, nothing changes until that day.</div>
            </div>
            <div className="field">
                <label htmlFor="assign-reason">Reason *</label>
                <input
                    id="assign-reason"
                    value={form.data.reason}
                    maxLength={500}
                    placeholder="e.g. Posting instruction of 1 December 2026"
                    onChange={(event) => form.setData('reason', event.target.value)}
                />
            </div>
        </Modal>
    );
}
