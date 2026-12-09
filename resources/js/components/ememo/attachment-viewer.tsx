import {
    ChevronLeft,
    ChevronRight,
    Download,
    ExternalLink,
    Eye,
    FileSpreadsheet,
    FileText,
    Image as ImageIcon,
    LoaderCircle,
    Maximize2,
    RotateCcw,
    RotateCw,
    X,
    ZoomIn,
    ZoomOut,
} from '@/components/icons';
import { cn } from '@/lib/utils';
import type { PreviewableFile } from '@/types/ememo';
import * as Dialog from '@radix-ui/react-dialog';
import { useCallback, useEffect, useRef, useState, type PointerEvent as ReactPointerEvent } from 'react';

const KIND_LABEL: Record<PreviewableFile['preview']['kind'], string> = {
    pdf: 'PDF document',
    image: 'Image',
    document: 'Word document',
    sheet: 'Spreadsheet',
    none: 'File',
};

export function FileIcon({ file, className }: { file: Pick<PreviewableFile, 'preview' | 'extension'>; className?: string }) {
    const kind = file.preview.kind;
    const Icon = kind === 'image' ? ImageIcon : kind === 'sheet' || ['xls', 'xlsx', 'csv'].includes(file.extension) ? FileSpreadsheet : FileText;

    return (
        <span className={cn('em-file-icon', `em-file-${kind === 'none' ? file.extension || 'file' : kind}`, className)} aria-hidden="true">
            <Icon />
            <span className="em-file-ext">{(file.extension || 'file').slice(0, 4)}</span>
        </span>
    );
}

/**
 * Reads memo attachments in the app without downloading them: PDFs in the
 * browser's own viewer, images with zoom, rotate and pan, and Word and Excel
 * files as formatted pages. Arrow keys move between files, Esc closes.
 */
export default function AttachmentViewer({ files, start, onClose }: { files: PreviewableFile[]; start: number; onClose: () => void }) {
    const [index, setIndex] = useState(() => Math.min(Math.max(start, 0), files.length - 1));
    const file = files[index];
    const many = files.length > 1;
    const [returnFocusTo] = useState(() =>
        typeof document !== 'undefined' && document.activeElement instanceof HTMLElement ? document.activeElement : null,
    );

    const go = useCallback((step: number) => setIndex((current) => (current + step + files.length) % files.length), [files.length]);

    // Image view state resets for each file.
    const [zoom, setZoom] = useState(1);
    const [rotation, setRotation] = useState(0);
    const [offset, setOffset] = useState({ x: 0, y: 0 });
    const [loading, setLoading] = useState(true);
    const [failed, setFailed] = useState(false);
    useEffect(() => {
        setZoom(1);
        setRotation(0);
        setOffset({ x: 0, y: 0 });
        setLoading(file?.preview.kind !== 'none');
        setFailed(false);
    }, [file]);

    const isImage = file?.preview.kind === 'image';
    const zoomBy = useCallback((factor: number) => {
        setZoom((current) => {
            const next = Math.min(6, Math.max(0.25, Math.round(current * factor * 100) / 100));
            if (next <= 1) setOffset({ x: 0, y: 0 });
            return next;
        });
    }, []);

    useEffect(() => {
        const onKey = (event: KeyboardEvent) => {
            if (event.target instanceof HTMLInputElement || event.target instanceof HTMLTextAreaElement) return;
            if (many && event.key === 'ArrowRight') go(1);
            else if (many && event.key === 'ArrowLeft') go(-1);
            else if (isImage && (event.key === '+' || event.key === '=')) zoomBy(1.25);
            else if (isImage && event.key === '-') zoomBy(0.8);
            else if (isImage && event.key === '0') {
                setZoom(1);
                setOffset({ x: 0, y: 0 });
            } else if (isImage && event.key.toLowerCase() === 'r') setRotation((current) => current + 90);
            else return;
            event.preventDefault();
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [many, go, isImage, zoomBy]);

    // Drag to pan a zoomed image.
    const drag = useRef<{ x: number; y: number; ox: number; oy: number } | null>(null);
    const onPointerDown = (event: ReactPointerEvent<HTMLDivElement>) => {
        if (!isImage || zoom <= 1) return;
        event.currentTarget.setPointerCapture(event.pointerId);
        drag.current = { x: event.clientX, y: event.clientY, ox: offset.x, oy: offset.y };
    };
    const onPointerMove = (event: ReactPointerEvent<HTMLDivElement>) => {
        if (!drag.current) return;
        setOffset({ x: drag.current.ox + event.clientX - drag.current.x, y: drag.current.oy + event.clientY - drag.current.y });
    };
    const onPointerUp = () => {
        drag.current = null;
    };

    if (!file) return null;
    const kind = file.preview.kind;
    const url = file.preview.url;

    return (
        <Dialog.Root open onOpenChange={(open) => !open && onClose()}>
            <Dialog.Portal>
                <Dialog.Overlay className="em-viewer-backdrop" />
                <Dialog.Content
                    className="em-viewer"
                    aria-describedby={undefined}
                    onCloseAutoFocus={(event) => {
                        event.preventDefault();
                        if (returnFocusTo?.isConnected) returnFocusTo.focus({ preventScroll: true });
                    }}
                >
                    <header className="em-viewer-bar">
                        <div className="em-viewer-file">
                            <FileIcon file={file} />
                            <div className="em-viewer-names">
                                <Dialog.Title className="em-viewer-title">{file.name}</Dialog.Title>
                                <span className="em-viewer-meta">
                                    {KIND_LABEL[kind]} · {file.size}
                                    {file.added_by && ` · added by ${file.added_by}`}
                                    {file.added_at && ` · ${file.added_at}`}
                                </span>
                            </div>
                        </div>
                        <div className="em-viewer-tools" role="toolbar" aria-label="Viewer controls">
                            {many && (
                                <span className="em-viewer-count" aria-live="polite">
                                    {index + 1} of {files.length}
                                </span>
                            )}
                            {isImage && (
                                <span className="em-viewer-group">
                                    <button
                                        type="button"
                                        className="em-viewer-btn"
                                        onClick={() => zoomBy(0.8)}
                                        aria-label="Zoom out"
                                        title="Zoom out (−)"
                                    >
                                        <ZoomOut aria-hidden="true" />
                                    </button>
                                    <button
                                        type="button"
                                        className="em-viewer-zoom"
                                        onClick={() => {
                                            setZoom(1);
                                            setOffset({ x: 0, y: 0 });
                                        }}
                                        title="Fit to screen (0)"
                                    >
                                        {Math.round(zoom * 100)}%
                                    </button>
                                    <button
                                        type="button"
                                        className="em-viewer-btn"
                                        onClick={() => zoomBy(1.25)}
                                        aria-label="Zoom in"
                                        title="Zoom in (+)"
                                    >
                                        <ZoomIn aria-hidden="true" />
                                    </button>
                                    <button
                                        type="button"
                                        className="em-viewer-btn"
                                        onClick={() => setRotation((current) => current - 90)}
                                        aria-label="Rotate left"
                                        title="Rotate left"
                                    >
                                        <RotateCcw aria-hidden="true" />
                                    </button>
                                    <button
                                        type="button"
                                        className="em-viewer-btn"
                                        onClick={() => setRotation((current) => current + 90)}
                                        aria-label="Rotate right"
                                        title="Rotate right (R)"
                                    >
                                        <RotateCw aria-hidden="true" />
                                    </button>
                                </span>
                            )}
                            <span className="em-viewer-group">
                                {url && (
                                    <a
                                        className="em-viewer-btn"
                                        href={url}
                                        target="_blank"
                                        rel="noreferrer"
                                        aria-label="Open in a new tab"
                                        title="Open in a new tab"
                                    >
                                        <ExternalLink aria-hidden="true" />
                                    </a>
                                )}
                                <a className="em-viewer-btn" href={file.download_url} aria-label="Download" title="Download">
                                    <Download aria-hidden="true" />
                                </a>
                                <Dialog.Close className="em-viewer-btn em-viewer-close" aria-label="Close preview" title="Close (Esc)">
                                    <X aria-hidden="true" />
                                </Dialog.Close>
                            </span>
                        </div>
                    </header>

                    <div className="em-viewer-stage">
                        {many && (
                            <button
                                type="button"
                                className="em-viewer-nav em-viewer-prev"
                                onClick={() => go(-1)}
                                aria-label="Previous file"
                                title="Previous (←)"
                            >
                                <ChevronLeft aria-hidden="true" />
                            </button>
                        )}

                        {loading && !failed && kind !== 'none' && (
                            <div className="em-viewer-loading" role="status">
                                <LoaderCircle aria-hidden="true" />
                                <span>Opening {file.name}…</span>
                            </div>
                        )}

                        {(kind === 'none' || failed || !url) && (
                            <div className="em-viewer-empty">
                                <FileIcon file={file} className="em-file-icon-lg" />
                                <h2>{failed ? 'This file could not be shown' : 'No preview for this file type'}</h2>
                                <p>
                                    {failed
                                        ? 'It may be damaged or in a format the browser cannot display.'
                                        : `Older .${file.extension} files cannot be shown in the browser. Download it to open it on your computer.`}
                                </p>
                                <a className="em-btn em-btn-primary" href={file.download_url}>
                                    <Download aria-hidden="true" /> Download {file.size}
                                </a>
                            </div>
                        )}

                        {kind === 'image' && url && !failed && (
                            <div
                                className={cn('em-viewer-canvas', zoom > 1 && 'is-zoomed')}
                                onPointerDown={onPointerDown}
                                onPointerMove={onPointerMove}
                                onPointerUp={onPointerUp}
                                onPointerCancel={onPointerUp}
                                onDoubleClick={() => {
                                    if (zoom > 1) {
                                        setZoom(1);
                                        setOffset({ x: 0, y: 0 });
                                    } else setZoom(2);
                                }}
                                onWheel={(event) => {
                                    if (!event.ctrlKey && !event.metaKey) return;
                                    zoomBy(event.deltaY < 0 ? 1.1 : 0.9);
                                }}
                            >
                                <img
                                    key={url}
                                    src={url}
                                    alt={file.name}
                                    draggable={false}
                                    className={cn(loading && 'is-loading')}
                                    style={{ transform: `translate(${offset.x}px, ${offset.y}px) scale(${zoom}) rotate(${rotation}deg)` }}
                                    onLoad={() => setLoading(false)}
                                    onError={() => {
                                        setLoading(false);
                                        setFailed(true);
                                    }}
                                />
                            </div>
                        )}

                        {kind === 'pdf' && url && !failed && (
                            <iframe
                                key={url}
                                className="em-viewer-frame"
                                src={`${url}#view=FitH`}
                                title={file.name}
                                onLoad={() => setLoading(false)}
                            />
                        )}

                        {(kind === 'document' || kind === 'sheet') && url && !failed && (
                            // Converted on the server to a static page: no scripts are allowed to run in it.
                            <iframe
                                key={url}
                                className="em-viewer-frame em-viewer-page"
                                src={url}
                                title={file.name}
                                sandbox=""
                                onLoad={() => setLoading(false)}
                            />
                        )}

                        {many && (
                            <button
                                type="button"
                                className="em-viewer-nav em-viewer-next"
                                onClick={() => go(1)}
                                aria-label="Next file"
                                title="Next (→)"
                            >
                                <ChevronRight aria-hidden="true" />
                            </button>
                        )}
                    </div>

                    {many && (
                        <nav className="em-viewer-strip" aria-label="Attachments">
                            {files.map((item, position) => (
                                <button
                                    key={item.id}
                                    type="button"
                                    className={cn('em-viewer-thumb', position === index && 'is-current')}
                                    aria-current={position === index ? 'true' : undefined}
                                    onClick={() => setIndex(position)}
                                    title={item.name}
                                >
                                    <FileIcon file={item} />
                                    <span>{item.name}</span>
                                </button>
                            ))}
                        </nav>
                    )}
                    {isImage && !failed && (
                        <p className="em-viewer-hint">
                            <Maximize2 aria-hidden="true" /> Double-click to zoom, drag to move, Ctrl + scroll to zoom finely.
                        </p>
                    )}
                </Dialog.Content>
            </Dialog.Portal>
        </Dialog.Root>
    );
}

/** A list of files that open in the viewer, with a download link beside each. */
export function AttachmentCards({
    files,
    label = 'Attachments',
    compact = false,
    onRemove,
}: {
    files: (PreviewableFile & { remove_url?: string | null })[];
    label?: string;
    compact?: boolean;
    onRemove?: (file: PreviewableFile & { remove_url?: string | null }) => void;
}) {
    const [open, setOpen] = useState<number | null>(null);
    if (files.length === 0) return null;

    return (
        <>
            <ul className={cn('em-file-cards', compact && 'is-compact')} aria-label={label}>
                {files.map((file, position) => (
                    <li key={file.id} className="em-file-card">
                        <button type="button" className="em-file-open" onClick={() => setOpen(position)} aria-label={`Preview ${file.name}`}>
                            <FileIcon file={file} />
                            <span className="em-file-text">
                                <span className="em-file-name">{file.name}</span>
                                <span className="em-file-meta">
                                    {file.size}
                                    {file.added_by && ` · ${file.added_by}`}
                                </span>
                            </span>
                        </button>
                        <span className="em-file-actions">
                            <button type="button" className="em-file-action" onClick={() => setOpen(position)} title="Preview">
                                <Eye aria-hidden="true" />
                                <span>{file.preview.kind === 'none' ? 'Details' : 'Preview'}</span>
                            </button>
                            <a
                                className="em-file-action"
                                href={file.download_url}
                                title={`Download ${file.name}`}
                                aria-label={`Download ${file.name}`}
                            >
                                <Download aria-hidden="true" />
                            </a>
                            {onRemove && file.remove_url && (
                                <button
                                    type="button"
                                    className="em-file-action em-file-remove"
                                    onClick={() => onRemove(file)}
                                    aria-label={`Remove ${file.name}`}
                                >
                                    <X aria-hidden="true" />
                                </button>
                            )}
                        </span>
                    </li>
                ))}
            </ul>
            {open !== null && <AttachmentViewer files={files} start={open} onClose={() => setOpen(null)} />}
        </>
    );
}
