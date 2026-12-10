import Modal from '@/components/ats/modal';
import { useForm } from '@inertiajs/react';
import SaveNotice from './save-notice';

export interface OpenAppointment {
    id: number;
    user_id: number;
    name: string;
    acting: boolean;
    from: string | null;
    to: string | null;
    state: 'holder' | 'acting' | 'planned';
    /** False for a post held beside the officer's main one. */
    main: boolean;
    editable: boolean;
    starts_on: string | null;
    ends_on: string | null;
    holds: string | null;
}

const EXPLAIN = {
    planned: 'They stay in the post they hold now.',
    holder: 'The post becomes vacant. The officer keeps their title, office and system access until they take another post or their account is changed.',
    further: 'They keep their main post, title, office and system access.',
    acting: 'They stop acting now. Their own post does not change.',
};

export default function EndModal({ appointment, today, onClose }: { appointment: OpenAppointment; today: string; onClose: () => void }) {
    const form = useForm({ effective_date: today, reason: '' });
    const planned = appointment.state === 'planned';

    return (
        <Modal
            title={planned ? `Cancel the appointment of ${appointment.name}?` : `End the appointment of ${appointment.name}?`}
            description={EXPLAIN[appointment.state === 'holder' && !appointment.main ? 'further' : appointment.state]}
            className="government-flat admin-flat-modal"
            onClose={onClose}
            footer={
                <>
                    <button type="button" className="btn btn-ghost" onClick={onClose}>
                        Keep it
                    </button>
                    <button
                        type="button"
                        className="btn btn-danger"
                        disabled={form.processing}
                        onClick={() => form.post(route('admin.appointments.end', appointment.id), { preserveScroll: true, onSuccess: onClose })}
                    >
                        {planned ? 'Cancel appointment' : 'End appointment'}
                    </button>
                </>
            }
        >
            <SaveNotice errors={form.errors} />
            {appointment.state === 'holder' && (
                <div className="field">
                    <label htmlFor="end-date">Last day *</label>
                    <input
                        id="end-date"
                        type="date"
                        value={form.data.effective_date}
                        onChange={(event) => form.setData('effective_date', event.target.value)}
                    />
                    <div className="field-help">Choosing today ends it now.</div>
                </div>
            )}
            <div className="field">
                <label htmlFor="end-reason">Reason *</label>
                <input id="end-reason" maxLength={500} value={form.data.reason} onChange={(event) => form.setData('reason', event.target.value)} />
            </div>
        </Modal>
    );
}
