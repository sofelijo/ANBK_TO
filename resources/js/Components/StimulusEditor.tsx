import { PointerEvent, useEffect, useRef, useState } from 'react';
import { insertStimulusTab } from '@/Lib/stimulusEditorTab';
import { RICH_STIMULUS_PREFIX, sanitizedRichText, stimulusEditorHtml, stimulusTextClasses, StimulusTextStyle } from '@/Components/StimulusText';

export type StimulusEditorImage = {
    id: string;
    file: File | null;
    url: string;
    retained_index: number | null;
    alt: string;
    x: number;
    y: number;
    width: number;
};

export function stimulusPlainText(value: string): string {
    const node = document.createElement('div');
    node.innerHTML = sanitizedRichText(RICH_STIMULUS_PREFIX + stimulusEditorHtml(value)).replace(/<\/(p|div|li)>/gi, ' </$1>');
    return node.textContent || '';
}

export default function StimulusEditor({ value, onChange, textStyle, onStyleChange, images, onImagesChange }: {
    value: string;
    onChange: (value: string) => void;
    textStyle: StimulusTextStyle;
    onStyleChange: (style: StimulusTextStyle) => void;
    images: StimulusEditorImage[];
    onImagesChange: (images: StimulusEditorImage[]) => void;
}) {
    const editor = useRef<HTMLDivElement>(null);
    const canvas = useRef<HTMLDivElement>(null);
    const upload = useRef<HTMLInputElement>(null);
    const selection = useRef<Range | null>(null);
    const objectUrls = useRef(new Set<string>());
    const dragging = useRef<{ id: string; resize: boolean; clientX: number; clientY: number; x: number; y: number; width: number } | null>(null);
    const [selectedId, setSelectedId] = useState<string | null>(null);
    const [fullscreen, setFullscreen] = useState(false);
    const [error, setError] = useState('');
    const selected = images.find((image) => image.id === selectedId);

    useEffect(() => {
        const html = sanitizedRichText(RICH_STIMULUS_PREFIX + stimulusEditorHtml(value));
        if (editor.current && document.activeElement !== editor.current && editor.current.innerHTML !== html) editor.current.innerHTML = html;
    }, [value]);
    useEffect(() => () => { objectUrls.current.forEach((url) => URL.revokeObjectURL(url)); }, []);
    useEffect(() => {
        if (!fullscreen) return;
        const previous = document.body.style.overflow;
        document.body.style.overflow = 'hidden';
        const escape = (event: KeyboardEvent) => { if (event.key === 'Escape') setFullscreen(false); };
        window.addEventListener('keydown', escape);
        return () => { document.body.style.overflow = previous; window.removeEventListener('keydown', escape); };
    }, [fullscreen]);

    const sync = () => { if (editor.current) onChange(RICH_STIMULUS_PREFIX + editor.current.innerHTML); };
    const capture = () => {
        const current = window.getSelection();
        if (current?.rangeCount && editor.current?.contains(current.anchorNode)) selection.current = current.getRangeAt(0).cloneRange();
    };
    const format = (command: string) => {
        editor.current?.focus();
        if (selection.current && editor.current?.contains(selection.current.startContainer)) {
            const current = window.getSelection();
            current?.removeAllRanges(); current?.addRange(selection.current);
        }
        document.execCommand(command, false);
        sync(); capture();
    };
    const addFiles = (files: File[]) => {
        setError('');
        if (images.length + files.length > 20) { setError('Maksimal 20 gambar per stimulus.'); return; }
        if (files.some((file) => !['image/jpeg', 'image/png', 'image/webp'].includes(file.type) || file.size > 10 * 1024 * 1024)) {
            setError('Gunakan JPG, PNG, atau WebP maksimal 10 MB per gambar.'); return;
        }
        const additions = files.map((file, index): StimulusEditorImage => {
            const url = URL.createObjectURL(file); objectUrls.current.add(url);
            return { id: crypto.randomUUID(), file, url, retained_index: null, alt: '', x: 8 + index * 4, y: 20 + index * 8, width: 280 };
        });
        onImagesChange([...images, ...additions]); setSelectedId(additions.at(-1)?.id || null);
    };
    const patch = (id: string, values: Partial<StimulusEditorImage>) => onImagesChange(images.map((image) => image.id === id ? { ...image, ...values } : image));
    const startDrag = (event: PointerEvent<HTMLDivElement>, image: StimulusEditorImage) => {
        if (event.button !== 0) return;
        event.preventDefault(); event.currentTarget.setPointerCapture(event.pointerId); setSelectedId(image.id);
        dragging.current = { ...image, resize: (event.target as HTMLElement).dataset.resize === 'true', clientX: event.clientX, clientY: event.clientY };
    };
    const move = (event: PointerEvent<HTMLDivElement>) => {
        const drag = dragging.current;
        if (!drag || !canvas.current) return;
        const bounds = canvas.current.getBoundingClientRect();
        if (drag.resize) {
            const width = Math.max(100, Math.min(690, drag.width + (event.clientX - drag.clientX) * 768 / bounds.width));
            patch(drag.id, { width, x: Math.min(drag.x, 100 - width / 768 * 100) });
        } else patch(drag.id, {
            x: Math.max(0, Math.min(100 - Math.min(90, drag.width / 768 * 100), drag.x + (event.clientX - drag.clientX) / bounds.width * 100)),
            y: Math.max(0, Math.min(95, drag.y + (event.clientY - drag.clientY) / bounds.height * 100)),
        });
    };

    return <section className={fullscreen ? 'fixed inset-0 z-50 overflow-auto bg-slate-100 p-4 sm:p-8' : 'overflow-hidden rounded-xl border border-slate-200 bg-slate-50'}>
        <div className="flex flex-wrap items-center gap-2 border-b border-slate-200 bg-white p-3">
            <strong className="mr-2 text-sm text-slate-800">Editor stimulus</strong>
            {([['bold', 'Tebal'], ['italic', 'Miring'], ['underline', 'Garis bawah']] as const).map(([command, label]) => <button key={command} type="button" onMouseDown={(event) => event.preventDefault()} onClick={() => format(command)} className="rounded border border-slate-300 px-2 py-1 text-xs font-semibold">{label}</button>)}
            <select aria-label="Jenis huruf stimulus" value={textStyle.font_family || 'sans'} onChange={(event) => onStyleChange({ ...textStyle, font_family: event.target.value as StimulusTextStyle['font_family'] })} className="rounded border-slate-300 py-1 text-xs"><option value="sans">Sans serif</option><option value="serif">Serif</option><option value="mono">Monospace</option></select>
            <select aria-label="Ukuran huruf stimulus" value={textStyle.font_size || 'sm'} onChange={(event) => onStyleChange({ ...textStyle, font_size: event.target.value as StimulusTextStyle['font_size'] })} className="rounded border-slate-300 py-1 text-xs"><option value="sm">14 px</option><option value="base">16 px</option><option value="lg">18 px</option><option value="xl">20 px</option></select>
            <select aria-label="Perataan teks stimulus" value={textStyle.text_align || 'left'} onChange={(event) => onStyleChange({ ...textStyle, text_align: event.target.value as StimulusTextStyle['text_align'] })} className="rounded border-slate-300 py-1 text-xs"><option value="left">Rata kiri</option><option value="center">Tengah</option><option value="right">Rata kanan</option><option value="justify">Rata kiri kanan</option></select>
            <select aria-label="Spasi baris stimulus" value={textStyle.line_spacing || 'relaxed'} onChange={(event) => onStyleChange({ ...textStyle, line_spacing: event.target.value as StimulusTextStyle['line_spacing'] })} className="rounded border-slate-300 py-1 text-xs"><option value="normal">Spasi normal</option><option value="relaxed">Spasi sedang</option><option value="loose">Spasi lebar</option></select>
            <button type="button" onClick={() => upload.current?.click()} className="rounded bg-indigo-600 px-3 py-1.5 text-xs font-semibold text-white">+ Gambar</button>
            <button type="button" onClick={() => setFullscreen(!fullscreen)} className="ml-auto rounded border border-slate-300 px-3 py-1.5 text-xs font-semibold">{fullscreen ? 'Tutup layar penuh' : 'Layar penuh'}</button>
            <input ref={upload} type="file" multiple accept="image/jpeg,image/png,image/webp" className="hidden" onChange={(event) => { addFiles(Array.from(event.target.files || [])); event.target.value = ''; }} />
        </div>
        <p className="px-4 py-2 text-xs text-slate-500">Format teks, tempel atau unggah gambar, lalu tarik gambar untuk mengatur posisinya. Tarik sudut gambar untuk mengubah ukuran.</p>
        {error && <p role="alert" className="px-4 pb-2 text-sm text-rose-700">{error}</p>}
        {images.length > 0 && <div className="flex flex-wrap gap-2 px-4 pb-2">{images.map((image, index) => <button key={image.id} type="button" aria-pressed={image.id === selectedId} onClick={() => setSelectedId(image.id)} className={`rounded border px-2 py-1 text-xs ${image.id === selectedId ? 'border-indigo-500 bg-indigo-50 text-indigo-800' : 'border-slate-300 bg-white'}`}>Gambar {index + 1}</button>)}</div>}
        {selected && <div className="flex flex-wrap items-center gap-3 border-y border-indigo-100 bg-indigo-50 p-3">
            <label className="min-w-0 flex-1 text-xs font-semibold text-indigo-900">Keterangan gambar<input value={selected.alt} maxLength={255} onChange={(event) => patch(selected.id, { alt: event.target.value })} className="mt-1 w-full rounded border-slate-300 text-sm" /></label>
            <label className="text-xs font-semibold text-indigo-900">Lebar gambar<input aria-label="Lebar gambar stimulus" type="range" min={100} max={690} value={selected.width} onChange={(event) => patch(selected.id, { width: Number(event.target.value), x: Math.min(selected.x, 100 - Number(event.target.value) / 768 * 100) })} className="mt-2 block" /></label>
            <label className="text-xs font-semibold text-indigo-900">Posisi X (%)<input type="number" min={0} max={100} step="0.1" value={Number(selected.x.toFixed(1))} onChange={(event) => patch(selected.id, { x: Math.max(0, Math.min(100 - Math.min(90, selected.width / 768 * 100), Number(event.target.value))) })} className="mt-1 block w-20 rounded border-slate-300 text-sm" /></label>
            <label className="text-xs font-semibold text-indigo-900">Posisi Y (%)<input type="number" min={0} max={95} step="0.1" value={Number(selected.y.toFixed(1))} onChange={(event) => patch(selected.id, { y: Math.max(0, Math.min(95, Number(event.target.value))) })} className="mt-1 block w-20 rounded border-slate-300 text-sm" /></label>
            <button type="button" onClick={() => { onImagesChange(images.filter((image) => image.id !== selected.id)); setSelectedId(null); }} className="rounded border border-rose-300 bg-white px-3 py-2 text-xs font-semibold text-rose-700">Hapus gambar</button>
        </div>}
        <div className="overflow-auto p-4 sm:p-6">
            <div ref={canvas} onDragOver={(event) => { if (event.dataTransfer.types.includes('Files')) event.preventDefault(); }} onDrop={(event) => { if (event.dataTransfer.files.length) { event.preventDefault(); addFiles(Array.from(event.dataTransfer.files)); } }} className="relative mx-auto min-h-[620px] max-w-3xl rounded border border-slate-200 bg-white p-6 shadow-sm">
                <div ref={editor} contentEditable suppressContentEditableWarning role="textbox" aria-label="Isi bacaan stimulus bersama" aria-multiline="true" onInput={sync} data-placeholder="Mulai tulis bacaan bersama untuk ketiga soal…" onMouseUp={capture} onKeyUp={capture} onBlur={capture}
                    onKeyDown={(event) => { if (insertStimulusTab(event)) { sync(); capture(); } }}
                    onPaste={(event) => {
                        const files = Array.from(event.clipboardData.files);
                        if (files.length) { event.preventDefault(); addFiles(files); return; }
                        const html = event.clipboardData.getData('text/html');
                        if (html) { event.preventDefault(); document.execCommand('insertHTML', false, sanitizedRichText(RICH_STIMULUS_PREFIX + html)); sync(); }
                    }} className={`relative min-h-[560px] break-words text-slate-800 outline-none empty:before:pointer-events-none empty:before:text-slate-400 empty:before:content-[attr(data-placeholder)] ${stimulusTextClasses(textStyle)}`} />
                {images.map((image, index) => <div key={image.id} onPointerDown={(event) => startDrag(event, image)} onPointerMove={move} onPointerUp={() => { dragging.current = null; }} onPointerCancel={() => { dragging.current = null; }} style={{ left: `${image.x}%`, top: `${image.y}%`, width: `${image.width / 768 * 100}%`, zIndex: index + 1 }} className={`absolute max-w-[90%] touch-none cursor-move rounded border-2 bg-white ${selectedId === image.id ? 'border-indigo-500 ring-2 ring-indigo-200' : 'border-transparent'}`}>
                    <img src={image.url} alt={image.alt || `Gambar stimulus ${index + 1}`} draggable={false} className="pointer-events-none h-auto w-full" />
                    <button data-resize="true" type="button" aria-label={`Ubah ukuran gambar ${index + 1}`} className="absolute -bottom-2 -right-2 h-4 w-4 cursor-se-resize rounded-sm border border-white bg-indigo-600" />
                </div>)}
            </div>
        </div>
    </section>;
}
