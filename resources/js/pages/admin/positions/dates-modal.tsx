import Modal from '@/components/ats/modal';
import { Check } from '@/components/icons';
import { useForm } from '@inertiajs/react';
import type { OpenAppointment } from './end-modal';
import SaveNotice from './save-notice';

/** Correct when an officer took the post, or set or clear their last day. */
export default function DatesModal({ appointment, onClose }: { appointment: OpenAppointment; onClose: () => void }) {
    const form = useForm({ starts_on: appointment.starts_on ?? '', ends_on: appointment.ends_on ?? '', reason: '' });

    return (
        <Modal
            title={`Dates of ${appointment.name}`}
            className="government-flat admin-flat-modal"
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
                        onClick={() => form.put(route('admin.appointments.update', appointment.id), { preserveScroll: true, onSuccess: onClose })}
                    >
                        <Check aria-hidden="true" /> {form.processing ? 'Saving…' : 'Save dates'}
                    </button>
                </>
            }
        >
            <SaveNotice errors={form.errors} />
            <div className="field">
                <label htmlFor="dates-start">In the post from *</label>
                <input id="dates-start" type="date" value={form.data.starts_on} onChange={(event) => form.setData('starts_on', event.target.value)} />
            </div>
            <div className="field">
                <label htmlFor="dates-end">Last day</label>
                <input id="dates-end" type="date" value={form.data.ends_on} onChange={(event) => form.setData('ends_on', event.target.value)} />
                <div className="field-help">Leave empty if there is no end date.</div>
            </div>
            <div className="field">
                <label htmlFor="dates-reason">Reason *</label>
                <input id="dates-reason" maxLength={500} value={form.data.reason} onChange={(event) => form.setData('reason', event.target.value)} />
            </div>
        </Modal>
    );
}
