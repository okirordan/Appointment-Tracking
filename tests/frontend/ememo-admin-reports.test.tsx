import EMemoSettings, { type Setting } from '@/pages/ememo/admin/index';
import EMemoReports from '@/pages/ememo/reports/index';
import { fireEvent, render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const session = vi.hoisted(() => ({ impersonation: null as null | { user_name: string }, put: vi.fn(), get: vi.fn() }));
vi.mock('@inertiajs/react', () => ({
    Link: ({ href, children, className }: { href: string; children: React.ReactNode; className?: string }) => (
        <a href={href} className={className}>
            {children}
        </a>
    ),
    router: { put: session.put, get: session.get, post: vi.fn(), delete: vi.fn() },
    useForm: (data: object) => ({ data, errors: {}, processing: false, setData: vi.fn(), post: vi.fn(), put: vi.fn() }),
    usePage: () => ({ url: '/ememo/admin', props: { mailMode: 'full', impersonation: session.impersonation, ememoRail: null } }),
}));
vi.mock('@/components/ats/app-shell', () => ({ default: ({ children }: { children: React.ReactNode }) => <div>{children}</div> }));
vi.mock('@/components/ememo/rich-text-editor', () => ({ default: () => <div /> }));
(globalThis as unknown as { route: (name: string, id?: unknown) => string }).route = (name, id) =>
    `/${name}${typeof id === 'string' || typeof id === 'number' ? `/${id}` : ''}`;

const setting = (key: string, type: Setting['type'], value: string, label = key): Setting => ({ key, type, value, label, default: value });
const settings: Setting[] = [
    setting('ememo.tat.normal_days', 'int', '5'),
    setting('ememo.tat.urgent_days', 'int', '2'),
    setting('ememo.tat.very_urgent_days', 'int', '1'),
    setting('ememo.reminders.normal_red_minutes', 'int', '540'),
    setting('ememo.reminders.urgent_red_minutes', 'int', '270'),
    setting('ememo.reminders.very_urgent_red_minutes', 'int', '120'),
    setting('ememo.tat.gateway_days', 'int', '1', 'Gateway turnaround (working days)'),
    setting('ememo.orange_threshold_percent', 'int', '75', 'Due-soon threshold (% of turnaround used)'),
    setting('ememo.office_hours.start', 'time', '08:00', 'Office day starts'),
    setting('ememo.office_hours.end', 'time', '17:00', 'Office day ends'),
    setting('ememo.working_days', 'days', '1,2,3,4,5', 'Working days'),
    setting('ememo.escalation.second_level', 'bool', '0', 'Second-level escalation'),
    setting('ememo.reopen_window_days', 'int', '90', 'Closing office may reopen within (days)'),
    setting('ememo.clarification.reminder_hours', 'int', '48', 'Clarification reminder'),
    setting('ememo.reference.pattern.internal_memo', 'pattern', 'MoES/{OFFICE}/MEMO/{YYYY}/{NNNN}', 'Internal Memo reference pattern'),
    setting('ememo.filing.block_close_unfiled', 'bool', '0', 'Block closing memos that are not filed'),
];
const adminProps = {
    settings,
    priorities: [
        { value: 'normal', label: 'Normal' },
        { value: 'urgent', label: 'Urgent' },
        { value: 'very_urgent', label: 'Very urgent' },
    ],
    types: [{ value: 'internal_memo', label: 'Internal Memo' }],
    holidays: [{ id: 1, date: '2026-12-25', label: '25 Dec 2026', name: 'Christmas Day', past: false }],
    gateways: [
        { id: 1, principal_position_id: 9, office: 'PS/ES', reports_to: 'Minister', gateway_unit_id: 3, unit: 'Office of the PS', active: true },
    ],
    units: [{ id: 3, name: 'Office of the PS' }],
    categories: [
        {
            id: 1,
            name: 'Request for funds',
            extra_thru: [{ id: 4, label: 'US/FA' }],
            funds_check: true,
            funds_check_office: { id: 5, label: 'Accounts' },
            active: true,
            sort_order: 1,
        },
    ],
    phrases: [{ id: 1, text: 'Please advise.', sort_order: 1, active: true }],
    letterheads: [],
    templates: [],
    signatures: [],
};

describe('e-Memo settings', () => {
    beforeEach(() => {
        session.impersonation = null;
        session.put.mockClear();
    });

    it('shows the prototype cards and saves a card as key and value pairs', () => {
        render(<EMemoSettings {...adminProps} />);
        for (const title of [
            'Turnaround time rules',
            'Public holidays',
            'Offices and gateways',
            'Categories and rules',
            'Minute phrases',
            'Letterheads and signatures',
        ]) {
            expect(screen.getByRole('heading', { name: title })).toBeInTheDocument();
        }
        expect(screen.getByText('Christmas Day')).toBeInTheDocument();
        expect(screen.getByText('✓ Accounts')).toBeInTheDocument();
        expect(screen.getByText('Verify each year against the gazetted list.')).toBeInTheDocument();

        const save = screen.getAllByRole('button', { name: 'Save' })[0];
        expect(save).toBeDisabled();
        fireEvent.change(screen.getByLabelText('Normal turnaround in working days'), { target: { value: '4' } });
        expect(save).toBeEnabled();
        fireEvent.click(save);
        const [url, payload] = session.put.mock.calls[0];
        expect(url).toBe('/ememo.admin.settings.update');
        expect(payload.settings).toContainEqual({ key: 'ememo.tat.normal_days', value: '4' });
        expect(payload.settings).toContainEqual({ key: 'ememo.working_days', value: '1,2,3,4,5' });
    });

    it('changes nothing during Login As', () => {
        session.impersonation = { user_name: 'Admin' };
        render(<EMemoSettings {...adminProps} />);
        for (const button of screen.getAllByRole('button', { name: /Add/ })) expect(button).toBeDisabled();
        expect(screen.getByLabelText('Normal turnaround in working days')).toBeDisabled();
    });
});

const reportProps = {
    reports: [
        { key: 'register', title: 'Memo register', description: 'All memos with parties, status, tag' },
        { key: 'overdue', title: 'Overdue memos', description: 'Red items by holder and office' },
    ],
    report: null,
    filters: {},
    options: {
        departments: [{ id: 7, name: 'LEIT' }],
        divisions: [],
        units: [],
        categories: [],
        priorities: [{ value: 'normal', label: 'Normal' }],
        periods: [{ value: '2026-12', label: 'December 2026' }],
        default_period: '2026-12',
        scope: 'Whole Ministry',
    },
    summary: {
        dwell: [{ label: 'Office of the PS', average: 3.4, green: 22, orange: 18, red: 10 }],
        overdue: [{ department: 'LEIT', red: 3, longest: 9 }],
    },
    result: null,
    canExport: true,
};

describe('e-Memo reports', () => {
    beforeEach(() => session.get.mockClear());

    it('lists the reports with the dwell bars and overdue table', () => {
        render(<EMemoReports {...reportProps} />);
        expect(screen.getByRole('heading', { name: 'Reports' })).toBeInTheDocument();
        expect(screen.getByText(/Confidential memos appear as counts only/)).toBeInTheDocument();
        expect(screen.getByText('Office of the PS')).toBeInTheDocument();
        expect(screen.getByText('9 days')).toBeInTheDocument();
        expect(screen.getAllByRole('link', { name: 'Run report' })).toHaveLength(2);
        fireEvent.change(screen.getByLabelText('Department'), { target: { value: '7' } });
        expect(session.get).toHaveBeenCalledWith('/ememo.reports.index', { department: '7' }, expect.anything());
    });

    it('shows a result with the confidential count and exports', () => {
        const result = {
            title: 'Memo register',
            description: 'All memos with parties, status, tag',
            columns: [
                { key: 'reference', label: 'Reference', numeric: false },
                { key: 'subject', label: 'Subject', numeric: false },
            ],
            rows: [{ memo_id: 4, reference: 'MoES/LEIT/MEMO/2026/0001', subject: 'Laptops' }],
            total: 1,
            confidential: 2,
            note: null,
            limit: 500,
        };
        render(<EMemoReports {...reportProps} report="register" summary={null} result={result} />);
        expect(screen.getByText('2 confidential memos counted, not listed')).toBeInTheDocument();
        expect(screen.getByRole('link', { name: 'MoES/LEIT/MEMO/2026/0001' })).toHaveAttribute('href', '/ememo.show/4');
        expect(screen.getByRole('link', { name: /Excel/ })).toHaveAttribute('href', '/ememo.reports.export/register?format=xlsx');
        expect(screen.getByRole('link', { name: /All reports/ })).toBeInTheDocument();
    });

    it('offers no export without the permission', () => {
        render(
            <EMemoReports
                {...reportProps}
                report="register"
                summary={null}
                result={{
                    ...reportProps,
                    title: 'Memo register',
                    description: 'x',
                    columns: [],
                    rows: [],
                    total: 0,
                    confidential: 0,
                    note: null,
                    limit: 500,
                }}
                canExport={false}
            />,
        );
        expect(screen.queryByRole('link', { name: /Excel/ })).toBeNull();
        expect(screen.getByText('Nothing to report for these filters.')).toBeInTheDocument();
    });
});
