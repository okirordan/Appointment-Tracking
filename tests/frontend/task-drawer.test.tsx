import { TaskSlideover, taskHistoryEntries } from '@/pages/tasks/index';
import type { TaskDetail } from '@/types';
import { render, screen, within } from '@testing-library/react';
import type { AnchorHTMLAttributes } from 'react';
import { beforeEach, expect, it, vi } from 'vitest';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: (props: AnchorHTMLAttributes<HTMLAnchorElement>) => <a {...props} />,
    usePage: () => ({ url: '/tasks', props: { auth: { user: { id: 7, full_name: 'Officer Example' } } } }),
    useForm: (initial: Record<string, unknown>) => ({
        data: initial,
        setData: vi.fn(),
        post: vi.fn(),
        processing: false,
        errors: {},
        reset: vi.fn(),
        clearErrors: vi.fn(),
    }),
    router: { visit: vi.fn(), get: vi.fn(), post: vi.fn(), reload: vi.fn(), on: () => () => undefined },
}));

const INSTRUCTION = 'Please handle';

function task(overrides: Partial<TaskDetail> = {}): TaskDetail {
    return {
        id: 1,
        reference: 'PS-2026-001',
        title: 'Establish six primary schools',
        description: 'Establish six primary schools',
        initial_instruction: INSTRUCTION,
        status: 'Awaiting Review',
        status_class: 'st-review',
        priority: 'Urgent',
        priority_class: 'pr-urgent',
        due_label: '31/07/2026',
        overdue: false,
        days_overdue_label: null,
        progress: 25,
        progress_class: 'warn',
        assigned_by_name: 'Kedrace Turyagyenda',
        assigned_to_name: 'Patrick Muinda',
        assignment_target_type: 'individual',
        assignment_target_label: 'Patrick Muinda',
        department_name: 'Physical Education and Sports',
        division_name: null,
        workstream_name: null,
        department_support: null,
        viewing_status: 'Viewed',
        first_viewed_at: '08/12/2026 12:41',
        first_viewed_by: 'Patrick Muinda',
        active_assignees: [{ user_id: 2, name: 'Patrick Muinda', title: null, assigned_at: '23/07/2026' }],
        ownership: {
            creator: 'Kedrace Turyagyenda',
            owner: 'Kedrace Turyagyenda',
            current_assignee: 'Patrick Muinda',
            responsible_officer: 'Patrick Muinda',
            current_reviewer: 'Duncans Mugumya',
            final_approver: 'Kedrace Turyagyenda',
        },
        approval_status: 'Pending',
        workflow_route: [
            {
                id: 11,
                sequence: 1,
                sender_name: 'Kedrace Turyagyenda',
                recipient_name: 'Duncans Mugumya',
                recipient_inactive: false,
                position_name: null,
                role_name: null,
                status: 'Delegated',
                status_value: 'delegated',
                instructions: INSTRUCTION,
                assigned_at: '16/07/2026 13:03',
                due_at: '30/07/2026 00:00',
                submitted_at: '',
                reviewed_at: '',
                review_decision: null,
                reviewer_comments: null,
                is_skipped: false,
                is_current: false,
                is_direct: true,
            },
        ],
        withdrawal_history: [],
        pending_submission: null,
        review_history: [],
        mail_origin: null,
        evidence: [],
        history: [
            { id: 1, action_type: 'Created', by: 'Kedrace Turyagyenda', when_label: '16/07/2026 13:03', at: '2026-07-16T13:03:00+03:00', note: INSTRUCTION, status: null },
            { id: 2, action_type: 'Delegated', by: 'Kedrace Turyagyenda', when_label: '16/07/2026 13:03', at: '2026-07-16T13:03:30+03:00', note: null, status: null },
            { id: 3, action_type: 'Viewed', by: 'Patrick Muinda', when_label: '17/07/2026 09:00', at: '2026-07-17T09:00:00+03:00', note: null, status: null },
            { id: 4, action_type: 'Progress Updated', by: 'Duncans Mugumya', when_label: '18/07/2026 13:08', at: '2026-07-18T13:08:00+03:00', note: 'Task received', status: 'In Progress' },
        ],
        annotations: [
            { id: 21, author: 'Kedrace Turyagyenda', author_role: null, when_label: '16/07/2026 13:03', at: '2026-07-16T13:03:00+03:00', text: INSTRUCTION },
            { id: 22, author: 'Duncans Mugumya', author_role: 'Commissioner', when_label: '17/07/2026 06:53', at: '2026-07-17T06:53:00+03:00', text: 'Site inspection scheduled.' },
        ],
        can_update_progress: true,
        can_submit: true,
        can_delegate: true,
        can_review: false,
        can_reassign: false,
        can_unassign: false,
        can_annotate: true,
        ...overrides,
    } as unknown as TaskDetail;
}

beforeEach(() => {
    vi.stubGlobal('route', (name: string) => `/${name}`);
});

it('reads top to bottom: next step, brief, people, route, evidence, history', () => {
    render(<TaskSlideover task={task()} updateStatusOptions={[]} onClose={() => undefined} />);

    const headings = screen.getAllByRole('heading', { level: 3 }).map((heading) => heading.textContent?.replace(/\d+$/, ''));
    expect(headings).toEqual(['Your next step', 'What is required', 'People', 'How it has moved', 'Evidence', 'History']);

    const actions = within(screen.getByRole('region', { name: 'Your next step' })).getAllByRole('button');
    expect(actions.map((button) => button.textContent)).toEqual(['Record progress', 'Submit work upward', 'Delegate onward']);
    expect(actions[0]).toHaveClass('btn-primary');
});

it('shows the opening instruction once and does not repeat the title or names', () => {
    render(<TaskSlideover task={task()} updateStatusOptions={[]} onClose={() => undefined} />);

    expect(screen.getAllByText(INSTRUCTION)).toHaveLength(1);
    expect(screen.getAllByText('Establish six primary schools')).toHaveLength(1);
    const people = screen.getByRole('region', { name: 'People' });
    expect(within(people).queryByText('Now with')).not.toBeInTheDocument();
    expect(within(people).queryByText('Responsible officer')).not.toBeInTheDocument();
    expect(within(people).queryByText('Final approver')).not.toBeInTheDocument();
    expect(within(people).getByText('Reviewer')).toBeInTheDocument();
});

it('hides the next-step section when the viewer has nothing to do', () => {
    render(
        <TaskSlideover
            task={task({ can_update_progress: false, can_submit: false, can_delegate: false })}
            updateStatusOptions={[]}
            onClose={() => undefined}
        />,
    );

    expect(screen.queryByRole('region', { name: 'Your next step' })).not.toBeInTheDocument();
});

it('builds one newest-first history without delegations, views or the repeated instruction', () => {
    const entries = taskHistoryEntries(task());

    expect(entries.map((entry) => entry.title)).toEqual(['Progress update · In Progress', 'Note', 'Created']);
    expect(entries[2].text).toBeNull();
});
