import { Fragment, ReactNode } from 'react';

type FormattedTextProps = {
    text: string;
    className?: string;
};

const fractionPattern = /(^|[^\p{L}\p{N}_/])(-?\d+(?:[.,]\d+)?)\s*\/\s*(-?\d+(?:[.,]\d+)?)(?![\p{L}\p{N}_/])/gu;
const fractionClass = 'mx-0.5 inline-flex min-w-[1.35em] flex-col items-stretch align-middle text-[0.9em] font-medium leading-none';
const numeratorClass = 'border-b border-current px-0.5 pb-[0.12em] text-center';
const denominatorClass = 'px-0.5 pt-[0.12em] text-center';

// Run only on sanitized HTML, and only transform text nodes so editor markup
// and attributes stay intact. The editor itself keeps the original slash text.
export function formatRichTextFractions(html: string): string {
    if (typeof document === 'undefined') return html;

    const template = document.createElement('template');
    template.innerHTML = html;
    const walker = document.createTreeWalker(template.content, NodeFilter.SHOW_TEXT);
    const nodes: Text[] = [];
    while (walker.nextNode()) nodes.push(walker.currentNode as Text);

    for (const node of nodes) {
        const text = node.data;
        const fragment = document.createDocumentFragment();
        let cursor = 0;
        for (const match of text.matchAll(fractionPattern)) {
            const index = match.index ?? 0;
            const [source, prefix, numerator, denominator] = match;
            fragment.append(document.createTextNode(text.slice(cursor, index) + prefix));
            const fraction = document.createElement('span');
            fraction.className = fractionClass;
            fraction.setAttribute('aria-label', `${numerator} per ${denominator}`);
            for (const [value, className] of [[numerator, numeratorClass], [denominator, denominatorClass]]) {
                const part = document.createElement('span');
                part.className = className;
                part.setAttribute('aria-hidden', 'true');
                part.textContent = value;
                fraction.append(part);
            }
            fragment.append(fraction);
            cursor = index + source.length;
        }
        if (cursor === 0) continue;
        fragment.append(document.createTextNode(text.slice(cursor)));
        node.replaceWith(fragment);
    }

    return template.innerHTML;
}

function formattedParts(text: string): ReactNode[] {
    const parts: ReactNode[] = [];
    let cursor = 0;

    for (const match of text.matchAll(fractionPattern)) {
        const index = match.index ?? 0;
        const [source, prefix, numerator, denominator] = match;

        if (index > cursor) {
            parts.push(text.slice(cursor, index));
        }
        if (prefix) {
            parts.push(prefix);
        }

        parts.push(
            <span
                key={`fraction-${index}`}
                aria-label={`${numerator} per ${denominator}`}
                className={fractionClass}
            >
                <span aria-hidden="true" className={numeratorClass}>{numerator}</span>
                <span aria-hidden="true" className={denominatorClass}>{denominator}</span>
            </span>,
        );

        cursor = index + source.length;
    }

    if (cursor < text.length) {
        parts.push(text.slice(cursor));
    }

    return parts;
}

export default function FormattedText({ text, className }: FormattedTextProps) {
    return <span className={className}>{formattedParts(text).map((part, index) => <Fragment key={index}>{part}</Fragment>)}</span>;
}
