import { cn } from '@/lib/utils';
import { TableKit } from '@tiptap/extension-table';
import { EditorContent, useEditor, useEditorState, type Editor } from '@tiptap/react';
import StarterKit from '@tiptap/starter-kit';
import { useEffect } from 'react';

interface Props {
    id: string;
    value: string;
    onChange: (html: string) => void;
    labelledBy: string;
    describedBy?: string;
    invalid?: boolean;
    disabled?: boolean;
}

/**
 * Memo body editor (FR-1.2): bold, italic, underline, bulleted and numbered
 * lists (1, 2, 3 or i, ii, iii), quotes and simple tables. Links, images and
 * pasted styles are not offered; the server cleans whatever is sent anyway.
 */
export default function RichTextEditor({ id, value, onChange, labelledBy, describedBy, invalid, disabled }: Props) {
    const editor = useEditor({
        extensions: [
            StarterKit.configure({ link: false, code: false, codeBlock: false, horizontalRule: false, heading: { levels: [3, 4] } }),
            TableKit.configure({ table: { resizable: false } }),
        ],
        content: value,
        editable: !disabled,
        immediatelyRender: false,
        editorProps: {
            attributes: {
                id,
                class: 'em-editor-area',
                role: 'textbox',
                'aria-multiline': 'true',
                'aria-labelledby': labelledBy,
                ...(describedBy ? { 'aria-describedby': describedBy } : {}),
                ...(invalid ? { 'aria-invalid': 'true' } : {}),
            },
        },
        onUpdate: ({ editor: current }) => onChange(current.isEmpty ? '' : current.getHTML()),
    });

    // Templates replace the body from outside the editor.
    useEffect(() => {
        if (editor && value !== editor.getHTML() && !(value === '' && editor.isEmpty)) {
            editor.commands.setContent(value, { emitUpdate: false });
        }
    }, [editor, value]);

    return (
        <div className={cn('em-editor', invalid && 'em-invalid')}>
            {editor && <Toolbar editor={editor} disabled={disabled} />}
            <EditorContent editor={editor} />
        </div>
    );
}

function Toolbar({ editor, disabled }: { editor: Editor; disabled?: boolean }) {
    const state = useEditorState({
        editor,
        selector: ({ editor: e }) => ({
            bold: e.isActive('bold'),
            italic: e.isActive('italic'),
            underline: e.isActive('underline'),
            bullet: e.isActive('bulletList'),
            numbered: e.isActive('orderedList') && !e.isActive('orderedList', { type: 'i' }),
            roman: e.isActive('orderedList', { type: 'i' }),
            quote: e.isActive('blockquote'),
            table: e.isActive('table'),
        }),
    });

    const chain = () => editor.chain().focus();
    const button = (label: string, active: boolean, run: () => void, text: React.ReactNode) => (
        <button type="button" aria-label={label} aria-pressed={active} title={label} disabled={disabled} onClick={run}>
            {text}
        </button>
    );

    return (
        <div className="em-editor-toolbar" role="toolbar" aria-label="Formatting">
            {button('Bold', state.bold, () => chain().toggleBold().run(), <b>B</b>)}
            {button('Italic', state.italic, () => chain().toggleItalic().run(), <i>I</i>)}
            {button('Underline', state.underline, () => chain().toggleUnderline().run(), <u>U</u>)}
            <span className="em-editor-sep" aria-hidden="true" />
            {button('Bulleted list', state.bullet, () => chain().toggleBulletList().run(), '•')}
            {button(
                'Numbered list 1, 2, 3',
                state.numbered,
                () => {
                    if (state.roman) chain().updateAttributes('orderedList', { type: null }).run();
                    else chain().toggleOrderedList().run();
                },
                '1, 2, 3',
            )}
            {button(
                'Numbered list i, ii, iii',
                state.roman,
                () => {
                    if (state.roman) chain().toggleOrderedList().run();
                    else if (state.numbered) chain().updateAttributes('orderedList', { type: 'i' }).run();
                    else chain().toggleOrderedList().updateAttributes('orderedList', { type: 'i' }).run();
                },
                'i, ii, iii',
            )}
            {button('Quote', state.quote, () => chain().toggleBlockquote().run(), '❝')}
            <span className="em-editor-sep" aria-hidden="true" />
            {state.table ? (
                <>
                    {button('Add row', false, () => chain().addRowAfter().run(), '+ Row')}
                    {button('Add column', false, () => chain().addColumnAfter().run(), '+ Column')}
                    {button('Remove table', false, () => chain().deleteTable().run(), 'Remove table')}
                </>
            ) : (
                button('Insert table', false, () => chain().insertTable({ rows: 3, cols: 3, withHeaderRow: true }).run(), 'Table')
            )}
        </div>
    );
}
