import { PropsWithChildren, useEffect, useId, useState } from 'react';

/** Keep secondary content available without pushing the main task down on phones. */
export default function MobileDisclosure({ title, children, hasErrors = false, desktop = 'md', className = '' }: PropsWithChildren<{
    title: string;
    hasErrors?: boolean;
    desktop?: 'md' | 'lg';
    className?: string;
}>) {
    const [expanded, setExpanded] = useState(false);
    const contentId = useId();

    useEffect(() => {
        if (hasErrors) setExpanded(true);
    }, [hasErrors]);

    return <div className={className}>
        <button type="button" aria-expanded={expanded} aria-controls={contentId} onClick={() => setExpanded(value => !value)}
            className={`flex min-h-11 w-full items-center justify-between gap-3 rounded-lg border border-slate-200 bg-white px-3 py-2 text-left text-sm font-semibold text-slate-700 hover:bg-slate-50 ${desktop === 'lg' ? 'lg:hidden' : 'md:hidden'}`}>
            {title}<span aria-hidden="true" className="shrink-0 text-lg">{expanded ? '−' : '+'}</span>
        </button>
        <div id={contentId} className={`${expanded ? 'mt-2 block' : 'hidden'} ${desktop === 'lg' ? 'lg:mt-0 lg:block' : 'md:mt-0 md:block'}`}>{children}</div>
    </div>;
}
