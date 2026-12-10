import Modal from '@/components/ats/modal';
import OfficePicker from '@/components/ememo/office-picker';
import SpecimenPanel from '@/components/ememo/specimen-panel';
import { decisionNeedsNote, decisionNoteLabel, minuteDueHint } from '@/lib/ememo';
import { cn } from '@/lib/utils';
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

function Footer({
    form,
    label,
    processing,
    blocked = false,
    onCancel,
}: {
    form: string;
    label: string;
    processing: boolean;
    blocked?: boolean;
    onCancel: () => void;
}) {
    return (
        <>
            <button type="button" className="em-btn" onClick={onCancel}>
                Cancel
            </button>
            <button type="submit" form={form} className="em-btn em-btn-primary" disabled={processing || blocked}>
                {label}
            </button>
        </>
    );
}

/** For actions that carry no specimen signature but are still the officer's own word. */
function SigningRefused({ reason }: { reason?: string | null }) {
    if (!reason) return null;
    return (
        <div className="em-note em-note-bad" role="alert">
            {reason}
        </div>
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
            footer={
                <Footer
                    form="em-minute-form"
                    label="Send minute"
                    processing={processing}
                    blocked={Boolean(memo.specimen.blocked)}
                    onCancel={onCancel}
                />
            }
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
                <SigningRefused reason={memo.specimen.blocked ?? errors.signature} />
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
                        <label htmlFor="em-minute-due">Due date</label>
                        <input
                            id="em-minute-due"
                            type="date"
                            value={dueOn}
                            onChange={(event) => setDueOn(event.target.value)}
                            aria-describedby="em-minute-due-hint"
                        />
                        <span className={cn('em-hint', due?.clamped && 'em-hint-warn')} id="em-minute-due-hint" aria-live="polite">
                            {minuteDueHint(due)}
                        </span>
                        <span className="em-error" role={errors.due_on ? 'alert' : undefined}>
                            {errors.due_on}
                        </span>
                    </div>
                )}
                {clocked && canTask && (
                    <label className="em-switch">
                        <input type="checkbox" role="switch" checked={createTask} onChange={(event) => setCreateTask(event.target.checked)} /> Also
                        create a linked ATS assignment for the officers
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
            title="Bring-up (BU)"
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
            title="Create ATS assignment"
            description="The source memo link is added both ways. Progress posts back to this memo as Feedback."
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
                    <label htmlFor="em-task-description">Description (optional)</label>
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

/** FR-6.1 decision. BR-07 is enforced on the server; the dialog only explains it. */
/**
 * What goes on the minute: the officer's specimen signature, added
 * automatically. Without one on file the officer is asked to upload it first.
 */
export function SignaturePreview({ specimen, error }: { specimen: MemoDetail['specimen']; error?: string }) {
    return (
        <SpecimenPanel
            specimen={specimen}
            error={error}
            reload={['memo']}
            note="Your signature, with today’s date and time, is added to this minute. A minute cannot be edited once submitted."
        />
    );
}

export function DecisionDialog({
    memo,
    processing,
    errors,
    onCancel,
    onSubmit,
    minister,
    initialOutcome,
}: DialogProps & { minister?: boolean; initialOutcome?: string }) {
    const [outcome, setOutcome] = useState(initialOutcome ?? '');
    const [note, setNote] = useState('');
    const [decidedBy, setDecidedBy] = useState('Hon. Minister of Education and Sports');
    const [file, setFile] = useState<File | null>(null);
    const [touched, setTouched] = useState(false);
    const noteMissing = decisionNeedsNote(outcome) && note.trim() === '';
    const form = minister ? 'em-minister-decision-form' : 'em-decision-form';

    return (
        <Modal
            title={minister ? 'Record the Minister’s decision' : 'Record decision'}
            description={
                minister
                    ? 'Record the decision the Minister took on this submission. It locks once recorded and is shown on the memo history.'
                    : 'Your decision is signed and dated on the memo and cannot be changed. The memo then closes and goes back to the originator, unless you defer it.'
            }
            onClose={onCancel}
            footer={
                <Footer form={form} label="Record decision" processing={processing} blocked={Boolean(memo.specimen.blocked)} onCancel={onCancel} />
            }
        >
            <form
                id={form}
                className="ememo em-dialog-form"
                noValidate
                onSubmit={(event) => {
                    event.preventDefault();
                    setTouched(true);
                    if (outcome === '' || noteMissing || (minister && decidedBy.trim() === '')) return;
                    onSubmit(
                        minister
                            ? { outcome, note: note.trim() || null, decided_by: decidedBy.trim(), file }
                            : { outcome, note: note.trim() || null },
                    );
                }}
            >
                <fieldset className="em-toggles" aria-describedby={`${form}-outcome-error`}>
                    <legend className="em-label">
                        Decision <span className="em-req">*</span>
                    </legend>
                    {memo.decision_outcomes.map((option) => (
                        <label key={option.value} className="em-check">
                            <input
                                type="radio"
                                name={`${form}-outcome`}
                                checked={outcome === option.value}
                                onChange={() => setOutcome(option.value)}
                            />{' '}
                            {option.label}
                        </label>
                    ))}
                </fieldset>
                <span className="em-error" id={`${form}-outcome-error`} role={errors.outcome || (touched && outcome === '') ? 'alert' : undefined}>
                    {errors.outcome ?? (touched && outcome === '' ? 'Choose a decision.' : '')}
                </span>
                {minister && (
                    <div className="em-field">
                        <label htmlFor={`${form}-by`}>
                            Decided by <span className="em-req">*</span>
                        </label>
                        <input
                            id={`${form}-by`}
                            type="text"
                            maxLength={255}
                            value={decidedBy}
                            onChange={(event) => setDecidedBy(event.target.value)}
                        />
                        <span className="em-error" role={errors.decided_by ? 'alert' : undefined}>
                            {errors.decided_by}
                        </span>
                    </div>
                )}
                <div className="em-field">
                    <label htmlFor={`${form}-note`}>
                        {decisionNoteLabel(outcome)} {decisionNeedsNote(outcome) && <span className="em-req">*</span>}
                    </label>
                    <textarea
                        id={`${form}-note`}
                        rows={3}
                        maxLength={2000}
                        value={note}
                        onChange={(event) => setNote(event.target.value)}
                        aria-invalid={errors.note || (touched && noteMissing) ? true : undefined}
                    />
                    <span className="em-error" role={errors.note || (touched && noteMissing) ? 'alert' : undefined}>
                        {errors.note ?? (touched && noteMissing ? `${decisionNoteLabel(outcome)} is required for this decision.` : '')}
                    </span>
                </div>
                {minister ? (
                    <SigningRefused reason={memo.specimen.blocked ?? errors.signature} />
                ) : (
                    <SignaturePreview specimen={memo.specimen} error={errors.signature} />
                )}
                {minister && (
                    <div className="em-field">
                        <label htmlFor={`${form}-file`}>Signed copy (optional)</label>
                        <input
                            id={`${form}-file`}
                            type="file"
                            accept=".pdf,.jpg,.jpeg,.png"
                            onChange={(event) => setFile(event.target.files?.[0] ?? null)}
                        />
                        <span className="em-error" role={errors.file ? 'alert' : undefined}>
                            {errors.file}
                        </span>
                    </div>
                )}
            </form>
        </Modal>
    );
}

/** FR-4.2 route for advice. */
export function AdviceDialog({ processing, errors, onCancel, onSubmit }: Omit<DialogProps, 'memo'>) {
    const [office, setOffice] = useState<Office | null>(null);
    const [question, setQuestion] = useState('');
    const [touched, setTouched] = useState(false);

    return (
        <Modal
            title="Route for advice"
            description="The office returns a brief in the thread. The memo stays at the gateway until you place it."
            onClose={onCancel}
            footer={<Footer form="em-advice-form" label="Send for advice" processing={processing} onCancel={onCancel} />}
        >
            <form
                id="em-advice-form"
                className="ememo em-dialog-form"
                noValidate
                onSubmit={(event) => {
                    event.preventDefault();
                    setTouched(true);
                    if (office && question.trim() !== '') onSubmit({ position_id: office.id, question: question.trim() });
                }}
            >
                <OfficePicker
                    id="em-advice-office"
                    label={
                        <>
                            Seek advice from <span className="em-req">*</span>
                        </>
                    }
                    offices={office ? [office] : []}
                    placeholder={office ? '' : 'Type an office title'}
                    searchUrl={route('ememo.offices.search')}
                    onAdd={(chosen) => setOffice(chosen)}
                    onRemove={() => setOffice(null)}
                    error={errors.position_id ?? (touched && !office ? 'Choose the office to ask.' : undefined)}
                />
                <div className="em-field">
                    <label htmlFor="em-advice-question">
                        Question <span className="em-req">*</span>
                    </label>
                    <textarea
                        id="em-advice-question"
                        rows={3}
                        maxLength={2000}
                        value={question}
                        onChange={(event) => setQuestion(event.target.value)}
                    />
                    <span className="em-error" role={errors.question || (touched && question.trim() === '') ? 'alert' : undefined}>
                        {errors.question ?? (touched && question.trim() === '' ? 'Write what you need advice on.' : '')}
                    </span>
                </div>
            </form>
        </Modal>
    );
}
