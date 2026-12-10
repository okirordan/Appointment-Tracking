import SignDialog from '@/components/ememo/sign-dialog';
import type { SigningCodeOptions, SigningCodeSent, Specimen } from '@/types/ememo';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/react', () => ({
    router: { reload: vi.fn(), post: vi.fn() },
    Link: ({ children }: { children: React.ReactNode }) => <a>{children}</a>,
    useForm: () => ({ data: { file: null }, setData: vi.fn(), post: vi.fn(), errors: {}, processing: false, reset: vi.fn() }),
}));

const specimen = (code: Partial<SigningCodeOptions>): Specimen => ({
    on_file: true,
    required: true,
    image_url: '/ememo/signature/image',
    upload_url: '/ememo/signature',
    store_url: '/ememo/signature',
    code: { destinations: [], app: false, shown: false, setup_url: '/security', contacts_url: '/contact-details', ...code },
});
const email = { id: 'account', channel: 'email' as const, label: 'd•••••@example.test' };
const answer = (status: number, body: unknown) => vi.fn().mockResolvedValue({ ok: status < 400, status, json: async () => body });
const sent = (extra: Partial<SigningCodeSent> = {}): SigningCodeSent => ({
    sent_to: 'd•••••@example.test',
    minutes: 10,
    resend_seconds: 30,
    ...extra,
});

function open(code: Partial<SigningCodeOptions>, props: Partial<React.ComponentProps<typeof SignDialog>> = {}) {
    const onSign = vi.fn();
    render(
        <SignDialog
            office="IT Officer"
            specimen={specimen(code)}
            processing={false}
            onCancel={() => {}}
            onSign={onSign}
            memoForCode={async () => 'm1'}
            {...props}
        />,
    );
    return onSign;
}

describe('the one-time code in the sign dialog', () => {
    beforeEach(() => vi.stubGlobal('route', (name: string, id?: string) => `/${name}/${id ?? ''}`));

    it('emails a code, then signs with it', async () => {
        const fetch = answer(200, sent());
        vi.stubGlobal('fetch', fetch);
        const onSign = open({ destinations: [email] });
        expect(screen.queryByLabelText(/password/i)).toBeNull();

        fireEvent.click(screen.getByRole('button', { name: 'Email me a code' }));
        await screen.findByText('Code sent to d•••••@example.test. It works once and expires in 10 minutes.');
        expect(fetch).toHaveBeenCalledWith('/ememo.signing-code/m1', expect.objectContaining({ method: 'POST' }));
        expect((screen.getByRole('button', { name: /Send a new code in/ }) as HTMLButtonElement).disabled).toBe(true);
        expect(screen.queryByText(/Test environment only/)).toBeNull();

        fireEvent.change(screen.getByLabelText('One-time code'), { target: { value: '12 34 56' } });
        fireEvent.click(screen.getByRole('switch'));
        fireEvent.click(screen.getByRole('button', { name: 'Sign & submit' }));
        expect(onSign).toHaveBeenCalledWith('123456');
    });

    it('sends the code to the contact the officer picks', async () => {
        const fetch = answer(200, sent({ sent_to: '+256•••••456' }));
        vi.stubGlobal('fetch', fetch);
        open({ destinations: [email, { id: '7', channel: 'phone', label: '+256•••••456' }] });
        fireEvent.change(screen.getByLabelText('Send the code to'), { target: { value: '7' } });
        expect(screen.getByText('We will text a 6-digit code to +256•••••456.')).toBeTruthy();
        fireEvent.click(screen.getByRole('button', { name: 'Text me a code' }));
        await screen.findByText(/Code sent to \+256•••••456/);
        expect(JSON.parse(fetch.mock.calls[0][1].body)).toEqual({ to: '7' });
    });

    it('asks for the authenticator code first when an app is set up', () => {
        open({ app: true, destinations: [email] });
        expect(screen.getByText('Enter the 6-digit code from your authenticator app.')).toBeTruthy();
        expect(screen.getByRole('button', { name: 'Email me a code instead' })).toBeTruthy();
    });

    it('shows the code on the page in a test environment', async () => {
        vi.stubGlobal('fetch', answer(200, sent({ sent_to: null, resend_seconds: 0, code: '048213' })));
        open({ shown: true });
        fireEvent.click(screen.getByRole('button', { name: 'Get a code' }));
        expect((await screen.findByText('048213')).tagName).toBe('STRONG');
        fireEvent.click(screen.getByRole('button', { name: 'Use this code' }));
        expect((screen.getByLabelText('One-time code') as HTMLInputElement).value).toBe('048213');
    });

    it('explains what to do when no code can reach the person', () => {
        open({});
        expect(screen.getByRole('link', { name: 'Set up an authenticator app' }).getAttribute('href')).toBe('/security');
        expect(screen.getByRole('link', { name: 'add your contact details' }).getAttribute('href')).toBe('/contact-details');
        expect((screen.getByRole('button', { name: 'Sign & submit' }) as HTMLButtonElement).disabled).toBe(true);
    });

    it('shows why a code was not sent, and leaves unfinished fields to the form', async () => {
        vi.stubGlobal('fetch', answer(422, { errors: { credential: ['The code could not be emailed.'] } }));
        const onNotReady = vi.fn().mockReturnValue(false);
        open({ destinations: [email] }, { onNotReady });
        fireEvent.click(screen.getByRole('button', { name: 'Email me a code' }));
        expect((await screen.findByRole('alert')).textContent).toBe('The code could not be emailed.');

        onNotReady.mockReturnValue(true);
        vi.stubGlobal('fetch', answer(422, { errors: { to: ['Address the memo to at least one office.'] } }));
        fireEvent.click(screen.getByRole('button', { name: 'Email me a code' }));
        await waitFor(() => expect(onNotReady).toHaveBeenLastCalledWith({ to: 'Address the memo to at least one office.' }));
        await waitFor(() => expect(screen.queryByRole('alert')).toBeNull());
    });
});
