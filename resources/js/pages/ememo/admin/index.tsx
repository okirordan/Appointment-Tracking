import Modal from '@/components/ats/modal';
import EMemoLayout from '@/components/ememo/layout';
import OfficePicker from '@/components/ememo/office-picker';
import { FieldError, useViewOnly } from '@/components/ememo/registry-parts';
import RichTextEditor from '@/components/ememo/rich-text-editor';
import { Landmark, Pencil, Plus, Save, Trash2, X } from '@/components/icons';
import { cn } from '@/lib/utils';
import { router, useForm } from '@inertiajs/react';
import { useEffect, useRef, useState, type FormEvent, type ReactNode } from 'react';

export interface Setting {
    key: string;
    type: 'int' | 'bool' | 'time' | 'string' | 'days' | 'pattern';
    label: string;
    value: string;
    default: string;
}

interface Option {
    value: string;
    label: string;
}

interface Holiday {
    id: number;
    date: string;
    label: string;
    name: string;
    past: boolean;
}

interface Gateway {
    id: number;
    principal_position_id: number;
    office: string;
    reports_to: string | null;
    gateway_unit_id: number;
    unit: string | null;
    active: boolean;
}

interface OfficeRef {
    id: number;
    label: string;
}

interface Category {
    id: number;
    name: string;
    extra_thru: OfficeRef[];
    funds_check: boolean;
    funds_check_office: OfficeRef | null;
    active: boolean;
    sort_order: number;
}

interface Phrase {
    id: number;
    text: string;
    sort_order: number;
    active: boolean;
}

interface Letterhead {
    id: number;
    organizational_unit_id: number | null;
    unit: string | null;
    line_1: string;
    line_2: string | null;
    address: string | null;
    active: boolean;
}

interface Template {
    id: number;
    name: string;
    type: string | null;
    body_html: string;
    active: boolean;
}

interface Signature {
    id: number;
    owner: string | null;
    title: string | null;
    since: string | null;
    delegates: { id: number; name: string | null; starts_on: string | null; ends_on: string | null }[];
}

interface Props {
    settings: Setting[];
    priorities: Option[];
    types: Option[];
    holidays: Holiday[];
    gateways: Gateway[];
    units: { id: number; name: string }[];
    categories: Category[];
    phrases: Phrase[];
    letterheads: Letterhead[];
    templates: Template[];
    signatures: Signature[];
}

const DAYS = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];

/** E12: e-Memo settings. Offices and reporting lines come from ATS; every change here is audited. */
export default function EMemoSettings(props: Props) {
    const { settings, priorities, types, holidays, gateways, units, categories, phrases, letterheads, templates, signatures } = props;
    const viewOnly = useViewOnly();
    const [holiday, setHoliday] = useState<Holiday | 'new' | null>(null);
    const [gateway, setGateway] = useState<Gateway | 'new' | null>(null);
    const [category, setCategory] = useState<Category | 'new' | null>(null);
    const [phrase, setPhrase] = useState<Phrase | 'new' | null>(null);
    const [letterhead, setLetterhead] = useState<Letterhead | 'new' | null>(null);
    const [template, setTemplate] = useState<Template | 'new' | null>(null);
    const [delegateFor, setDelegateFor] = useState<Signature | null>(null);
    const byKey = Object.fromEntries(settings.map((setting) => [setting.key, setting]));
    const typeLabel = (value: string | null) => types.find((type) => type.value === value)?.label ?? 'Any type';

    return (
        <EMemoLayout title="e-Memo settings" active="ememo-dashboard" folder="admin">
            <div className="em-page-head">
                <div>
                    <h1>Settings</h1>
                    <p className="em-sub">Changes are audited. Offices and reporting lines come from ATS.</p>
                </div>
            </div>

            <div className="em-grid em-admin-grid">
                <SettingsCard
                    id="em-admin-tat"
                    title="Turnaround time rules"
                    className="em-span-6"
                    settings={byKey}
                    keys={[
                        ...priorities.flatMap((priority) => [`ememo.tat.${priority.value}_days`, `ememo.reminders.${priority.value}_red_minutes`]),
                        'ememo.tat.gateway_days',
                        'ememo.orange_threshold_percent',
                        'ememo.office_hours.start',
                        'ememo.office_hours.end',
                        'ememo.working_days',
                        'ememo.escalation.second_level',
                        'ememo.reopen_window_days',
                        'ememo.clarification.reminder_hours',
                    ]}
                    viewOnly={viewOnly}
                >
                    {(field) => (
                        <>
                            <div className="em-table-wrap">
                                <table className="em-table">
                                    <caption className="em-sr">Turnaround and reminders by priority</caption>
                                    <thead>
                                        <tr>
                                            <th scope="col">Priority</th>
                                            <th scope="col">Turnaround (working days)</th>
                                            <th scope="col">Remind once overdue, every (working minutes)</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {priorities.map((priority) => (
                                            <tr key={priority.value}>
                                                <th scope="row">{priority.label}</th>
                                                <td>
                                                    {field(`ememo.tat.${priority.value}_days`, {
                                                        bare: true,
                                                        label: `${priority.label} turnaround in working days`,
                                                    })}
                                                </td>
                                                <td>
                                                    {field(`ememo.reminders.${priority.value}_red_minutes`, {
                                                        bare: true,
                                                        label: `${priority.label} reminder interval in working minutes`,
                                                    })}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                            <div className="em-dcard-body em-grid">
                                <div className="em-span-6">{field('ememo.tat.gateway_days')}</div>
                                <div className="em-span-6">{field('ememo.orange_threshold_percent')}</div>
                                <div className="em-span-6">{field('ememo.office_hours.start')}</div>
                                <div className="em-span-6">{field('ememo.office_hours.end')}</div>
                                <div className="em-span-12">{field('ememo.working_days')}</div>
                                <div className="em-span-6">{field('ememo.escalation.second_level')}</div>
                                <div className="em-span-6">{field('ememo.reopen_window_days')}</div>
                                <div className="em-span-12">{field('ememo.clarification.reminder_hours')}</div>
                            </div>
                        </>
                    )}
                </SettingsCard>

                <section className="em-dcard em-span-6" aria-labelledby="em-admin-holidays">
                    <div className="em-dcard-head">
                        <h3 id="em-admin-holidays">Public holidays</h3>
                        <button type="button" className="em-btn em-btn-sm" disabled={viewOnly} onClick={() => setHoliday('new')}>
                            <Plus aria-hidden="true" /> Add
                        </button>
                    </div>
                    {holidays.length === 0 ? (
                        <p className="em-empty">No holiday yet. Clocks count every weekday until holidays are added.</p>
                    ) : (
                        <div className="em-table-wrap">
                            <table className="em-table">
                                <caption className="em-sr">Public holidays</caption>
                                <tbody>
                                    {holidays.map((row) => (
                                        <tr key={row.id} className={cn(row.past && 'em-row-muted')}>
                                            <td className="em-nowrap">{row.label}</td>
                                            <td>{row.name}</td>
                                            <td className="em-cell-actions">
                                                <button
                                                    type="button"
                                                    className="em-btn em-btn-sm"
                                                    disabled={viewOnly}
                                                    aria-label={`Edit ${row.name}`}
                                                    onClick={() => setHoliday(row)}
                                                >
                                                    <Pencil aria-hidden="true" />
                                                </button>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                    <p className="em-dcard-foot">Verify each year against the gazetted list.</p>
                </section>

                <section className="em-dcard em-span-6" aria-labelledby="em-admin-gateways">
                    <div className="em-dcard-head">
                        <h3 id="em-admin-gateways">Offices and gateways</h3>
                        <button type="button" className="em-btn em-btn-sm" disabled={viewOnly} onClick={() => setGateway('new')}>
                            <Plus aria-hidden="true" /> Add gateway
                        </button>
                    </div>
                    {gateways.length === 0 ? (
                        <p className="em-empty">No office has a gateway. Memos go straight to the office addressed.</p>
                    ) : (
                        <div className="em-table-wrap">
                            <table className="em-table">
                                <caption className="em-sr">Offices with a gateway</caption>
                                <thead>
                                    <tr>
                                        <th scope="col">Office</th>
                                        <th scope="col">Reports to</th>
                                        <th scope="col">Gateway</th>
                                        <th scope="col">
                                            <span className="em-sr">Edit</span>
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {gateways.map((row) => (
                                        <tr key={row.id}>
                                            <td>{row.office}</td>
                                            <td>{row.reports_to ?? '—'}</td>
                                            <td>
                                                <GatewaySwitch gateway={row} disabled={viewOnly} />
                                            </td>
                                            <td className="em-cell-actions">
                                                <button
                                                    type="button"
                                                    className="em-btn em-btn-sm"
                                                    disabled={viewOnly}
                                                    aria-label={`Edit the gateway for ${row.office}`}
                                                    onClick={() => setGateway(row)}
                                                >
                                                    <Pencil aria-hidden="true" />
                                                </button>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                    <p className="em-dcard-foot">Memos to an office with a gateway wait in the gateway queue first. Confidential memos bypass it.</p>
                </section>

                <section className="em-dcard em-span-6" aria-labelledby="em-admin-categories">
                    <div className="em-dcard-head">
                        <h3 id="em-admin-categories">Categories and rules</h3>
                        <button type="button" className="em-btn em-btn-sm" disabled={viewOnly} onClick={() => setCategory('new')}>
                            <Plus aria-hidden="true" /> Add
                        </button>
                    </div>
                    {categories.length === 0 ? (
                        <p className="em-empty">No category yet.</p>
                    ) : (
                        <div className="em-table-wrap">
                            <table className="em-table">
                                <caption className="em-sr">Memo categories</caption>
                                <thead>
                                    <tr>
                                        <th scope="col">Category</th>
                                        <th scope="col">Extra Thru</th>
                                        <th scope="col">Funds check</th>
                                        <th scope="col">
                                            <span className="em-sr">Edit</span>
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {categories.map((row) => (
                                        <tr key={row.id}>
                                            <td>
                                                {row.name} {!row.active && <span className="em-tag">Retired</span>}
                                            </td>
                                            <td>{row.extra_thru.length === 0 ? '—' : row.extra_thru.map((office) => office.label).join(', ')}</td>
                                            <td>{row.funds_check ? `✓ ${row.funds_check_office?.label ?? ''}` : '—'}</td>
                                            <td className="em-cell-actions">
                                                <button
                                                    type="button"
                                                    className="em-btn em-btn-sm"
                                                    disabled={viewOnly}
                                                    aria-label={`Edit ${row.name}`}
                                                    onClick={() => setCategory(row)}
                                                >
                                                    <Pencil aria-hidden="true" />
                                                </button>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </section>

                <section className="em-dcard em-span-6" aria-labelledby="em-admin-phrases">
                    <div className="em-dcard-head">
                        <h3 id="em-admin-phrases">Minute phrases</h3>
                        <button type="button" className="em-btn em-btn-sm" disabled={viewOnly} onClick={() => setPhrase('new')}>
                            <Plus aria-hidden="true" /> Add
                        </button>
                    </div>
                    <div className="em-dcard-body">
                        {phrases.length === 0 ? (
                            <p className="em-empty">No standard phrase yet.</p>
                        ) : (
                            <ul className="em-phrase-list">
                                {phrases.map((row) => (
                                    <li key={row.id}>
                                        <button
                                            type="button"
                                            className={cn('em-chip em-chip-button', !row.active && 'em-chip-off')}
                                            disabled={viewOnly}
                                            onClick={() => setPhrase(row)}
                                            aria-label={`Edit phrase: ${row.text}${row.active ? '' : ' (retired)'}`}
                                        >
                                            {row.text}
                                            <Pencil aria-hidden="true" />
                                        </button>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </div>
                </section>

                <section className="em-dcard em-span-6" aria-labelledby="em-admin-letterheads">
                    <div className="em-dcard-head">
                        <h3 id="em-admin-letterheads">Letterheads and signatures</h3>
                        <button type="button" className="em-btn em-btn-sm" disabled={viewOnly} onClick={() => setLetterhead('new')}>
                            <Plus aria-hidden="true" /> Add letterhead
                        </button>
                    </div>
                    <div className="em-dcard-body">
                        {letterheads.length === 0 ? (
                            <p className="em-empty">No letterhead yet. Memos print the Ministry heading.</p>
                        ) : (
                            <ul className="em-letterheads">
                                {letterheads.map((row) => (
                                    <li key={row.id} className={cn(!row.active && 'em-row-muted')}>
                                        <Landmark aria-hidden="true" />
                                        <span>
                                            <strong>{row.line_1}</strong>
                                            {row.line_2 && <span className="em-sub"> · {row.line_2}</span>}
                                            <span className="em-sub"> · {row.unit ?? 'Any unit'}</span>
                                            {!row.active && <span className="em-tag">Retired</span>}
                                        </span>
                                        <button
                                            type="button"
                                            className="em-btn em-btn-sm"
                                            disabled={viewOnly}
                                            aria-label={`Edit letterhead ${row.line_1}`}
                                            onClick={() => setLetterhead(row)}
                                        >
                                            <Pencil aria-hidden="true" />
                                        </button>
                                    </li>
                                ))}
                            </ul>
                        )}
                        <h4 className="em-section-title">Signature images</h4>
                        {signatures.length === 0 ? (
                            <p className="em-empty">No officer has a specimen signature on file yet.</p>
                        ) : (
                            <ul className="em-signatures">
                                {signatures.map((row) => (
                                    <li key={row.id}>
                                        <div>
                                            <strong>{row.owner}</strong>
                                            {row.title && <span className="em-sub"> · {row.title}</span>}
                                            <div className="em-sub">
                                                {row.delegates.length === 0
                                                    ? 'Only the owner applies it.'
                                                    : row.delegates.map((delegate) => (
                                                          <span key={delegate.id} className="em-delegate">
                                                              Delegate: {delegate.name} from {delegate.starts_on}
                                                              {delegate.ends_on ? ` to ${delegate.ends_on}` : ''}
                                                              <button
                                                                  type="button"
                                                                  className="em-link-btn"
                                                                  disabled={viewOnly}
                                                                  onClick={() =>
                                                                      router.post(
                                                                          route('ememo.admin.signature-delegates.end', delegate.id),
                                                                          {},
                                                                          { preserveScroll: true },
                                                                      )
                                                                  }
                                                              >
                                                                  <X aria-hidden="true" />
                                                                  <span className="em-sr">Remove {delegate.name}</span>
                                                              </button>
                                                          </span>
                                                      ))}
                                            </div>
                                        </div>
                                        <button type="button" className="em-btn em-btn-sm" disabled={viewOnly} onClick={() => setDelegateFor(row)}>
                                            <Plus aria-hidden="true" /> Name delegate
                                        </button>
                                    </li>
                                ))}
                            </ul>
                        )}
                        <p className="em-note">Signature images are applied only by their owner or a named delegate, and every use is logged.</p>
                    </div>
                </section>

                <SettingsCard
                    id="em-admin-references"
                    title="Reference numbers and filing"
                    className="em-span-6"
                    settings={byKey}
                    keys={[
                        ...types.map((type) => `ememo.reference.pattern.${type.value}`),
                        'ememo.reference.pattern.paper',
                        'ememo.reference.office_code_source',
                        'ememo.filing.block_close_unfiled',
                    ]}
                    viewOnly={viewOnly}
                >
                    {(field) => (
                        <div className="em-dcard-body">
                            {types.map((type) => (
                                <div key={type.value}>{field(`ememo.reference.pattern.${type.value}`)}</div>
                            ))}
                            {field('ememo.reference.pattern.paper')}
                            {field('ememo.reference.office_code_source')}
                            {field('ememo.filing.block_close_unfiled')}
                            <p className="em-sub">
                                Tokens: {'{OFFICE} {YYYY} {YY} {TYPE} {NNNN}'}. Changing a pattern affects only numbers issued from now on.
                            </p>
                        </div>
                    )}
                </SettingsCard>

                <SettingsCard
                    id="em-admin-signing"
                    title="Signing, routing and notices"
                    className="em-span-6"
                    settings={byKey}
                    keys={[
                        'ememo.signing.method',
                        'ememo.signing.allow_totp',
                        'ememo.signing.require_specimen',
                        'ememo.signing.minimum_hierarchy_level',
                        'ememo.routing.resume_at_returner',
                        'ememo.attachments.max_kb',
                        'ememo.digest.time',
                    ]}
                    viewOnly={viewOnly}
                >
                    {(field) => (
                        <div className="em-dcard-body">
                            {field('ememo.signing.method')}
                            {field('ememo.signing.allow_totp')}
                            {field('ememo.signing.require_specimen')}
                            {field('ememo.signing.minimum_hierarchy_level')}
                            {field('ememo.routing.resume_at_returner')}
                            {field('ememo.attachments.max_kb')}
                            {field('ememo.digest.time')}
                        </div>
                    )}
                </SettingsCard>

                <section className="em-dcard em-span-12" aria-labelledby="em-admin-templates">
                    <div className="em-dcard-head">
                        <h3 id="em-admin-templates">Templates</h3>
                        <button type="button" className="em-btn em-btn-sm" disabled={viewOnly} onClick={() => setTemplate('new')}>
                            <Plus aria-hidden="true" /> Add template
                        </button>
                    </div>
                    {templates.length === 0 ? (
                        <p className="em-empty">No template yet.</p>
                    ) : (
                        <div className="em-table-wrap">
                            <table className="em-table">
                                <caption className="em-sr">Memo templates</caption>
                                <thead>
                                    <tr>
                                        <th scope="col">Name</th>
                                        <th scope="col">Memo type</th>
                                        <th scope="col">
                                            <span className="em-sr">Edit</span>
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {templates.map((row) => (
                                        <tr key={row.id}>
                                            <td>
                                                {row.name} {!row.active && <span className="em-tag">Retired</span>}
                                            </td>
                                            <td>{typeLabel(row.type)}</td>
                                            <td className="em-cell-actions">
                                                <button
                                                    type="button"
                                                    className="em-btn em-btn-sm"
                                                    disabled={viewOnly}
                                                    aria-label={`Edit ${row.name}`}
                                                    onClick={() => setTemplate(row)}
                                                >
                                                    <Pencil aria-hidden="true" />
                                                </button>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </section>
            </div>

            {holiday !== null && <HolidayDialog holiday={holiday === 'new' ? null : holiday} onClose={() => setHoliday(null)} />}
            {gateway !== null && <GatewayDialog gateway={gateway === 'new' ? null : gateway} units={units} onClose={() => setGateway(null)} />}
            {category !== null && <CategoryDialog category={category === 'new' ? null : category} onClose={() => setCategory(null)} />}
            {phrase !== null && <PhraseDialog phrase={phrase === 'new' ? null : phrase} onClose={() => setPhrase(null)} />}
            {letterhead !== null && (
                <LetterheadDialog letterhead={letterhead === 'new' ? null : letterhead} units={units} onClose={() => setLetterhead(null)} />
            )}
            {template !== null && <TemplateDialog template={template === 'new' ? null : template} types={types} onClose={() => setTemplate(null)} />}
            {delegateFor !== null && <DelegateDialog signature={delegateFor} onClose={() => setDelegateFor(null)} />}
        </EMemoLayout>
    );
}

type FieldRenderer = (key: string, options?: { bare?: boolean; label?: string }) => ReactNode;

/** A card of settings saved together: one bad value saves none of them. */
function SettingsCard({
    id,
    title,
    className,
    settings,
    keys,
    viewOnly,
    children,
}: {
    id: string;
    title: string;
    className?: string;
    settings: Record<string, Setting>;
    keys: string[];
    viewOnly: boolean;
    children: (field: FieldRenderer) => ReactNode;
}) {
    const present = keys.filter((key) => settings[key] !== undefined);
    const initial = Object.fromEntries(present.map((key) => [key, settings[key].value]));
    const [values, setValues] = useState<Record<string, string>>(initial);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [processing, setProcessing] = useState(false);
    const dirty = present.some((key) => values[key] !== settings[key].value);

    const save = (event: FormEvent) => {
        event.preventDefault();
        router.put(
            route('ememo.admin.settings.update'),
            { settings: present.map((key) => ({ key, value: values[key] })) },
            {
                preserveScroll: true,
                onStart: () => setProcessing(true),
                onFinish: () => setProcessing(false),
                onSuccess: () => setErrors({}),
                onError: (bag) =>
                    setErrors(Object.fromEntries(Object.entries(bag).map(([key, message]) => [key.replace(/^settings\./, ''), String(message)]))),
            },
        );
    };

    const field: FieldRenderer = (key, options = {}) => {
        const setting = settings[key];
        if (!setting) return null;
        const inputId = `em-set-${key.replace(/[^a-z0-9]+/gi, '-')}`;
        const error = errors[key];
        const label = options.label ?? setting.label;
        const control = (
            <SettingControl
                id={inputId}
                setting={setting}
                value={values[key] ?? ''}
                label={options.bare ? label : undefined}
                invalid={Boolean(error)}
                disabled={viewOnly}
                onChange={(value) => setValues((current) => ({ ...current, [key]: value }))}
            />
        );
        if (options.bare) {
            return (
                <>
                    {control}
                    <FieldError message={error} />
                </>
            );
        }
        // A plain on/off is a labelled checkbox; second-level escalation is a choice with its own label.
        if (setting.type === 'bool' && key !== 'ememo.escalation.second_level') {
            return (
                <div className="em-field">
                    {control}
                    <FieldError message={error} />
                </div>
            );
        }

        return (
            <div className="em-field">
                {setting.type === 'days' ? (
                    <span className="em-label" id={`${inputId}-label`}>
                        {label}
                    </span>
                ) : (
                    <label htmlFor={inputId}>{label}</label>
                )}
                {control}
                <FieldError message={error} />
            </div>
        );
    };

    return (
        <section className={cn('em-dcard', className)} aria-labelledby={id}>
            <form onSubmit={save} noValidate>
                <div className="em-dcard-head">
                    <h3 id={id}>{title}</h3>
                    <button type="submit" className="em-btn em-btn-sm em-btn-primary" disabled={viewOnly || processing || !dirty}>
                        <Save aria-hidden="true" /> Save
                    </button>
                </div>
                {children(field)}
            </form>
        </section>
    );
}

function SettingControl({
    id,
    setting,
    value,
    label,
    invalid,
    disabled,
    onChange,
}: {
    id: string;
    setting: Setting;
    value: string;
    label?: string;
    invalid: boolean;
    disabled: boolean;
    onChange: (value: string) => void;
}) {
    const common = { id, disabled, 'aria-invalid': invalid || undefined, 'aria-label': label };

    if (setting.key === 'ememo.signing.method') {
        return (
            <select {...common} value={value} onChange={(event) => onChange(event.target.value)}>
                <option value="image_otp">Signature image with a one-time code (PKI comes in phase 3)</option>
            </select>
        );
    }
    if (setting.key === 'ememo.reference.office_code_source') {
        return (
            <select {...common} value={value} onChange={(event) => onChange(event.target.value)}>
                <option value="department">Department code</option>
                <option value="unit">Unit code</option>
            </select>
        );
    }
    if (setting.key === 'ememo.escalation.second_level') {
        return (
            <select {...common} value={value} onChange={(event) => onChange(event.target.value)}>
                <option value="0">Off</option>
                <option value="1">To the supervisor&apos;s supervisor</option>
            </select>
        );
    }

    switch (setting.type) {
        case 'bool':
            return (
                <label className="em-check" htmlFor={id}>
                    <input
                        id={id}
                        type="checkbox"
                        disabled={disabled}
                        checked={value === '1'}
                        onChange={(event) => onChange(event.target.checked ? '1' : '0')}
                    />
                    {label ?? setting.label}
                </label>
            );
        case 'int':
            return (
                <input
                    {...common}
                    type="number"
                    min={1}
                    max={setting.key.includes('threshold') ? 99 : undefined}
                    inputMode="numeric"
                    className="em-input-number"
                    value={value}
                    onChange={(event) => onChange(event.target.value)}
                />
            );
        case 'time':
            return <input {...common} type="time" className="em-input-time" value={value} onChange={(event) => onChange(event.target.value)} />;
        case 'days': {
            const chosen = value.split(',').filter(Boolean);
            return (
                <div className="em-toggles" role="group" aria-labelledby={`${id}-label`}>
                    {DAYS.map((day, index) => {
                        const iso = String(index + 1);
                        return (
                            <label key={day} className="em-check">
                                <input
                                    type="checkbox"
                                    disabled={disabled}
                                    checked={chosen.includes(iso)}
                                    onChange={(event) =>
                                        onChange(
                                            (event.target.checked ? [...chosen, iso] : chosen.filter((item) => item !== iso))
                                                .sort((a, b) => Number(a) - Number(b))
                                                .join(','),
                                        )
                                    }
                                />
                                {day}
                            </label>
                        );
                    })}
                </div>
            );
        }
        default:
            return (
                <input
                    {...common}
                    type="text"
                    className={cn(setting.type === 'pattern' && 'em-mono')}
                    maxLength={setting.type === 'pattern' ? 120 : 255}
                    value={value}
                    onChange={(event) => onChange(event.target.value)}
                />
            );
    }
}

/** On or off without opening a dialog. */
function GatewaySwitch({ gateway, disabled }: { gateway: Gateway; disabled: boolean }) {
    return (
        <label className="em-check">
            <input
                type="checkbox"
                disabled={disabled}
                checked={gateway.active}
                onChange={(event) =>
                    router.put(
                        route('ememo.admin.gateways.update', gateway.id),
                        { gateway_unit_id: gateway.gateway_unit_id, active: event.target.checked },
                        { preserveScroll: true },
                    )
                }
            />
            {gateway.active ? (gateway.unit ?? 'Gateway') : 'Off'}
        </label>
    );
}

function DialogButtons({
    form,
    label,
    processing,
    onClose,
    extra,
}: {
    form: string;
    label: string;
    processing: boolean;
    onClose: () => void;
    extra?: ReactNode;
}) {
    return (
        <>
            {extra}
            <button type="button" className="em-btn" onClick={onClose}>
                Cancel
            </button>
            <button type="submit" form={form} className="em-btn em-btn-primary" disabled={processing}>
                {label}
            </button>
        </>
    );
}

function HolidayDialog({ holiday, onClose }: { holiday: Holiday | null; onClose: () => void }) {
    const form = useForm({ date: holiday?.date ?? '', name: holiday?.name ?? '' });
    const submit = (event: FormEvent) => {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: onClose };
        if (holiday) form.put(route('ememo.admin.holidays.update', holiday.id), options);
        else form.post(route('ememo.admin.holidays.store'), options);
    };

    return (
        <Modal
            title={holiday ? `Edit ${holiday.name}` : 'Add public holiday'}
            onClose={onClose}
            footer={
                <DialogButtons
                    form="em-holiday-form"
                    label={holiday ? 'Save' : 'Add holiday'}
                    processing={form.processing}
                    onClose={onClose}
                    extra={
                        holiday && (
                            <button
                                type="button"
                                className="em-btn em-btn-danger em-btn-left"
                                onClick={() =>
                                    router.delete(route('ememo.admin.holidays.destroy', holiday.id), { preserveScroll: true, onSuccess: onClose })
                                }
                            >
                                <Trash2 aria-hidden="true" /> Remove
                            </button>
                        )
                    }
                />
            }
        >
            <form id="em-holiday-form" className="ememo em-dialog-form" onSubmit={submit} noValidate>
                <div className="em-field">
                    <label htmlFor="em-holiday-date">
                        Date <span className="em-req">*</span>
                    </label>
                    <input id="em-holiday-date" type="date" value={form.data.date} onChange={(event) => form.setData('date', event.target.value)} />
                    <FieldError message={form.errors.date} />
                </div>
                <div className="em-field">
                    <label htmlFor="em-holiday-name">
                        Name <span className="em-req">*</span>
                    </label>
                    <input
                        id="em-holiday-name"
                        type="text"
                        maxLength={120}
                        value={form.data.name}
                        onChange={(event) => form.setData('name', event.target.value)}
                    />
                    <FieldError message={form.errors.name} />
                </div>
            </form>
        </Modal>
    );
}

function UnitSelect({
    id,
    value,
    units,
    onChange,
    empty,
}: {
    id: string;
    value: string;
    units: Props['units'];
    onChange: (value: string) => void;
    empty: string;
}) {
    return (
        <select id={id} value={value} onChange={(event) => onChange(event.target.value)}>
            <option value="">{empty}</option>
            {units.map((unit) => (
                <option key={unit.id} value={unit.id}>
                    {unit.name}
                </option>
            ))}
        </select>
    );
}

function GatewayDialog({ gateway, units, onClose }: { gateway: Gateway | null; units: Props['units']; onClose: () => void }) {
    const [office, setOffice] = useState<OfficeRef | null>(gateway ? { id: gateway.principal_position_id, label: gateway.office } : null);
    const form = useForm({
        principal_position_id: gateway?.principal_position_id ?? (null as number | null),
        gateway_unit_id: gateway ? String(gateway.gateway_unit_id) : '',
        active: gateway?.active ?? true,
    });
    const submit = (event: FormEvent) => {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: onClose };
        if (gateway) form.put(route('ememo.admin.gateways.update', gateway.id), options);
        else form.post(route('ememo.admin.gateways.store'), options);
    };

    return (
        <Modal
            title={gateway ? `Gateway for ${gateway.office}` : 'Add gateway'}
            onClose={onClose}
            footer={<DialogButtons form="em-gateway-form" label={gateway ? 'Save' : 'Add gateway'} processing={form.processing} onClose={onClose} />}
        >
            <form id="em-gateway-form" className="ememo em-dialog-form" onSubmit={submit} noValidate>
                {gateway ? (
                    <p className="em-sub">Office: {gateway.office}</p>
                ) : (
                    <OfficePicker
                        id="em-gateway-office"
                        label={
                            <>
                                Office <span className="em-req">*</span>
                            </>
                        }
                        single
                        offices={office ? [office] : []}
                        onAdd={(chosen) => {
                            setOffice({ id: chosen.id, label: chosen.label });
                            form.setData('principal_position_id', chosen.id);
                        }}
                        onRemove={() => {
                            setOffice(null);
                            form.setData('principal_position_id', null);
                        }}
                        placeholder="Type a title, such as PS"
                        searchUrl={route('ememo.offices.search')}
                        error={form.errors.principal_position_id}
                    />
                )}
                <div className="em-field">
                    <label htmlFor="em-gateway-unit">
                        Gateway unit <span className="em-req">*</span>
                    </label>
                    <UnitSelect
                        id="em-gateway-unit"
                        value={form.data.gateway_unit_id}
                        units={units}
                        empty="Choose the unit that triages"
                        onChange={(value) => form.setData('gateway_unit_id', value)}
                    />
                    <FieldError message={form.errors.gateway_unit_id} />
                </div>
                {gateway && (
                    <label className="em-check">
                        <input type="checkbox" checked={form.data.active} onChange={(event) => form.setData('active', event.target.checked)} />
                        Gateway on
                    </label>
                )}
            </form>
        </Modal>
    );
}

function CategoryDialog({ category, onClose }: { category: Category | null; onClose: () => void }) {
    const [thru, setThru] = useState<OfficeRef[]>(category?.extra_thru ?? []);
    const [funds, setFunds] = useState<OfficeRef | null>(category?.funds_check_office ?? null);
    const form = useForm({
        name: category?.name ?? '',
        extra_thru_position_ids: (category?.extra_thru ?? []).map((office) => office.id),
        funds_check: category?.funds_check ?? false,
        funds_check_position_id: category?.funds_check_office?.id ?? (null as number | null),
        active: category?.active ?? true,
        sort_order: String(category?.sort_order ?? 0),
    });
    const submit = (event: FormEvent) => {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: onClose };
        if (category) form.put(route('ememo.admin.categories.update', category.id), options);
        else form.post(route('ememo.admin.categories.store'), options);
    };
    const thruError = Object.entries(form.errors).find(([key]) => key.startsWith('extra_thru_position_ids'))?.[1];

    return (
        <Modal
            title={category ? `Edit ${category.name}` : 'Add category'}
            onClose={onClose}
            footer={
                <DialogButtons form="em-category-form" label={category ? 'Save' : 'Add category'} processing={form.processing} onClose={onClose} />
            }
        >
            <form id="em-category-form" className="ememo em-dialog-form" onSubmit={submit} noValidate>
                <div className="em-field">
                    <label htmlFor="em-category-name">
                        Name <span className="em-req">*</span>
                    </label>
                    <input
                        id="em-category-name"
                        type="text"
                        maxLength={120}
                        value={form.data.name}
                        onChange={(event) => form.setData('name', event.target.value)}
                    />
                    <FieldError message={form.errors.name} />
                </div>
                <OfficePicker
                    id="em-category-thru"
                    label="Extra Thru stops"
                    numbered
                    offices={thru}
                    onAdd={(chosen) => {
                        const next = [...thru, { id: chosen.id, label: chosen.label }];
                        setThru(next);
                        form.setData(
                            'extra_thru_position_ids',
                            next.map((office) => office.id),
                        );
                    }}
                    onRemove={(id) => {
                        const next = thru.filter((office) => office.id !== id);
                        setThru(next);
                        form.setData(
                            'extra_thru_position_ids',
                            next.map((office) => office.id),
                        );
                    }}
                    placeholder="Type a title, such as US/FA"
                    hint="Added to the Thru chain of every memo in this category."
                    searchUrl={route('ememo.offices.search')}
                    error={thruError}
                />
                <label className="em-check">
                    <input type="checkbox" checked={form.data.funds_check} onChange={(event) => form.setData('funds_check', event.target.checked)} />
                    Needs a funds check
                </label>
                {form.data.funds_check && (
                    <OfficePicker
                        id="em-category-funds"
                        label={
                            <>
                                Office that checks funds <span className="em-req">*</span>
                            </>
                        }
                        single
                        offices={funds ? [funds] : []}
                        onAdd={(chosen) => {
                            setFunds({ id: chosen.id, label: chosen.label });
                            form.setData('funds_check_position_id', chosen.id);
                        }}
                        onRemove={() => {
                            setFunds(null);
                            form.setData('funds_check_position_id', null);
                        }}
                        placeholder="Type a title, such as PA/Accounts"
                        searchUrl={route('ememo.offices.search')}
                        error={form.errors.funds_check_position_id}
                    />
                )}
                <div className="em-field em-field-short">
                    <label htmlFor="em-category-order">Order in lists</label>
                    <input
                        id="em-category-order"
                        type="number"
                        min={0}
                        max={999}
                        value={form.data.sort_order}
                        onChange={(event) => form.setData('sort_order', event.target.value)}
                    />
                    <FieldError message={form.errors.sort_order} />
                </div>
                <label className="em-check">
                    <input type="checkbox" checked={form.data.active} onChange={(event) => form.setData('active', event.target.checked)} />
                    In use (unticked: retired, kept on old memos)
                </label>
            </form>
        </Modal>
    );
}

function PhraseDialog({ phrase, onClose }: { phrase: Phrase | null; onClose: () => void }) {
    const form = useForm({ text: phrase?.text ?? '', sort_order: String(phrase?.sort_order ?? 0), active: phrase?.active ?? true });
    const submit = (event: FormEvent) => {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: onClose };
        if (phrase) form.put(route('ememo.admin.phrases.update', phrase.id), options);
        else form.post(route('ememo.admin.phrases.store'), options);
    };

    return (
        <Modal
            title={phrase ? 'Edit minute phrase' : 'Add minute phrase'}
            onClose={onClose}
            footer={<DialogButtons form="em-phrase-form" label={phrase ? 'Save' : 'Add phrase'} processing={form.processing} onClose={onClose} />}
        >
            <form id="em-phrase-form" className="ememo em-dialog-form" onSubmit={submit} noValidate>
                <div className="em-field">
                    <label htmlFor="em-phrase-text">
                        Phrase <span className="em-req">*</span>
                    </label>
                    <input
                        id="em-phrase-text"
                        type="text"
                        maxLength={255}
                        value={form.data.text}
                        onChange={(event) => form.setData('text', event.target.value)}
                    />
                    <FieldError message={form.errors.text} />
                </div>
                <div className="em-field em-field-short">
                    <label htmlFor="em-phrase-order">Order in lists</label>
                    <input
                        id="em-phrase-order"
                        type="number"
                        min={0}
                        max={999}
                        value={form.data.sort_order}
                        onChange={(event) => form.setData('sort_order', event.target.value)}
                    />
                </div>
                <label className="em-check">
                    <input type="checkbox" checked={form.data.active} onChange={(event) => form.setData('active', event.target.checked)} />
                    Offered when minuting
                </label>
            </form>
        </Modal>
    );
}

function LetterheadDialog({ letterhead, units, onClose }: { letterhead: Letterhead | null; units: Props['units']; onClose: () => void }) {
    const form = useForm({
        organizational_unit_id: letterhead?.organizational_unit_id ? String(letterhead.organizational_unit_id) : '',
        line_1: letterhead?.line_1 ?? '',
        line_2: letterhead?.line_2 ?? '',
        address: letterhead?.address ?? '',
        active: letterhead?.active ?? true,
    });
    const submit = (event: FormEvent) => {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: onClose };
        if (letterhead) form.put(route('ememo.admin.letterheads.update', letterhead.id), options);
        else form.post(route('ememo.admin.letterheads.store'), options);
    };

    return (
        <Modal
            title={letterhead ? 'Edit letterhead' : 'Add letterhead'}
            onClose={onClose}
            footer={
                <DialogButtons
                    form="em-letterhead-form"
                    label={letterhead ? 'Save' : 'Add letterhead'}
                    processing={form.processing}
                    onClose={onClose}
                />
            }
        >
            <form id="em-letterhead-form" className="ememo em-dialog-form" onSubmit={submit} noValidate>
                <div className="em-field">
                    <label htmlFor="em-letterhead-unit">Originating unit</label>
                    <UnitSelect
                        id="em-letterhead-unit"
                        value={form.data.organizational_unit_id}
                        units={units}
                        empty="Any unit"
                        onChange={(value) => form.setData('organizational_unit_id', value)}
                    />
                    <FieldError message={form.errors.organizational_unit_id} />
                </div>
                <div className="em-field">
                    <label htmlFor="em-letterhead-line1">
                        First line <span className="em-req">*</span>
                    </label>
                    <input
                        id="em-letterhead-line1"
                        type="text"
                        maxLength={255}
                        value={form.data.line_1}
                        onChange={(event) => form.setData('line_1', event.target.value)}
                    />
                    <FieldError message={form.errors.line_1} />
                </div>
                <div className="em-field">
                    <label htmlFor="em-letterhead-line2">Second line</label>
                    <input
                        id="em-letterhead-line2"
                        type="text"
                        maxLength={255}
                        value={form.data.line_2}
                        onChange={(event) => form.setData('line_2', event.target.value)}
                    />
                </div>
                <div className="em-field">
                    <label htmlFor="em-letterhead-address">Address</label>
                    <textarea
                        id="em-letterhead-address"
                        rows={3}
                        maxLength={500}
                        value={form.data.address}
                        onChange={(event) => form.setData('address', event.target.value)}
                    />
                    <FieldError message={form.errors.address} />
                </div>
                <label className="em-check">
                    <input type="checkbox" checked={form.data.active} onChange={(event) => form.setData('active', event.target.checked)} />
                    In use
                </label>
            </form>
        </Modal>
    );
}

function TemplateDialog({ template, types, onClose }: { template: Template | null; types: Option[]; onClose: () => void }) {
    const form = useForm({
        name: template?.name ?? '',
        type: template?.type ?? '',
        body_html: template?.body_html ?? '',
        active: template?.active ?? true,
    });
    const submit = (event: FormEvent) => {
        event.preventDefault();
        const options = { preserveScroll: true, onSuccess: onClose };
        if (template) form.put(route('ememo.admin.templates.update', template.id), options);
        else form.post(route('ememo.admin.templates.store'), options);
    };

    return (
        <Modal
            title={template ? `Edit ${template.name}` : 'Add template'}
            size="wide"
            onClose={onClose}
            footer={
                <DialogButtons form="em-template-form" label={template ? 'Save' : 'Add template'} processing={form.processing} onClose={onClose} />
            }
        >
            <form id="em-template-form" className="ememo em-dialog-form" onSubmit={submit} noValidate>
                <div className="em-grid">
                    <div className="em-field em-span-8">
                        <label htmlFor="em-template-name">
                            Name <span className="em-req">*</span>
                        </label>
                        <input
                            id="em-template-name"
                            type="text"
                            maxLength={120}
                            value={form.data.name}
                            onChange={(event) => form.setData('name', event.target.value)}
                        />
                        <FieldError message={form.errors.name} />
                    </div>
                    <div className="em-field em-span-4">
                        <label htmlFor="em-template-type">Memo type</label>
                        <select id="em-template-type" value={form.data.type} onChange={(event) => form.setData('type', event.target.value)}>
                            <option value="">Any type</option>
                            {types.map((type) => (
                                <option key={type.value} value={type.value}>
                                    {type.label}
                                </option>
                            ))}
                        </select>
                    </div>
                </div>
                <div className="em-field">
                    <span className="em-label" id="em-template-body-label">
                        Text <span className="em-req">*</span>
                    </span>
                    <RichTextEditor
                        id="em-template-body"
                        value={form.data.body_html}
                        onChange={(html) => form.setData('body_html', html)}
                        labelledBy="em-template-body-label"
                        invalid={Boolean(form.errors.body_html)}
                    />
                    <FieldError message={form.errors.body_html} />
                </div>
                <label className="em-check">
                    <input type="checkbox" checked={form.data.active} onChange={(event) => form.setData('active', event.target.checked)} />
                    In use
                </label>
            </form>
        </Modal>
    );
}

interface Person {
    id: number;
    label: string;
}

function DelegateDialog({ signature, onClose }: { signature: Signature; onClose: () => void }) {
    const today = new Date().toISOString().slice(0, 10);
    const form = useForm({ signature_id: signature.id, delegate_user_id: null as number | null, starts_on: today, ends_on: '' });
    const [term, setTerm] = useState('');
    const [people, setPeople] = useState<Person[]>([]);
    const [person, setPerson] = useState<Person | null>(null);
    const abort = useRef<AbortController | null>(null);

    useEffect(() => {
        if (person || term.trim().length < 2) {
            setPeople([]);
            return;
        }
        const timer = window.setTimeout(() => {
            abort.current?.abort();
            abort.current = new AbortController();
            fetch(`${route('ememo.people.search')}?q=${encodeURIComponent(term.trim())}`, {
                headers: { Accept: 'application/json' },
                signal: abort.current.signal,
            })
                .then((response) => (response.ok ? response.json() : { data: [] }))
                .then((body: { data: Person[] }) => setPeople(body.data ?? []))
                .catch(() => undefined);
        }, 250);
        return () => window.clearTimeout(timer);
    }, [term, person]);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(route('ememo.admin.signature-delegates.store'), { preserveScroll: true, onSuccess: onClose });
    };

    return (
        <Modal
            title={`Name a delegate for ${signature.owner}`}
            onClose={onClose}
            footer={<DialogButtons form="em-delegate-form" label="Name delegate" processing={form.processing} onClose={onClose} />}
        >
            <form id="em-delegate-form" className="ememo em-dialog-form" onSubmit={submit} noValidate>
                <p className="em-note">The delegate may apply this signature to sign &ldquo;for&rdquo; its owner. Every use is logged.</p>
                <div className="em-field">
                    <label htmlFor="em-delegate-person">
                        Delegate <span className="em-req">*</span>
                    </label>
                    {person ? (
                        <span className="em-chips">
                            <span className="em-chip">
                                {person.label}
                                <button
                                    type="button"
                                    aria-label={`Remove ${person.label}`}
                                    onClick={() => {
                                        setPerson(null);
                                        form.setData('delegate_user_id', null);
                                    }}
                                >
                                    <X aria-hidden="true" />
                                </button>
                            </span>
                        </span>
                    ) : (
                        <>
                            <input
                                id="em-delegate-person"
                                type="text"
                                placeholder="Type a name"
                                autoComplete="off"
                                value={term}
                                onChange={(event) => setTerm(event.target.value)}
                            />
                            {people.length > 0 && (
                                <ul className="em-people-results" aria-label="Matching people">
                                    {people.map((match) => (
                                        <li key={match.id}>
                                            <button
                                                type="button"
                                                onClick={() => {
                                                    setPerson(match);
                                                    form.setData('delegate_user_id', match.id);
                                                }}
                                            >
                                                {match.label}
                                            </button>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </>
                    )}
                    <FieldError message={form.errors.delegate_user_id} />
                </div>
                <div className="em-grid">
                    <div className="em-field em-span-6">
                        <label htmlFor="em-delegate-from">
                            From <span className="em-req">*</span>
                        </label>
                        <input
                            id="em-delegate-from"
                            type="date"
                            value={form.data.starts_on}
                            onChange={(event) => form.setData('starts_on', event.target.value)}
                        />
                        <FieldError message={form.errors.starts_on} />
                    </div>
                    <div className="em-field em-span-6">
                        <label htmlFor="em-delegate-to">To</label>
                        <input
                            id="em-delegate-to"
                            type="date"
                            value={form.data.ends_on}
                            onChange={(event) => form.setData('ends_on', event.target.value)}
                        />
                        <FieldError message={form.errors.ends_on} />
                    </div>
                </div>
            </form>
        </Modal>
    );
}
