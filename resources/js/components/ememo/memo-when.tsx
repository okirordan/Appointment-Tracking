import type { MemoWhen as When } from '@/types/ememo';

/**
 * When a memo was received, sent, saved or closed, said plainly in a list:
 * the day (Today, Yesterday or the full date), the time, and how long ago.
 */
export default function MemoWhen({ when }: { when: When | null | undefined }) {
    if (!when) return <span className="em-when-none">—</span>;
    const relativeDay = when.day !== when.date;

    return (
        <div className="em-when">
            <span className="em-when-label">{when.label}</span>
            <time dateTime={when.iso} title={`${when.label} ${when.date} at ${when.time}`}>
                <span className="em-when-day">{when.day}</span>
                <span className="em-when-time">{when.time}</span>
            </time>
            <span className="em-when-sub">{relativeDay ? when.date : when.ago}</span>
        </div>
    );
}
