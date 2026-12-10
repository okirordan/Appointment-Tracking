import type { FirstThru, Office, TagValue, ThruStop } from '@/types/ememo';

/** FR-1.2: a memo subject is at most 250 characters. */
export const SUBJECT_LIMIT = 250;

export function subjectCounter(subject: string, limit = SUBJECT_LIMIT): { remaining: number; over: boolean; label: string } {
    const remaining = limit - [...subject].length;
    return {
        remaining,
        over: remaining < 0,
        label: remaining < 0 ? `${-remaining} over the limit` : `${remaining} of ${limit} characters left`,
    };
}

/** The note shown under the compose form for memo types with special handling. */
export function typeNote(type: string): string | null {
    switch (type) {
        case 'circular':
            return 'Circular: send to many offices at once. Each office acknowledges receipt; there is no action clock unless you choose “For action”.';
        case 'submission':
            return 'Submission to the Minister: PS/ES is added as a Thru stop that cannot be removed, and the Office of the PS records the Minister’s decision.';
        case 'loose_minute':
            return 'Loose minute: a short note between offices, numbered in its own series.';
        case 'custom':
            return 'Custom: the type you enter is printed as the memo’s heading. It is routed like an internal memo and numbered in its own series.';
        default:
            return null;
    }
}

type Ranked = { id: number; level?: number; unit_id?: number | null; source?: string };

/** Whether this officer may be Thru 1: the writer's immediate senior, or someone of their unit ranked between them. */
export function canBeFirst(stop: Ranked, first: FirstThru): boolean {
    const level = stop.level ?? 0;
    return stop.id === first.office.id || (first.units.includes(stop.unit_id ?? 0) && level >= first.level && level < first.below);
}

/**
 * Thru officers in the order the memo climbs: the immediate senior first, then
 * by rank, the highest last. Officers of the same rank keep the order they were
 * chosen in, and a submission still ends with PS/ES. The server does the same
 * when it saves (MemoRoutingService::climbingOrder).
 */
export function orderThru<T extends Ranked>(stops: T[], first: FirstThru | null): T[] {
    const rank = (stop: T) => (stop.source === 'submission' ? -1 : (stop.level ?? 0));
    const ordered = [...stops].sort((a, b) => rank(b) - rank(a));
    const senior = first ? ordered.find((stop) => canBeFirst(stop, first)) : undefined;
    return senior ? [senior, ...ordered.filter((stop) => stop !== senior)] : ordered;
}

/**
 * The Thru chain: the officers the originator chose and those a rule adds (a
 * submission through the PS, a category's offices), in climbing order.
 */
export function chainThru(suggested: ThruStop[], chosen: Office[], first: FirstThru | null = null): ThruStop[] {
    const required = suggested.filter((stop) => stop.required);
    const requiredIds = new Set(required.map((stop) => stop.id));
    const picked: ThruStop[] = chosen
        .filter((office) => !requiredIds.has(office.id))
        .map(({ id, label, officer, level, unit_id }) => ({ id, label, officer, level, unit_id, required: false, source: 'manual' }));
    return orderThru([...required, ...picked], first);
}

/** Officers on the originator's reporting line not yet in the chain: offered as a quick add, never imposed. */
export function lineToAdd(suggested: ThruStop[], chain: { id: number }[]): ThruStop[] {
    const inChain = new Set(chain.map((stop) => stop.id));
    return suggested.filter((stop) => !stop.required && !inChain.has(stop.id));
}

/** "you → SITO → PITO → Commissioner", from the form's current selections. */
export function routeLine(thru: { label: string }[], to: { label: string }[]): string | null {
    if (to.length === 0) return null;
    return ['you', ...thru.map((stop) => stop.label), to.map((office) => office.label).join(' and ')].join(' → ');
}

/** Plain-language step list for the route preview card. */
export function routePreview(input: {
    from: string | null;
    thru: { label: string }[];
    gateway: string | null;
    to: { label: string }[];
    action: string;
}): { label: string; role: string }[] {
    const steps: { label: string; role: string }[] = [];
    steps.push({ label: input.from ?? 'Choose the office this memo is from', role: 'Signs' });
    input.thru.forEach((stop) => steps.push({ label: stop.label, role: 'Thru' }));
    if (input.gateway) steps.push({ label: input.gateway, role: 'Gateway' });
    const toRole = input.action === 'for_approval' ? 'Decides' : 'Receives';
    if (input.to.length === 0) steps.push({ label: 'Add at least one To office', role: toRole });
    input.to.forEach((office) => steps.push({ label: office.label, role: toRole }));
    return steps;
}

/** Status colours always come with words (never colour alone). */
export function tagTone(tag: TagValue): 'neutral' | 'good' | 'warn' | 'bad' {
    return ({ grey: 'neutral', green: 'good', orange: 'warn', red: 'bad' } as const)[tag];
}

/**
 * BR-12 in words, for the minute dialog: a minute inherits the holder's
 * remaining time and can only be made quicker, never slower.
 */
export function minuteDueHint(due: { due: string; ceiling: string | null; clamped: boolean } | null): string {
    if (due === null) return '';
    if (due.clamped && due.ceiling) {
        return `Your own deadline is ${due.ceiling}, so this minute falls due then, not on the date you chose.`;
    }
    if (due.ceiling) return `Due ${due.due}. A minute cannot fall due after your own deadline (${due.ceiling}).`;
    return `Due ${due.due}, from the memo’s priority.`;
}

export interface ComposerRule {
    /** choose: everyone or one office; direct: one office only; inherit: follows the message it answers or corrects. */
    audience: 'choose' | 'direct' | 'inherit';
    /** The earlier message this kind must point at. */
    needs: 'query' | 'own' | null;
    hint: string;
}

/** What the thread composer asks for, by message kind (FR-5.2). */
export function composerRule(kind: string): ComposerRule {
    switch (kind) {
        case 'query':
            return {
                audience: 'direct',
                needs: null,
                hint: 'A query goes to one office. Your clock on this memo pauses until they answer.',
            };
        case 'response':
            return { audience: 'inherit', needs: 'query', hint: 'Your answer goes to whoever asked, and their clock resumes.' };
        case 'correction':
            return {
                audience: 'inherit',
                needs: 'own',
                hint: 'A correction is added after your message. The original stays in the thread unchanged.',
            };
        case 'feedback':
            return { audience: 'choose', needs: null, hint: 'Feedback on a minute you received also stops your clock on it.' };
        default:
            return { audience: 'choose', needs: null, hint: '' };
    }
}

/** Folder filters that are set, for the "Save filter" button and chips. */
export function activeFilters(filters: Record<string, string | undefined>): Record<string, string> {
    return Object.fromEntries(
        Object.entries(filters).filter((entry): entry is [string, string] => typeof entry[1] === 'string' && entry[1].trim() !== ''),
    );
}

/** FR-6.1: outcomes that must say why (conditions, reasons, or until when). */
export function decisionNeedsNote(outcome: string): boolean {
    return outcome === 'approved_with_conditions' || outcome === 'not_approved' || outcome === 'deferred';
}

/** The label for the note field, by outcome. */
export function decisionNoteLabel(outcome: string): string {
    switch (outcome) {
        case 'approved_with_conditions':
            return 'Conditions';
        case 'not_approved':
            return 'Reason';
        case 'deferred':
            return 'Why deferred, or until when';
        default:
            return 'Note (optional)';
    }
}

/** "1 day", "3 days"; "Today" for less than a day. */
export function daysLabel(days: number): string {
    if (days < 1) return 'Today';
    return days === 1 ? '1 day' : `${days} days`;
}

/**
 * The prototype's short form for a memo in a list: the serial at the end of
 * the reference ("MoES/LEIT/MEMO/2026/0146" → "0146"), or the subject's
 * first words for a memo with no reference yet.
 */
export function shortReference(reference: string | null, subject: string): string {
    if (reference) return reference.split('/').pop() || reference;
    const words = subject.split(/\s+/).slice(0, 3).join(' ');
    return words.length < subject.length ? `${words}…` : words;
}
