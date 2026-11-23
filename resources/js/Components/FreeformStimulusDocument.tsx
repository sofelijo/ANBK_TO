import { useEffect, useRef, useState } from 'react';
import StimulusText, { isRichStimulusText, RICH_STIMULUS_PREFIX, StimulusTextStyle } from '@/Components/StimulusText';

export type StimulusImageLayout = {
    x?: number;
    y?: number;
    width?: number;
};

const EDITOR_CANVAS_WIDTH = 768;

const responsiveImageStyle = (layout: StimulusImageLayout | undefined, defaultX: number, defaultY: number) => {
    const width = Math.min(90, Math.max(13, ((layout?.width ?? 320) / EDITOR_CANVAS_WIDTH) * 100));
    const left = Math.min(layout?.x ?? defaultX, 100 - width);

    return { left: `${Math.max(0, left)}%`, top: `${layout?.y ?? defaultY}%`, width: `${width}%` };
};

export default function FreeformStimulusDocument({
    text,
    style,
    imageUrl,
    imageAlt = 'Gambar stimulus',
    imageLayout,
    secondaryImageUrl,
    secondaryImageAlt = 'Gambar stimulus kedua',
    secondaryImageLayout,
    additionalImages = [],
    className = '',
    readingLayout = false,
}: {
    text?: string;
    style?: StimulusTextStyle;
    imageUrl?: string;
    imageAlt?: string;
    imageLayout?: StimulusImageLayout;
    secondaryImageUrl?: string;
    secondaryImageAlt?: string;
    secondaryImageLayout?: StimulusImageLayout;
    additionalImages?: { url: string; alt?: string; layout?: StimulusImageLayout }[];
    className?: string;
    readingLayout?: boolean;
}) {
    const imageLayerRef = useRef<HTMLDivElement>(null);
    const [imageHeight, setImageHeight] = useState(0);

    useEffect(() => {
        const layer = imageLayerRef.current;
        if (!layer) return;
        const measure = () => {
            const bottom = Math.max(layer.offsetHeight, ...Array.from(layer.querySelectorAll('img')).map((image) => image.offsetTop + image.offsetHeight));
            setImageHeight(Math.ceil(bottom));
        };
        const observer = new ResizeObserver(measure);
        observer.observe(layer);
        layer.querySelectorAll('img').forEach((image) => observer.observe(image));
        measure();
        return () => observer.disconnect();
    }, [imageUrl, secondaryImageUrl, additionalImages]);

    if (!imageUrl && !secondaryImageUrl && additionalImages.length === 0) {
        return text ? <StimulusText text={text} style={style} className={className} /> : null;
    }

    if (readingLayout) {
        const images = [
            { url: imageUrl, alt: imageAlt, layout: imageLayout },
            { url: secondaryImageUrl, alt: secondaryImageAlt, layout: secondaryImageLayout },
            ...additionalImages.map((image) => ({ url: image.url, alt: image.alt || 'Gambar stimulus', layout: image.layout })),
        ].filter((image) => image.url).sort((a, b) => (a.layout?.y ?? 0) - (b.layout?.y ?? 0));
        const parts = readingTextParts(text);
        const illustrations = <div className="flex flex-wrap items-start justify-center gap-4 py-4">
            {images.map((image, index) => <img key={`${image.url}-${index}`} src={image.url} alt={image.alt}
                style={{ width: image.layout?.width || 320 }} className="h-auto max-w-full rounded-md object-contain" />)}
        </div>;

        return <div className={`min-w-0 max-w-full break-words rounded-lg bg-white p-4 text-slate-700 ${className}`}>
            {parts.before && <StimulusText text={parts.before} style={style} />}
            {illustrations}
            {parts.after && <StimulusText text={parts.after} style={style} />}
        </div>;
    }

    return (
        <div style={{ minHeight: imageHeight || undefined }} className={`relative grid w-full min-w-0 max-w-full overflow-hidden rounded-lg bg-white ${className}`}>
            {text && <StimulusText text={text} style={style} className="relative z-0 col-start-1 row-start-1 block min-w-0 whitespace-pre-wrap p-6 text-slate-700" />}
            <div ref={imageLayerRef} className="relative z-10 col-start-1 row-start-1 aspect-[768/620] w-full self-start pointer-events-none">
            {imageUrl && <img
                src={imageUrl}
                alt={imageAlt}
                style={responsiveImageStyle(imageLayout, 8, 18)}
                className="absolute z-10 h-auto max-w-[90%] rounded-md object-contain shadow-sm"
            />}
            {secondaryImageUrl && <img
                src={secondaryImageUrl}
                alt={secondaryImageAlt}
                style={responsiveImageStyle(secondaryImageLayout, 48, 48)}
                className="absolute z-20 h-auto max-w-[90%] rounded-md object-contain shadow-sm"
            />}
            {additionalImages.map((image, index) => <img
                key={`${image.url}-${index}`}
                src={image.url}
                alt={image.alt || `Gambar stimulus ${index + 3}`}
                style={{ ...responsiveImageStyle(image.layout, 20, 20), zIndex: 30 + index }}
                className="absolute h-auto max-w-[90%] rounded-md object-contain shadow-sm"
            />)}
            </div>
        </div>
    );
}

// Blank paragraphs reserve image space in the editor. In reading mode the images
// occupy that space in the document flow, so wrapped text cannot overlap them.
export function readingTextParts(text?: string): { before?: string; after?: string } {
    if (!text) return {};
    if (!isRichStimulusText(text)) {
        const gap = /\n[ \t]*\n/.exec(text);
        return gap ? { before: text.slice(0, gap.index), after: text.slice(gap.index + gap[0].length).replace(/^\s*\n/, '') } : { before: text };
    }
    if (typeof document === 'undefined') return { before: text };
    const template = document.createElement('template');
    template.innerHTML = text.slice(RICH_STIMULUS_PREFIX.length);
    const isBlank = (node: Node) => !(node.textContent || '').replace(/\u00a0/g, ' ').trim();
    const nodes = Array.from(template.content.childNodes);
    // A leading empty paragraph is padding above the title, not the image
    // placeholder. Find the image gap only after the first visible text.
    while (nodes.length && isBlank(nodes[0])) nodes.shift();
    const gap = nodes.findIndex((node) => node.nodeType === Node.ELEMENT_NODE
        && ['P', 'DIV'].includes(node.nodeName) && isBlank(node));
    const serialize = (items: Node[]) => {
        const container = document.createElement('div');
        items.forEach((node) => container.appendChild(node.cloneNode(true)));
        return container.innerHTML ? RICH_STIMULUS_PREFIX + container.innerHTML : undefined;
    };
    if (gap === -1) return { before: serialize(nodes) };
    let end = gap;
    while (end < nodes.length && isBlank(nodes[end])) end++;
    return { before: serialize(nodes.slice(0, gap)), after: serialize(nodes.slice(end)) };
}
