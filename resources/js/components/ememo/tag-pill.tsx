import { tagTone } from '@/lib/ememo';
import type { Labelled, TagValue } from '@/types/ememo';

/** Colour tag with its words, e.g. "Due soon" (never colour alone). */
export function TagPill({ tag }: { tag: Labelled<TagValue> }) {
    return <span className={`em-tag em-tag-${tagTone(tag.value)}`}>{tag.label}</span>;
}

export function PriorityPill({ priority }: { priority: Labelled }) {
    if (priority.value === 'normal') return null;
    return <span className={`em-pill ${priority.value === 'very_urgent' ? 'em-pill-bad' : 'em-pill-warn'}`}>{priority.label}</span>;
}

export function ConfidentialPill({ show }: { show: boolean }) {
    return show ? <span className="em-pill em-pill-bad">Confidential</span> : null;
}
