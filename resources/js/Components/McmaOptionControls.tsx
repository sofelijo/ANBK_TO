export default function McmaOptionControls({
    count,
    onRemove,
    onAdd,
    disabled = false,
}: {
    count: number;
    onRemove: () => void;
    onAdd: () => void;
    disabled?: boolean;
}) {
    return (
        <div className="flex flex-wrap items-center justify-between gap-2">
            <span className="text-xs font-semibold text-slate-600">{count} pilihan · minimal 2, maksimal 10</span>
            <div className="flex gap-2">
                <button type="button" aria-label="Kurangi pilihan MCMA" disabled={disabled || count <= 2} onClick={onRemove} className="flex h-8 w-8 items-center justify-center rounded-lg border border-slate-300 bg-white text-lg font-bold text-slate-700 disabled:cursor-not-allowed disabled:opacity-35">−</button>
                <button type="button" aria-label="Tambah pilihan MCMA" disabled={disabled || count >= 10} onClick={onAdd} className="flex h-8 w-8 items-center justify-center rounded-lg border border-slate-300 bg-white text-lg font-bold text-slate-700 disabled:cursor-not-allowed disabled:opacity-35">+</button>
            </div>
        </div>
    );
}
