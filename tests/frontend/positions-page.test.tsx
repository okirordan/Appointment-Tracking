import AssignModal from '@/pages/admin/positions/assign-modal';
import PositionShow from '@/pages/admin/positions/show';
import { fireEvent, render, screen } from '@testing-library/react';
import type { ComponentProps, ReactNode } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';

const { post, errors, sent } = vi.hoisted(() => ({
    post: vi.fn(),
    errors: {} as Record<string, string>,
    sent: { transform: (data: object) => data },
}));

vi.mock('@/components/ats/app-shell', () => ({ default: ({ children }: { children: ReactNode }) => <div>{children}</div> }));
vi.mock('@/hooks/use-confirm', () => ({ useConfirm: () => vi.fn() }));
vi.mock('@inertiajs/react', async () => {
    const { useState } = await import('react');
    return {
        Link: ({ href, children }: { href: string; children: ReactNode }) => <a href={href}>{children}</a>,
        router: { get: vi.fn(), post: vi.fn() },
        useForm: (initial: Record<string, unknown>) => {
            const [data, set] = useState(initial);
            return {
                data,
                errors,
                processing: false,
                setData: (key: string | ((current: typeof data) => typeof data), value?: unknown) =>
                    set((current) => (typeof key === 'function' ? key(current) : { ...current, [key]: value })),
                clearErrors: vi.fn(),
                transform: (callback: (values: object) => object) => {
                    sent.transform = callback;
                },
                post: (url: string) => post(url, sent.transform(data)),
                put: vi.fn(),
            };
        },
    };
});
vi.stubGlobal('route', (name: string, id?: unknown) => `/${name}${typeof id === 'number' ? `/${id}` : ''}`);

const position = {
    id: 109,
    title: 'Senior IT Officer',
    official_title: null,
    abbreviation: 'SITO',
    suggested_abbreviation: null,
    organizational_unit_id: 1,
    office: 'ICT Division',
    department: 'LEIT',
    role_id: 1,
    role: 'Officer',
    supervisor_position_id: null,
    supervisor: null,
    hierarchy_level: 50,
    level: 'Senior officer',
    is_head: false,
    capacity: null,
    active: true,
    merged_into: null,
};

const page = (overrides = {}) =>
    ({
        position,
        appointments: [],
        past: [],
        reports: [],
        mergedFrom: [],
        openMemos: 0,
        blockers: [],
        history: [],
        form: { units: [], roles: [], levels: [] },
        today: '2026-12-10',
        ...overrides,
    }) as ComponentProps<typeof PositionShow>;

describe('Positions & Titles', () => {
    beforeEach(() => {
        post.mockClear();
        delete errors.confirm;
    });

    it('marks a post nobody holds as vacant and can deactivate it', () => {
        render(<PositionShow {...page()} />);
        expect(screen.getByText('Vacant')).toBeInTheDocument();
        expect(screen.getByRole('button', { name: 'Deactivate' })).toBeEnabled();
    });

    it('says what must be moved before a post is deactivated', () => {
        render(<PositionShow {...page({ blockers: ['2 position(s) report to it.'] })} />);
        expect(screen.getByRole('button', { name: 'Deactivate' })).toBeDisabled();
        expect(screen.getByText('2 position(s) report to it.')).toBeInTheDocument();
    });

    it('lets an officer who holds a post move or hold both', () => {
        const officer = { id: 74, label: 'Azena', holds: 'Senior IT Officer' };
        render(<AssignModal position={null} officer={officer} suggestions={[{ id: 9, label: 'Trainer' }]} today="2026-12-10" onClose={vi.fn()} />);
        fireEvent.click(screen.getByRole('button', { name: /Trainer/ }));
        expect(screen.getByRole('radio', { name: /Move/ })).toBeChecked();
        fireEvent.click(screen.getByRole('radio', { name: /Hold both/ }));
        fireEvent.click(screen.getByRole('button', { name: 'Assign' }));
        expect(post).toHaveBeenLastCalledWith('/admin.positions.assign/9', expect.objectContaining({ user_id: 74, keep_current: true }));
    });

    it('sends a confirmation only after the warning has been shown', () => {
        const modal = (
            <AssignModal
                position={{ id: 109, label: 'Senior IT Officer' }}
                officer={{ id: 74, label: 'Azena' }}
                today="2026-12-10"
                onClose={vi.fn()}
            />
        );
        const { unmount } = render(modal);
        fireEvent.click(screen.getByRole('button', { name: 'Assign' }));
        expect(post).toHaveBeenLastCalledWith('/admin.positions.assign/109', expect.objectContaining({ user_id: 74, confirmed: false }));
        unmount();

        errors.confirm = 'System access changes.\nThe post is already held.';
        render(modal);
        expect(screen.getAllByRole('listitem')).toHaveLength(2);
        fireEvent.click(screen.getByRole('button', { name: 'Assign anyway' }));
        expect(post).toHaveBeenLastCalledWith('/admin.positions.assign/109', expect.objectContaining({ confirmed: true }));
    });
});
