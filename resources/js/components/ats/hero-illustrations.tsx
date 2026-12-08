import type { ReactElement } from 'react';

/**
 * Line-art illustrations for the dashboard heroes (see page-hero.tsx).
 *
 * One style for all of them: a 240 × 140 canvas, a dashed "route" along the
 * bottom, 1.5px rounded strokes in the primary colour, paper-coloured fills
 * so shapes overlap cleanly, and one small accent fill in the secondary gold.
 * The colours come from the theme tokens through CSS classes (.l line,
 * .d dashed line, .p paper fill, .a accent fill), so the drawings follow
 * light and dark themes. They are decoration: hidden from assistive tech.
 */

export type HeroIllustrationName = 'office-exchange' | 'envelope-checklist' | 'org-tree' | 'filing-tray' | 'mail-routes';

/** A small closed envelope, drawn from its top-left corner. */
function Envelope({ x, y, w = 30, h = 20, accent = false }: { x: number; y: number; w?: number; h?: number; accent?: boolean }) {
    return (
        <g>
            <rect className={accent ? 'a l' : 'p l'} x={x} y={y} width={w} height={h} rx={2} />
            <path className="l" d={`M${x} ${y + 1} L${x + w / 2} ${y + h * 0.6} L${x + w} ${y + 1}`} />
        </g>
    );
}

/** A sheet of paper with text lines and a folded corner. */
function Sheet({ x, y, w = 26, h = 34, lines = 3 }: { x: number; y: number; w?: number; h?: number; lines?: number }) {
    const fold = 7;
    return (
        <g>
            <path className="p l" d={`M${x} ${y} H${x + w - fold} L${x + w} ${y + fold} V${y + h} H${x} Z`} />
            <path className="l" d={`M${x + w - fold} ${y} V${y + fold} H${x + w}`} />
            {Array.from({ length: lines }, (_, i) => (
                <path key={i} className="l" d={`M${x + 5} ${y + 13 + i * 6} H${x + w - (i === lines - 1 ? 11 : 5)}`} />
            ))}
        </g>
    );
}

/** A small office building with a pitched roof and windows. */
function Office({ x }: { x: number }) {
    return (
        <g>
            <path className="p l" d={`M${x} 112 V66 L${x + 26} 50 L${x + 52} 66 V112`} />
            <path className="l" d={`M${x + 10} 76 h8 M${x + 34} 76 h8 M${x + 10} 88 h8 M${x + 34} 88 h8`} />
            <rect className="p l" x={x + 20} y={96} width={12} height={16} rx={1.5} />
        </g>
    );
}

const ground = <path className="d" d="M8 112.5 H232" />;

const ILLUSTRATIONS: Record<HeroIllustrationName, ReactElement> = {
    // Secretary Office: documents passing between two offices.
    'office-exchange': (
        <>
            {ground}
            <Office x={18} />
            <Office x={170} />
            <path className="d" d="M58 46 C88 8 152 8 182 46" />
            <g transform="rotate(-8 120 28)">
                <Sheet x={107} y={12} w={26} h={32} lines={2} />
                <rect className="a" x={112} y={36} width={10} height={3} rx={1} />
            </g>
        </>
    ),
    // My Dashboard: an envelope in front of a checklist.
    'envelope-checklist': (
        <>
            {ground}
            <rect className="p l" x={118} y={18} width={74} height={94} rx={4} />
            <rect className="p l" x={140} y={12} width={30} height={12} rx={3} />
            {[38, 56, 74, 92].map((y, i) => (
                <g key={y}>
                    <rect className={i === 0 ? 'a l' : 'p l'} x={130} y={y - 5} width={10} height={10} rx={2} />
                    {i < 2 && <path className="l" d={`M132 ${y} l2.5 2.5 l4 -5`} />}
                    <path className="l" d={`M148 ${y} H${i % 2 ? 172 : 180}`} />
                </g>
            ))}
            <Envelope x={42} y={64} w={84} h={48} />
            <circle className="a l" cx={84} cy={93} r={6} />
        </>
    ),
    // Admin: the organisation as a tree of offices, mail at each branch.
    'org-tree': (
        <>
            {ground}
            <path className="l" d="M120 42 V58 M46 58 H194 M46 58 V70 M120 58 V70 M194 58 V70" />
            <rect className="a l" x={96} y={18} width={48} height={24} rx={4} />
            <path className="l" d="M106 27 H134 M106 33 H126" />
            {[22, 96, 170].map((x) => (
                <g key={x}>
                    <rect className="p l" x={x} y={70} width={48} height={24} rx={4} />
                    <path className="l" d={`M${x + 10} 79 H${x + 38} M${x + 10} 85 H${x + 30}`} />
                </g>
            ))}
            <Envelope x={34} y={100} w={22} h={12} />
            <Envelope x={182} y={100} w={22} h={12} />
        </>
    ),
    // Department: folders standing in a filing tray.
    'filing-tray': (
        <>
            {ground}
            <path className="p l" d="M84 34 h20 l4 6 h44 v58 h-68 Z" />
            <path className="p l" d="M74 46 h20 l4 6 h56 v46 h-80 Z" />
            <Sheet x={128} y={20} w={30} h={40} lines={3} />
            <rect className="a" x={134} y={52} width={12} height={3} rx={1} />
            <path className="p l" d="M56 86 H184 L174 112 H66 Z" />
            <path className="l" d="M100 98 H140" />
        </>
    ),
    // Executive: mail routes from across the ministry meeting at one desk.
    'mail-routes': (
        <>
            {ground}
            <path className="d" d="M40 40 C70 40 88 62 104 74" />
            <path className="d" d="M30 96 C60 96 84 90 104 86" />
            <path className="d" d="M206 46 C176 46 154 64 140 74" />
            <Envelope x={18} y={30} w={26} h={17} />
            <Envelope x={8} y={88} w={26} h={17} />
            <Envelope x={200} y={36} w={26} h={17} accent />
            <path className="p l" d="M96 92 H148 V112 H96 Z" />
            <Sheet x={104} y={58} w={22} h={30} lines={2} />
            <Sheet x={118} y={52} w={22} h={34} lines={3} />
        </>
    ),
};

export default function HeroIllustration({ name, className }: { name: HeroIllustrationName; className?: string }) {
    return (
        <svg
            className={className ? `hero-art ${className}` : 'hero-art'}
            viewBox="0 0 240 140"
            aria-hidden="true"
            focusable="false"
            data-illustration={name}
        >
            {ILLUSTRATIONS[name]}
        </svg>
    );
}
