import Modal from '@/components/ats/modal';
import { useForm } from '@inertiajs/react';
import { useState } from 'react';
import LookupField from './lookup-field';
import SaveNotice, { messageOf } from './save-notice';
import type { Option, PositionRecord } from './types';

export default function MergeModal({ position, onClose }: { position: PositionRecord; onClose: () => void }) {
    const [into, setInto] = useState<Option | null>(null);
    const form = useForm({ into_position_id: null as number | null, reason: '' });
    const needsConfirming = messageOf(form.errors, 'confirm') !== undefined;
    const save = () => {
        form.transform((data) => ({ ...data, confirmed: needsConfirming }));
        form.post(route('admin.positions.merge', position.id), { onSuccess: onClose });
    };

    return (
        <Modal
            title={`Merge ${position.title}`}
            description="Use this when the same post was entered twice. Its holders, reporting lines, search words and open memos move to the position you keep. This one is switched off but stays on old records. You cannot undo a merge."
            className="government-flat admin-flat-modal"
            onClose={onClose}
            footer={
                <>
                    <button type="button" className="btn btn-ghost" onClick={onClose}>
                        Cancel
                    </button>
                    <button type="button" className="btn btn-danger" disabled={form.processing} onClick={save}>
                        {needsConfirming ? 'Merge anyway' : 'Merge'}
                    </button>
                </>
            }
        >
            <SaveNotice errors={form.errors} />
            <LookupField
                label="Position to keep *"
                endpoint={route('admin.positions.search', { except: position.id })}
                value={into}
                onChange={(option) => {
                    setInto(option);
                    form.setData('into_position_id', option?.id ?? null);
                    form.clearErrors();
                }}
                placeholder="Search by position, abbreviation or holder"
            />
            <div className="field">
                <label htmlFor="merge-reason">Reason *</label>
                <input id="merge-reason" maxLength={500} value={form.data.reason} onChange={(event) => form.setData('reason', event.target.value)} />
            </div>
        </Modal>
    );
}
