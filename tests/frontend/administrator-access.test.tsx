import UserProfile from '@/pages/admin/users/show';
import { fireEvent, render, screen } from '@testing-library/react';
import type { ComponentProps, ReactNode } from 'react';
import { describe, expect, it, vi } from 'vitest';

vi.mock('@/components/ats/app-shell', () => ({ default: ({ children }: { children: ReactNode }) => <div>{children}</div> }));
vi.mock('@/hooks/use-confirm', () => ({ useConfirm: () => vi.fn() }));
vi.mock('@inertiajs/react', async () => {
    const { useState } = await import('react');
    return {
        router: { get: vi.fn() },
        useForm: (initial: Record<string, string>) => {
            const [data, set] = useState(initial);
            const setData = (key: string | ((current: typeof data) => typeof data), value?: string) =>
                set((current) => (typeof key === 'function' ? key(current) : { ...current, [key]: value ?? '' }));
            return { data, setData, errors: {}, processing: false, put: vi.fn(), post: vi.fn(), delete: vi.fn(), reset: vi.fn() };
        },
    };
});
vi.stubGlobal('route', (name: string) => `/${name}`);

const props = (roleId: number, canManageAdministrators: boolean) =>
    ({
        userRecord: {
            id: 1,
            full_name: 'Amina Nakato',
            title: 'Officer',
            username: 'anakato',
            email: null,
            employee_number: null,
            role_id: roleId,
            role_label: 'Role',
            supervisor_user_id: null,
            supervisor_name: null,
            position_id: null,
            organizational_unit_id: 17,
            position_name: null,
            further_positions: [],
            organization_path: 'LEIT',
            supported_office_name: null,
            supported_supervisor_name: null,
            active: true,
            deleted: false,
            deletion_reason: null,
            deleted_at_label: null,
        },
        changes: [],
        positionChanges: [],
        lifecycle: [],
        roleOptions: [
            { value: '1', label: 'System Administrator', name: 'sysadmin' },
            { value: '4', label: 'Commissioner', name: 'commissioner' },
            { value: '6', label: 'Officer', name: 'officer' },
        ],
        organizationOptions: [],
        positionOptions: [{ id: 9, title: 'IT Officer – Computer Programming', organizational_unit_id: 17, role_id: 6 }],
        userOptions: [],
        today: '2026-12-10',
        canManageAdministrators,
        administratorDepartment: 'LEIT',
    }) as ComponentProps<typeof UserProfile>;

const role = () => screen.getByLabelText('Role *') as HTMLSelectElement;
const takePosition = () => fireEvent.change(screen.getByLabelText('Approved position'), { target: { value: '9' } });
const choices = () => Array.from(role().options).map((option) => option.text);

describe('administrator access on the user profile', () => {
    it('keeps System Administrator selected when the person is given a position', () => {
        render(<UserProfile {...props(1, false)} />);
        takePosition();
        expect(role().value).toBe('1');
        expect(role().disabled).toBe(true);
        expect((screen.getByLabelText('Title / designation') as HTMLInputElement).value).toBe('IT Officer – Computer Programming');
    });

    it('lets a Super Admin make someone with a position an administrator', () => {
        render(<UserProfile {...props(4, true)} />);
        takePosition();
        expect(role().value).toBe('6');
        expect(choices()).toEqual(['System Administrator', 'Officer']);
        expect(role().disabled).toBe(false);
        expect(screen.getByText(/For LEIT staff only/)).toBeTruthy();
    });

    it('does not offer it to ordinary administrators', () => {
        render(<UserProfile {...props(6, false)} />);
        expect(choices()).toEqual(['Commissioner', 'Officer']);
        takePosition();
        expect(role().disabled).toBe(true);
    });
});
