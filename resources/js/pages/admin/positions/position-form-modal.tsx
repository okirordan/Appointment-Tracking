import Modal from '@/components/ats/modal';
import { Check } from '@/components/icons';
import { useForm } from '@inertiajs/react';
import { useState } from 'react';
import LookupField from './lookup-field';
import SaveNotice, { messageOf } from './save-notice';
import type { Option, PositionFormOptions, PositionRecord } from './types';

interface Props {
    position: PositionRecord | null;
    options: PositionFormOptions;
    onClose: () => void;
}

export default function PositionFormModal({ position, options, onClose }: Props) {
    const form = useForm({
        title: position?.title ?? '',
        official_title: position?.official_title ?? '',
        abbreviation: position?.abbreviation ?? '',
        organizational_unit_id: String(position?.organizational_unit_id ?? ''),
        role_id: String(position?.role_id ?? ''),
        supervisor_position_id: position?.supervisor_position_id ?? null,
        hierarchy_level: String(position?.hierarchy_level ?? ''),
        is_head: position?.is_head ?? false,
        capacity: String(position?.capacity ?? ''),
    });
    const [supervisor, setSupervisor] = useState<Option | null>(
        position?.supervisor_position_id ? { id: position.supervisor_position_id, label: position.supervisor ?? 'Position' } : null,
    );
    const needsConfirming = messageOf(form.errors, 'confirm') !== undefined;
    // A warning is about the values it was given for, so any edit asks the server again.
    const set = (values: Partial<typeof form.data>) => {
        form.setData((current) => ({ ...current, ...values }));
        form.clearErrors();
    };
    const save = () => {
        form.transform((data) => ({ ...data, confirmed: needsConfirming }));
        const visit = { onSuccess: onClose, preserveScroll: true };
        if (position === null) form.post(route('admin.positions.store'), visit);
        else form.put(route('admin.positions.update', position.id), visit);
    };
    const unitMissing = position?.organizational_unit_id && !options.units.some((unit) => unit.id === position.organizational_unit_id);

    return (
        <Modal
            title={position === null ? 'Add position' : `Edit ${position.title}`}
            size="wide"
            className="government-flat admin-flat-modal"
            onClose={onClose}
            footer={
                <>
                    <button type="button" className="btn btn-ghost" onClick={onClose}>
                        Cancel
                    </button>
                    <button type="button" className="btn btn-primary" disabled={form.processing} onClick={save}>
                        <Check aria-hidden="true" /> {form.processing ? 'Saving…' : needsConfirming ? 'Save anyway' : 'Save position'}
                    </button>
                </>
            }
        >
            <SaveNotice errors={form.errors} />
            <div className="two-col">
                <div className="field">
                    <label htmlFor="pos-title">Position *</label>
                    <input
                        id="pos-title"
                        value={form.data.title}
                        maxLength={255}
                        placeholder="e.g. Senior IT Officer"
                        onChange={(event) => set({ title: event.target.value })}
                    />
                    <div className="field-help">The name of the post in the approved structure.</div>
                </div>
                <div className="field">
                    <label htmlFor="pos-abbreviation">Abbreviation</label>
                    <input
                        id="pos-abbreviation"
                        value={form.data.abbreviation}
                        maxLength={40}
                        placeholder="e.g. SITO or C/LEIT"
                        onChange={(event) => set({ abbreviation: event.target.value })}
                    />
                    {position?.suggested_abbreviation && form.data.abbreviation === '' ? (
                        <button
                            type="button"
                            className="btn btn-ghost self-start"
                            onClick={() => set({ abbreviation: position.suggested_abbreviation ?? '' })}
                        >
                            Use {position.suggested_abbreviation}
                        </button>
                    ) : (
                        <div className="field-help">Shown on memos and letters, and used to find the post.</div>
                    )}
                </div>
            </div>
            <div className="two-col">
                <div className="field">
                    <label htmlFor="pos-official">Title on documents</label>
                    <input
                        id="pos-official"
                        value={form.data.official_title}
                        maxLength={255}
                        placeholder="Same as the position"
                        onChange={(event) => set({ official_title: event.target.value })}
                    />
                    <div className="field-help">Only if the holder signs with a different title.</div>
                </div>
                <div className="field">
                    <label htmlFor="pos-level">Grade *</label>
                    <select id="pos-level" value={form.data.hierarchy_level} onChange={(event) => set({ hierarchy_level: event.target.value })}>
                        <option value="">Select grade</option>
                        {options.levels.map((level) => (
                            <option key={level.id} value={level.id}>
                                {level.label}
                            </option>
                        ))}
                        {position && !options.levels.some((level) => level.id === position.hierarchy_level) && (
                            <option value={position.hierarchy_level}>{position.level}</option>
                        )}
                    </select>
                </div>
            </div>
            <div className="field">
                <label htmlFor="pos-unit">Office *</label>
                <select
                    id="pos-unit"
                    value={form.data.organizational_unit_id}
                    onChange={(event) => set({ organizational_unit_id: event.target.value })}
                >
                    <option value="">Select office</option>
                    {unitMissing && <option value={position.organizational_unit_id ?? ''}>{position.office} (not in use)</option>}
                    {options.units.map((unit) => (
                        <option key={unit.id} value={unit.id}>
                            {unit.label}
                        </option>
                    ))}
                </select>
            </div>
            <LookupField
                label="Reports to"
                endpoint={route('admin.positions.search', { except: position?.id ?? 0 })}
                value={supervisor}
                onChange={(option) => {
                    setSupervisor(option);
                    set({ supervisor_position_id: option?.id ?? null });
                }}
                placeholder="Search by position, abbreviation or holder"
                error={form.errors.supervisor_position_id}
            />
            <div className="two-col">
                <div className="field">
                    <label htmlFor="pos-role">System access *</label>
                    <select id="pos-role" value={form.data.role_id} onChange={(event) => set({ role_id: event.target.value })}>
                        <option value="">Select access</option>
                        {position?.role_id && !options.roles.some((role) => role.id === position.role_id) && (
                            <option value={position.role_id}>{position.role}</option>
                        )}
                        {options.roles.map((role) => (
                            <option key={role.id} value={role.id}>
                                {role.label}
                            </option>
                        ))}
                    </select>
                    <div className="field-help">Given to whoever holds the post.</div>
                </div>
                <div className="field">
                    <label htmlFor="pos-capacity">Number of holders</label>
                    <input
                        id="pos-capacity"
                        type="number"
                        min={1}
                        max={500}
                        value={form.data.capacity}
                        placeholder="No limit"
                        onChange={(event) => set({ capacity: event.target.value })}
                    />
                    <div className="field-help">You are warned before more officers are assigned.</div>
                </div>
            </div>
            <label className="flex items-center gap-2 text-sm">
                <input type="checkbox" checked={form.data.is_head} onChange={(event) => set({ is_head: event.target.checked })} />
                Head of this office
            </label>
        </Modal>
    );
}
