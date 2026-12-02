import type { KeyboardEvent } from 'react';

export function insertStimulusTab(event: KeyboardEvent<HTMLDivElement>): boolean {
    if (event.key !== 'Tab' || event.shiftKey || event.ctrlKey || event.metaKey || event.altKey || event.nativeEvent.isComposing) return false;

    const selection = window.getSelection();
    if (!selection?.rangeCount || !event.currentTarget.contains(selection.getRangeAt(0).commonAncestorContainer)) return false;

    event.preventDefault();
    // Nonbreaking spaces preserve the indent when saved HTML is rendered with normal whitespace.
    // Use the editor's native command so insertion participates in Undo/Redo.
    return document.execCommand('insertText', false, '\u00a0'.repeat(4));
}
