import AppShell from '@/components/ats/app-shell';
import { Check, Mail, MonitorSmartphone, Plus, ShieldCheck, Trash2 } from '@/components/icons';
import { useConfirm } from '@/hooks/use-confirm';
import { router, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';

type Channel = 'email' | 'phone';

interface Contact {
    id: number;
    channel: Channel;
    value: string;
    confirmed: boolean;
    preferred: boolean;
    code_sent: boolean;
    /** Test environments only. */
    code: string | null;
}

interface Props {
    account: { email: string | null; preferred: boolean };
    contacts: Contact[];
    /** What ATS can send to now. */
    available: Record<Channel, boolean>;
    limit: number;
}

const NOT_SET_UP: Record<Channel, string> = {
    email: 'Email is not set up in ATS yet, so no code can be sent here.',
    phone: 'Text messages are not set up in ATS yet, so no code can be sent here.',
};

const prefer = (contact: string) => router.put(route('contact-details.prefer'), { contact }, { preserveScroll: true });

/** The email addresses and phone numbers a person's one-time codes are sent to. */
export default function ContactDetails({ account, contacts, available, limit }: Props) {
    const form = useForm<{ channel: Channel; value: string }>({ channel: 'email', value: '' });
    const phone = form.data.channel === 'phone';
    const full = contacts.length >= limit;

    const add = (event: FormEvent) => {
        event.preventDefault();
        form.post(route('contact-details.store'), { preserveScroll: true, onSuccess: () => form.setData('value', '') });
    };

    return (
        <AppShell title="Contact details">
            <div className="page-hd security-page-heading">
                <div>
                    <span className="result-eyebrow">Account protection</span>
                    <h1>Contact details</h1>
                    <div className="page-sub">Choose where your one-time codes are sent, such as the code for signing a memo.</div>
                </div>
            </div>

            <div className="security-grid">
                <section className="card security-card" aria-labelledby="contacts-heading">
                    <div className="security-card-heading">
                        <span className="security-icon" aria-hidden="true">
                            <ShieldCheck />
                        </span>
                        <div>
                            <h2 id="contacts-heading">Where codes are sent</h2>
                            <p>Codes go to the one marked “Used first”. You can pick another each time you sign.</p>
                        </div>
                    </div>
                    <ul className="contact-list">
                        <li className="contact-row">
                            <Mail aria-hidden="true" />
                            <div className="contact-main">
                                <strong>{account.email ?? 'No email on your account'}</strong>
                                <small>
                                    {account.email
                                        ? 'Account email, set by your administrator'
                                        : 'Ask your administrator to add one, or add your own.'}
                                </small>
                                {account.email && !available.email && <small>{NOT_SET_UP.email}</small>}
                            </div>
                            {account.email && (
                                <div className="contact-actions">
                                    {account.preferred ? (
                                        <span className="contact-chip">Used first</span>
                                    ) : (
                                        <button type="button" className="btn btn-ghost" onClick={() => prefer('account')}>
                                            Use first
                                        </button>
                                    )}
                                </div>
                            )}
                        </li>
                        {contacts.map((contact) => (
                            <ContactRow key={contact.id} contact={contact} available={available[contact.channel]} />
                        ))}
                    </ul>
                </section>

                <section className="card security-card" aria-labelledby="add-contact-heading">
                    <div className="security-card-heading">
                        <span className="security-icon secondary" aria-hidden="true">
                            <Plus />
                        </span>
                        <div>
                            <h2 id="add-contact-heading">Add a contact</h2>
                            <p>We send a code to it first, to check that it is yours.</p>
                        </div>
                    </div>
                    {full ? (
                        <div className="security-muted-panel">
                            You have added {limit} contacts, which is the most allowed. Remove one to add another.
                        </div>
                    ) : (
                        <form className="contact-form" onSubmit={add} noValidate>
                            <div className="field">
                                <label htmlFor="contact-channel">Type</label>
                                <select
                                    id="contact-channel"
                                    value={form.data.channel}
                                    onChange={(event) => {
                                        form.clearErrors();
                                        form.setData({ channel: event.target.value as Channel, value: '' });
                                    }}
                                >
                                    <option value="email">Email address</option>
                                    <option value="phone">Phone number</option>
                                </select>
                            </div>
                            <div className="field">
                                <label htmlFor="contact-value">{phone ? 'Phone number' : 'Email address'}</label>
                                <input
                                    id="contact-value"
                                    type={phone ? 'tel' : 'email'}
                                    autoComplete={phone ? 'tel' : 'email'}
                                    placeholder={phone ? '0772 123456' : 'name@example.com'}
                                    value={form.data.value}
                                    aria-invalid={form.errors.value ? true : undefined}
                                    aria-describedby="contact-value-note"
                                    onChange={(event) => form.setData('value', event.target.value)}
                                />
                                <div id="contact-value-note">
                                    {form.errors.value && (
                                        <div className="field-error" role="alert">
                                            {form.errors.value}
                                        </div>
                                    )}
                                    {!available[form.data.channel] && (
                                        <small className="contact-note">
                                            {phone
                                                ? 'Text messages are not set up in ATS yet. You can save your number now and confirm it later.'
                                                : 'Email is not set up in ATS yet. You can save your address now and confirm it later.'}
                                        </small>
                                    )}
                                </div>
                            </div>
                            <button type="submit" className="btn btn-primary" disabled={form.processing || form.data.value.trim() === ''}>
                                {form.processing ? 'Adding…' : available[form.data.channel] ? 'Add and send code' : 'Add'}
                            </button>
                        </form>
                    )}
                </section>
            </div>
        </AppShell>
    );
}

function ContactRow({ contact, available }: { contact: Contact; available: boolean }) {
    const confirm = useConfirm();
    const form = useForm({ code: '' });
    const Icon = contact.channel === 'phone' ? MonitorSmartphone : Mail;
    // A code can be entered once one was sent, or shown here in a test environment.
    const waiting = !contact.confirmed && (contact.code_sent || contact.code !== null);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(route('contact-details.confirm', contact.id), { preserveScroll: true });
    };
    const send = () =>
        router.post(
            route('contact-details.code', contact.id),
            {},
            {
                preserveScroll: true,
                onError: (errors) => form.setError('code', errors.code ?? 'The code could not be sent.'),
                onSuccess: () => form.clearErrors(),
            },
        );
    const remove = async () => {
        const ok = await confirm({
            title: `Remove ${contact.value}?`,
            message: 'Your codes will no longer be sent there.',
            confirmLabel: 'Remove',
            variant: 'danger',
        });
        if (ok) router.delete(route('contact-details.destroy', contact.id), { preserveScroll: true });
    };

    return (
        <li className="contact-row">
            <Icon aria-hidden="true" />
            <div className="contact-main">
                <strong>{contact.value}</strong>
                <small>{contact.confirmed ? 'Confirmed' : 'Not confirmed yet'}</small>
                {!available && <small>{NOT_SET_UP[contact.channel]}</small>}
            </div>
            <div className="contact-actions">
                {contact.preferred && <span className="contact-chip">Used first</span>}
                {contact.confirmed && !contact.preferred && (
                    <button type="button" className="btn btn-ghost" onClick={() => prefer(String(contact.id))}>
                        Use first
                    </button>
                )}
                {!contact.confirmed && available && (
                    <button type="button" className="btn btn-ghost" onClick={send}>
                        {waiting ? 'Send a new code' : 'Send code'}
                    </button>
                )}
                <button type="button" className="btn btn-ghost" aria-label={`Remove ${contact.value}`} onClick={() => void remove()}>
                    <Trash2 aria-hidden="true" />
                </button>
            </div>
            {waiting && (
                <form className="two-factor-confirm-form contact-confirm" onSubmit={submit} noValidate>
                    <div className="field">
                        <label htmlFor={`contact-code-${contact.id}`}>6-digit code</label>
                        <input
                            id={`contact-code-${contact.id}`}
                            className="two-factor-code-input"
                            value={form.data.code}
                            inputMode="numeric"
                            autoComplete="one-time-code"
                            maxLength={6}
                            aria-invalid={form.errors.code ? true : undefined}
                            onChange={(event) => form.setData('code', event.target.value.replace(/\D/g, '').slice(0, 6))}
                        />
                    </div>
                    <button type="submit" className="btn btn-primary" disabled={form.processing || form.data.code.length !== 6}>
                        <Check aria-hidden="true" /> Confirm
                    </button>
                </form>
            )}
            {contact.code && (
                <small className="contact-note contact-wide">
                    Test environment only. Your code is <strong>{contact.code}</strong>
                </small>
            )}
            {form.errors.code && (
                <div className="field-error contact-wide" role="alert">
                    {form.errors.code}
                </div>
            )}
        </li>
    );
}
