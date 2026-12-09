import Modal from '@/components/ats/modal';
import OfficePicker from '@/components/ememo/office-picker';
import { minuteDueHint } from '@/lib/ememo';
import type { MemoDetail, Office } from '@/types/ememo';
import { useEffect, useState } from 'react';

type Errors = Record<string, string>;
type Payload = Record<string, unknown>;

interface DialogProps {
    memo: MemoDetail;
    processing: boolean;
    errors: Errors;
    onCancel: () => void;
    onSubmit: (data: Payload) => void;
}

function Footer({ form, label, processing, onCancel }: { form: string; label: string; processing: boolean; onCancel: () => void }) {
    return (
        <>
            <button type="button" className="em-btn" onClick={onCancel}>
                Cancel
            </button>
            <button type="submit" form={form} className="em-btn em-btn-primary" disabled={processing}>
                {label}
            </button>
        </>
    );
}

/** FR-5.1 minute, with the BR-12 due date explained before sending. */
export function MinuteDialog({ memo, processing, errors, onCancel, onSubmit, canTask }: DialogProps & { canTask: boolean }) {
    const options = memo.minute_options!;
    const [offices, setOffices] = useState<Office[]>([]);
    const [people, setPeople] = useState<Office[]>([]);
    const [action, setAction] = useState(options.actions[0]?.value ?? 'for_action');
    const [phrase, setPhrase] = useState('');
    const [body, setBody] = useState('');
    const [dueOn, setDueOn] = useState(options.default_due_on);
    const [createTask, setCreateTask] = useState(false);
    const [due, setDue] = useState<{ due: string; ceiling: string | null; clamped: boolean } | null>(null);
    const [touched, setTouched] = useState(false);
    const clocked = action !== 'for_information';
    const none = offices.length + people.length === 0;

    useEffect(() => {
        if (!clocked) return;
        const controller = new AbortController();
        fetch(`${route('ememo.minute.due', memo.uuid)}?due_on=${encodeURIComponent(dueOn)}`, {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
            signal: controller.signal,
        })
            .then((response) => (response.ok ? response.json() : null))
            .then(setDue)
            .catch(() => undefined);
        return () => controller.abort();
    }, [dueOn, clocked, memo.uuid]);

    return (
        <Modal
            title="Minute this memo"
            description="Each office or officer you minute to gets the memo and, unless it is for information, their own clock."
            onClose={onCancel}
            footer={<Footer form="em-minute-form" label="Send minute" processing={processing} onCancel={onCancel} />}
        >
            <form
                id="em-minute-form"
                className="ememo em-dialog-form"
                noValidate
                onSubmit={(event) => {
                    event.preventDefault();
                    setTouched(true);
                    if (none || body.trim() === '') return;
                    onSubmit({
                        targets: [
                            ...offices.map((office) => ({ type: 'position', id: office.id })),
                            ...people.map((person) => ({ type: 'user', id: person.id })),
                        ],
                        body: body.trim(),
                        phrase_id: phrase ? Number(phrase) : null,
                        action_type: action,
                        due_on: clocked ? dueOn : null,
                        create_task: clocked && createTask,
                    });
                }}
            >
                <OfficePicker
                    id="em-minute-offices"
                    label="Offices"
                    offices={offices}
                    placeholder="Type an office title"
                    searchUrl={route('ememo.offices.search')}
                    onAdd={(office) => setOffices([...offices, office].slice(0, 10))}
                    onRemove={(id) => setOffices(offices.filter((office) => office.id !== id))}
                />
                <OfficePicker
                    id="em-minute-people"
                    label="Named officers"
                    offices={people}
                    placeholder="Type a name"
                    searchUrl={route('ememo.people.search')}
                    onAdd={(person) => setPeople([...people, person].slice(0, 10))}
                    onRemove={(id) => setPeople(people.filter((person) => person.id !== id))}
                    error={errors.targets ?? (touched && none ? 'Choose at least one office or officer.' : undefined)}
                />
                <fieldset className="em-toggles">
                    <legend className="em-label">Action</legend>
                    {options.actions.map((option) => (
                        <label key={option.value} className="em-check">
                            <input type="radio" name="em-minute-action" checked={action === option.value} onChange={() => setAction(option.value)} />{' '}
                            {option.label}
                        </label>
                    ))}
                </fieldset>
                {options.phrases.length > 0 && (
                    <div className="em-field">
                        <label htmlFor="em-minute-phrase">Standard phrase (optional)</label>
                        <select
                            id="em-minute-phrase"
                            value={phrase}
                            onChange={(event) => {
                                setPhrase(event.target.value);
                                const chosen = options.phrases.find((option) => String(option.value) === event.target.value);
                                if (chosen && body.trim() === '') setBody(chosen.label);
                            }}
                        >
                            <option value="">None</option>
                            {options.phrases.map((option) => (
                                <option key={option.value} value={option.value}>
                                    {option.label}
                                </option>
                            ))}
                        </select>
                    </div>
                )}
                <div className="em-field">
                    <label htmlFor="em-minute-body">
                        Minute <span className="em-req">*</span>
                    </label>
                    <textarea
                        id="em-minute-body"
                        rows={3}
                        maxLength={2000}
                        value={body}
                        onChange={(event) => setBody(event.target.value)}
                        aria-invalid={errors.body || (touched && body.trim() === '') ? true : undefined}
                    />
                    <span className="em-error" role={errors.body ? 'alert' : undefined}>
                        {errors.body ?? (touched && body.trim() === '' ? 'Write the minute.' : '')}
                    </span>
                </div>
                {clocked && (
                    <div className="em-field">
                        <label htmlFor="em-minute-due">Due by</label>
                        <input
                            id="em-minute-due"
                            type="date"
                            value={dueOn}
                            onChange={(event) => setDueOn(event.target.value)}
                            aria-describedby="em-minute-due-hint"
                        />
                        <span className={`em-hint${due?.clamped ? 'em-hint-warn' : ''}`} id="em-minute-due-hint" aria-live="polite">
                            {minuteDueHint(due)}
                        </span>
                        <span className="em-error" role={errors.due_on ? 'alert' : undefined}>
                            {errors.due_on}
                        </span>
                    </div>
                )}
                {clocked && canTask && (
                    <label className="em-check">
                        <input type="checkbox" checked={createTask} onChange={(event) => setCreateTask(event.target.checked)} /> Also create a linked
                        ATS assignment for the officers
                    </label>
                )}
                {errors.create_task && (
                    <span className="em-error" role="alert">
                        {errors.create_task}
                    </span>
                )}
            </form>
        </Modal>
    );
}

/** FR-5.5 bring-up. */
export function BringUpDialog({ processing, errors, onCancel, onSubmit }: Omit<DialogProps, 'memo'>) {
    const tomorrow = new Date(Date.now() + 86_400_000).toISOString().slice(0, 10);
    const [on, setOn] = useState(tomorrow);
    const [reason, setReason] = useState('follow_up');
    const [note, setNote] = useState('');

    return (
        <Modal
            title="Bring up this memo"
            description="The memo returns to your Needs my action folder on the date you choose."
            onClose={onCancel}
            footer={<Footer form="em-bring-up-form" label="Set bring-up" processing={processing} onCancel={onCancel} />}
        >
            <form
                id="em-bring-up-form"
                className="ememo em-dialog-form"
                noValidate
                onSubmit={(event) => {
                    event.preventDefault();
                    onSubmit({ bring_up_on: on, reason, note: note.trim() || null });
                }}
            >
                <div className="em-field">
                    <label htmlFor="em-bring-up-on">
                        Bring up on <span className="em-req">*</span>
                    </label>
                    <input
                        id="em-bring-up-on"
                        type="date"
                        min={tomorrow}
                        value={on}
                        onChange={(event) => setOn(event.target.value)}
                        aria-invalid={errors.bring_up_on ? true : undefined}
                    />
                    <span className="em-error" role={errors.bring_up_on ? 'alert' : undefined}>
                        {errors.bring_up_on}
                    </span>
                </div>
                <fieldset className="em-toggles">
                    <legend className="em-label">Reason</legend>
                    <label className="em-check">
                        <input type="radio" name="em-bring-up-reason" checked={reason === 'follow_up'} onChange={() => setReason('follow_up')} />{' '}
                        Follow up
                    </label>
                    <label className="em-check">
                        <input
                            type="radio"
                            name="em-bring-up-reason"
                            checked={reason === 'external_input'}
                            onChange={() => setReason('external_input')}
                        />{' '}
                        Awaiting external input (pauses your clock until then)
                    </label>
                </fieldset>
                <div className="em-field">
                    <label htmlFor="em-bring-up-note">Note to yourself (optional)</label>
                    <textarea id="em-bring-up-note" rows={2} maxLength={500} value={note} onChange={(event) => setNote(event.target.value)} />
                </div>
            </form>
        </Modal>
    );
}

/** FR-5.3 linked ATS assignment without a minute. */
export function TaskDialog({ memo, processing, errors, onCancel, onSubmit }: DialogProps) {
    const [title, setTitle] = useState(`${memo.reference ? `${memo.reference}: ` : ''}${memo.subject}`.slice(0, 255));
    const [description, setDescription] = useState('');
    const [people, setPeople] = useState<Office[]>([]);
    const [dueOn, setDueOn] = useState('');
    const [touched, setTouched] = useState(false);

    return (
        <Modal
            title="Create a linked ATS assignment"
            description="Progress on the assignment is posted to this memo’s thread as Feedback."
            onClose={onCancel}
            footer={<Footer form="em-task-form" label="Create assignment" processing={processing} onCancel={onCancel} />}
        >
            <form
                id="em-task-form"
                className="ememo em-dialog-form"
                noValidate
                onSubmit={(event) => {
                    event.preventDefault();
                    setTouched(true);
                    if (people.length === 0 || title.trim() === '') return;
                    onSubmit({
                        title: title.trim(),
                        description: description.trim() || null,
                        assigned_to_user_ids: people.map((person) => person.id),
                        due_on: dueOn || null,
                    });
                }}
            >
                <div className="em-field">
                    <label htmlFor="em-task-title">
                        Title <span className="em-req">*</span>
                    </label>
                    <input id="em-task-title" type="text" maxLength={255} value={title} onChange={(event) => setTitle(event.target.value)} />
                    <span className="em-error" role={errors.title ? 'alert' : undefined}>
                        {errors.title}
                    </span>
                </div>
                <OfficePicker
                    id="em-task-people"
                    label={
                        <>
                            Officers <span className="em-req">*</span>
                        </>
                    }
                    offices={people}
                    placeholder="Type a name"
                    searchUrl={route('ememo.people.search')}
                    onAdd={(person) => setPeople([...people, person].slice(0, 20))}
                    onRemove={(id) => setPeople(people.filter((person) => person.id !== id))}
                    error={errors.assigned_to_user_ids ?? (touched && people.length === 0 ? 'Choose at least one officer.' : undefined)}
                />
                <div className="em-field">
                    <label htmlFor="em-task-description">Instructions (optional)</label>
                    <textarea
                        id="em-task-description"
                        rows={3}
                        maxLength={4000}
                        value={description}
                        onChange={(event) => setDescription(event.target.value)}
                    />
                </div>
                <div className="em-field">
                    <label htmlFor="em-task-due">Due date (optional)</label>
                    <input id="em-task-due" type="date" value={dueOn} onChange={(event) => setDueOn(event.target.value)} />
                    <span className="em-error" role={errors.due_on ? 'alert' : undefined}>
                        {errors.due_on}
                    </span>
                </div>
            </form>
        </Modal>
    );
}
